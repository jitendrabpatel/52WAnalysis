<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\MarketIndex;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class MarketCategoryScreensTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_market_data_pages_default_to_main_board_category(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);

        $pages = [
            ['dashboard', 'category'],
            ['volume-gainers.index', 'category'],
            ['date-matrix.index', 'category'],
            ['re-emergence.index', 'marketCategory'],
            ['mutual-funds.index', 'marketCategory'],
            ['journal.index', 'marketCategory'],
            ['strategy-simulation.index', 'marketCategory'],
            ['risk-calculator.index', 'marketCategory'],
            ['trading-engine.candidates', 'marketCategory'],
            ['trading-engine.avoid', 'marketCategory'],
            ['trading-engine.patterns', 'marketCategory'],
        ];

        foreach ($pages as [$routeName, $viewKey]) {
            $this->get(route($routeName))
                ->assertOk()
                ->assertViewHas($viewKey, Stock::DEFAULT_MARKET_CATEGORY);
        }

        $this->get(route('mutual-funds.index'))
            ->assertViewHas('category', 'ALL');

        // The user's own lists show every board by default, so SME stocks are never silently hidden.
        $this->get(route('portfolio.index'))->assertViewHas('marketCategory', 'ALL');
        $this->get(route('watchlists.index'))->assertViewHas('marketCategory', 'ALL');
    }

    public function test_dashboard_volume_gainers_and_date_matrix_only_show_main_board_by_default(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $mainBoard = Stock::create([
            'symbol' => 'MAINBOARD',
            'company_name' => 'Main Board Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $etf = Stock::create([
            'symbol' => 'INDEXETF',
            'company_name' => 'Index ETF',
            'series' => 'ETF',
            'asset_class' => 'ETF',
        ]);

        foreach ([$mainBoard, $etf] as $stock) {
            Daily52wHigh::create([
                'stock_id' => $stock->id,
                'trade_date' => '2026-11-23',
                'ltp' => 100,
                'high_price' => 101,
                'p_change' => 2,
                'consecutive_days' => 1,
            ]);
            DailyVolumeGainer::create([
                'stock_id' => $stock->id,
                'trade_date' => '2026-11-23',
                'ltp' => 100,
                'week1_change' => 2,
            ]);
        }

        $this->actingAs($admin)
            ->get(route('dashboard', ['date' => '2026-11-23']))
            ->assertOk()
            ->assertSee('MAINBOARD')
            ->assertDontSee('INDEXETF')
            ->assertViewHas('category', Stock::DEFAULT_MARKET_CATEGORY)
            ->assertViewHas('records', fn ($records): bool => $records->total() === 1);

        $this->get(route('volume-gainers.index', ['date' => '2026-11-23']))
            ->assertOk()
            ->assertSee('MAINBOARD')
            ->assertDontSee('INDEXETF')
            ->assertViewHas('category', Stock::DEFAULT_MARKET_CATEGORY)
            ->assertViewHas('totalGainers', 1);

        $this->get(route('date-matrix.index', ['tab' => '52wh', 'days' => 3]))
            ->assertOk()
            ->assertViewHas('category', Stock::DEFAULT_MARKET_CATEGORY)
            ->assertViewHas('matrixData', fn (array $matrixData): bool => count($matrixData['2026-11-23'] ?? []) === 1
                && $matrixData['2026-11-23'][0]['symbol'] === 'MAINBOARD');

        $this->get(route('dashboard', ['date' => '2026-11-23', 'category' => 'ALL']))
            ->assertOk()
            ->assertSee('MAINBOARD')
            ->assertSee('INDEXETF')
            ->assertViewHas('category', 'ALL');
    }

    public function test_dashboard_displays_official_index_membership_hints(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $stock = Stock::create([
            'symbol' => 'MAINBOARD',
            'company_name' => 'Main Board Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $index = MarketIndex::create([
            'name' => 'NIFTY 50',
            'slug' => 'nifty-50',
            'category' => 'Broad Based',
            'constituent_url' => 'https://www.niftyindices.com/IndexConstituent/nifty50.csv',
        ]);
        $stock->marketIndices()->attach($index);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 100,
            'high_price' => 101,
            'p_change' => 2,
            'consecutive_days' => 1,
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('dashboard', ['date' => '2026-11-23']))
            ->assertOk()
            ->assertSee('Indices: NIFTY 50');
    }

    public function test_date_matrix_filters_generic_equity_etfs_by_company_name(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $etf = Stock::create([
            'symbol' => 'BANKETF',
            'company_name' => 'Mirae Asset Nifty Bank ETF',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $ordinaryStock = Stock::create([
            'symbol' => 'JETFREIGHT',
            'company_name' => 'Jet Freight Logistics',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);

        foreach ([$etf, $ordinaryStock] as $stock) {
            Daily52wHigh::create([
                'stock_id' => $stock->id,
                'trade_date' => '2026-11-23',
                'ltp' => 100,
                'p_change' => 2,
                'consecutive_days' => 1,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('date-matrix.index', [
            'tab' => '52wh',
            'days' => 3,
            'category' => 'ETF',
        ]));

        $response->assertOk()
            ->assertSee('BANKETF')
            ->assertDontSee('JETFREIGHT')
            ->assertViewHas('matrixData', function (array $matrixData): bool {
                return count($matrixData['2026-11-23'] ?? []) === 1;
            });
    }

    public function test_re_emergence_filter_keeps_only_the_selected_market_category(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $etf = Stock::create([
            'symbol' => 'BANKETF',
            'company_name' => 'Mirae Asset Nifty Bank ETF',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $ordinaryStock = Stock::create([
            'symbol' => 'MAINBOARD',
            'company_name' => 'Main Board Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $calendarStock = Stock::create(['symbol' => 'CALENDAR']);
        $dates = ['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06', '2026-11-09', '2026-11-10'];

        foreach ([$etf, $ordinaryStock] as $stock) {
            foreach ([$dates[0], $dates[6]] as $date) {
                Daily52wHigh::create([
                    'stock_id' => $stock->id,
                    'trade_date' => $date,
                    'ltp' => 100,
                    'p_change' => 2,
                    'consecutive_days' => 1,
                ]);
            }
        }
        foreach (array_slice($dates, 1, 5) as $date) {
            Daily52wHigh::create([
                'stock_id' => $calendarStock->id,
                'trade_date' => $date,
                'ltp' => 10,
                'p_change' => 1,
                'consecutive_days' => 1,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('re-emergence.index', [
            'tab' => '5',
            'source' => '52WH',
            'date' => 'ALL',
            'market_category' => 'ETF',
        ]));

        $response->assertOk()
            ->assertSee('BANKETF')
            ->assertDontSee('MAINBOARD')
            ->assertViewHas('allEmergences', fn (array $emergences): bool => count($emergences) === 1);
    }
}
