<?php

namespace Tests\Feature;

use App\Models\MutualFundHolding;
use App\Models\Stock;
use App\Models\User;
use App\Services\MutualFundTrendService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MutualFundControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_matrix_shows_average_buying_and_selling_changes_for_each_stock(): void
    {
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 4.0);
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 7.0);
        $this->addHolding('Scheme Beta', '2026-09-01', 'Sep-26', 2.0);
        $this->addHolding('Scheme Beta', '2026-10-01', 'Oct-26', 1.0);

        $response = $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.index', [
                'category' => 'Small Cap',
                'total_periods' => 1,
                'target_count' => 1,
                'smart_filter' => 'positive',
                'market_category' => 'ALL',
            ]));

        $response->assertOk()
            ->assertSee('Example Company')
            ->assertSee('Sep-26 -&gt; Oct-26', false)
            ->assertSee('+1.00%')
            ->assertSee('1 buy / 1 sell')
            ->assertSee('id="mutual-fund-filters"', false)
            ->assertSee('aria-label="Mutual-fund holding trends"', false)
            ->assertDontSee('data-table-export="csv"', false) // Market data is not downloadable on any plan.
            ->assertDontSee('data-table-export="excel"', false)
            ->assertSee('data-label="Sep-26 -&gt; Oct-26"', false)
            ->assertDontSee('My Watchlists');
    }

    public function test_matrix_filters_by_amc_sector_market_cap_and_latest_holding_change(): void
    {
        $technologyStock = Stock::create([
            'symbol' => 'ALPHAIT',
            'company_name' => 'Alpha Industries',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Information Technology',
            'market_cap_cr' => 2400,
        ]);
        $healthcareStock = Stock::create([
            'symbol' => 'BETAHC',
            'company_name' => 'Beta Healthcare',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Healthcare',
            'market_cap_cr' => 12000,
        ]);
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 4.0, $technologyStock->id, 'Alpha AMC', 'Alpha Industries');
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 5.0, $technologyStock->id, 'Alpha AMC', 'Alpha Industries');
        $this->addHolding('Scheme Beta', '2026-09-01', 'Sep-26', 4.0, $healthcareStock->id, 'Beta AMC', 'Beta Healthcare');
        $this->addHolding('Scheme Beta', '2026-10-01', 'Oct-26', 3.0, $healthcareStock->id, 'Beta AMC', 'Beta Healthcare');

        $response = $this->actingAs(User::factory()->subscribed('ELITE')->create())->get(route('mutual-funds.index', [
            'total_periods' => 1,
            'target_count' => 1,
            'market_category' => 'ALL',
            'amc' => 'Alpha AMC',
            'sector' => 'Information Technology',
            'market_cap_min' => 1000,
            'market_cap_max' => 5000,
            'holding_change_min' => 0.5,
            'holding_change_max' => 1.5,
        ]));

        $response->assertOk()
            ->assertSee('Alpha Industries')
            ->assertDontSee('Beta Healthcare')
            ->assertViewHas('matrix', fn (array $matrix): bool => count($matrix['stocks']) === 1
                && $matrix['stocks'][0]['stock_id'] === $technologyStock->id
                && $matrix['stocks'][0]['values']['Sep-26 -> Oct-26'] === 1.0);
    }

    public function test_matrix_rejects_a_holding_change_range_with_minimum_above_maximum(): void
    {
        $response = $this->actingAs(User::factory()->subscribed('ELITE')->create())->getJson(route('mutual-funds.index', [
            'holding_change_min' => 5,
            'holding_change_max' => -5,
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['holding_change_max']);
    }

    public function test_matrix_filters_holdings_by_market_category(): void
    {
        $etf = Stock::create([
            'symbol' => 'BANKETF',
            'company_name' => 'Mirae Asset Nifty Bank ETF',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Financial Services',
        ]);
        $mainBoard = Stock::create([
            'symbol' => 'MAINBOARD',
            'company_name' => 'Main Board Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);

        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 4.0, $etf->id);
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 7.0, $etf->id);
        $this->addHolding('Scheme Beta', '2026-09-01', 'Sep-26', 2.0, $mainBoard->id);
        $this->addHolding('Scheme Beta', '2026-10-01', 'Oct-26', 1.0, $mainBoard->id);

        $response = $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.index', [
                'total_periods' => 1,
                'target_count' => 1,
                'market_category' => 'ETF',
            ]));

        $response->assertOk()
            ->assertSee('Example Company')
            ->assertSee('Financial Services')
            ->assertViewHas('matrix', fn (array $matrix): bool => count($matrix['stocks']) === 1
                && $matrix['stocks'][0]['stock_id'] === $etf->id
                && $matrix['stocks'][0]['market_category'] === 'ETF');
    }

    public function test_stock_search_accepts_a_suggested_symbol(): void
    {
        $stock = Stock::create([
            'symbol' => 'RELIANCE',
            'company_name' => 'Reliance Industries',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 4.0, $stock->id);
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 7.0, $stock->id);

        $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.index', [
                'search' => 'RELIANCE',
                'total_periods' => 1,
                'target_count' => 1,
                'market_category' => 'ALL',
            ]))
            ->assertOk()
            ->assertViewHas('matrix', fn (array $matrix): bool => count($matrix['stocks']) === 1
                && $matrix['stocks'][0]['stock_id'] === $stock->id);
    }

    public function test_scheme_code_limits_trends_to_the_selected_fund(): void
    {
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 4.0);
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 7.0);
        $this->addHolding('Scheme Beta', '2026-09-01', 'Sep-26', 2.0);
        $this->addHolding('Scheme Beta', '2026-10-01', 'Oct-26', 1.0);

        $response = $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.index', [
                'scheme_code' => 1,
                'total_periods' => 1,
                'target_count' => 1,
                'market_category' => 'ALL',
            ]));

        $response->assertOk()
            ->assertSee('Showing trends for')
            ->assertSee('Scheme Alpha')
            ->assertSee('+3.00%')
            ->assertSee('1 buy / 0 sell')
            ->assertDontSee('-1.00%')
            ->assertViewHas('matrix', fn (array $matrix): bool => $matrix['scheme_count'] === 1
                && $matrix['scheme_name'] === 'Scheme Alpha');
    }

    public static function invalidSchemeCodes(): array
    {
        return [
            'non-numeric code' => ['not-a-code'],
            'non-positive code' => [0],
        ];
    }

    #[DataProvider('invalidSchemeCodes')]
    public function test_invalid_scheme_code_is_rejected(mixed $schemeCode): void
    {
        $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->getJson(route('mutual-funds.index', ['scheme_code' => $schemeCode]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scheme_code']);
    }

    public function test_page_loads_twice_with_a_serializing_cache_that_cannot_restore_objects(): void
    {
        // Production caches in the database/file, which only restores scalars and arrays.
        config([
            'cache.default' => 'file',
            'cache.stores.file.path' => storage_path('framework/testing-cache'),
            'cache.serializable_classes' => false,
        ]);
        Cache::flush();
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 4.0, null, 'Alpha AMC');
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 7.0, null, 'Alpha AMC');
        $user = User::factory()->subscribed('ELITE')->create();

        $this->actingAs($user)->get(route('mutual-funds.index', ['market_category' => 'ALL']))->assertOk();
        $this->actingAs($user)->get(route('mutual-funds.index', ['market_category' => 'ALL']))
            ->assertOk()
            ->assertSee('Alpha AMC')
            ->assertSee('Oct-26');

        Cache::flush();
    }

    public function test_a_holdings_import_refreshes_the_cached_month_comparisons(): void
    {
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 4.0);
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 7.0);
        $user = User::factory()->subscribed('ELITE')->create();
        $query = ['category' => 'Small Cap', 'total_periods' => 1, 'target_count' => 1, 'market_category' => 'ALL'];

        $this->actingAs($user)->get(route('mutual-funds.index', $query))->assertOk()->assertSee('+3.00%');

        MutualFundHolding::query()->where('month_label', 'Oct-26')->update(['weight_pct' => 9.0]);
        $this->actingAs($user)->get(route('mutual-funds.index', $query))->assertOk()->assertSee('+3.00%');

        MutualFundTrendService::flushFacetCache();
        $this->actingAs($user)->get(route('mutual-funds.index', $query))->assertOk()->assertSee('+5.00%');
    }

    private function seedActivityHoldings(): Stock
    {
        $stock = Stock::create(['symbol' => 'ACTIVECO', 'company_name' => 'Active Company Ltd', 'series' => 'EQ', 'asset_class' => 'EQUITY', 'sector' => 'Chemicals']);

        // Alpha AMC: Scheme Alpha adds to its position, Gamma Fund opens a brand-new one.
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 4.0, $stock->id, 'Alpha AMC', 'Active Company Ltd');
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 7.0, $stock->id, 'Alpha AMC', 'Active Company Ltd');
        $this->addHolding('Gamma Fund', '2026-10-01', 'Oct-26', 3.0, $stock->id, 'Alpha AMC', 'Active Company Ltd');
        // Beta AMC trims its position.
        $this->addHolding('Scheme Beta', '2026-09-01', 'Sep-26', 2.0, $stock->id, 'Beta AMC', 'Active Company Ltd');
        $this->addHolding('Scheme Beta', '2026-10-01', 'Oct-26', 1.0, $stock->id, 'Beta AMC', 'Active Company Ltd');

        return $stock;
    }

    public function test_stock_activity_lists_fund_houses_buying_and_selling(): void
    {
        $stock = $this->seedActivityHoldings();

        $response = $this->actingAs(User::factory()->subscribed('ELITE')->create())->getJson(route('mutual-funds.stock-activity', [
            'stock_id' => $stock->id, 'older' => '2026-09-01', 'newer' => '2026-10-01',
        ]));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.stock.name', 'Active Company Ltd')
            ->assertJsonPath('data.stock.sector', 'Chemicals')
            ->assertJsonPath('data.period.older', 'Sep-26')
            ->assertJsonPath('data.period.newer', 'Oct-26')
            ->assertJsonPath('data.totals.buying_funds', 2)
            ->assertJsonPath('data.totals.selling_funds', 1)
            ->assertJsonPath('data.totals.new_entries', 1)
            ->assertJsonPath('data.totals.fund_houses', 2);

        $houses = collect($response->json('data.amcs'))->keyBy('amc');
        $this->assertEqualsWithDelta(6.0, $houses['Alpha AMC']['net_delta'], 0.001);
        $this->assertSame(2, $houses['Alpha AMC']['buying']);
        $this->assertEqualsWithDelta(-1.0, $houses['Beta AMC']['net_delta'], 0.001);
        $this->assertSame(1, $houses['Beta AMC']['selling']);
        $this->assertSame('new', collect($houses['Alpha AMC']['schemes'])->firstWhere('scheme_name', 'Gamma Fund')['status']);
        $this->assertSame('Alpha AMC', $response->json('data.amcs.0.amc'), 'Largest net mover comes first.');
    }

    public function test_stock_activity_counts_match_the_trend_matrix(): void
    {
        $stock = $this->seedActivityHoldings();
        $service = app(MutualFundTrendService::class);

        $matrix = $service->buildMatrix('ALL', 1, 1, null, '', 'ALL');
        $row = collect($matrix['stocks'])->firstWhere('stock_id', $stock->id);
        $label = $matrix['transitions'][0];
        $months = $matrix['transition_months'][$label];
        $activity = $service->stockActivity($stock->id, null, $months['older'], $months['newer']);

        $this->assertSame($row['buying_funds'][$label], $activity['totals']['buying_funds']);
        $this->assertSame($row['selling_funds'][$label], $activity['totals']['selling_funds']);
        $this->assertEqualsWithDelta($row['net_values'][$label], $activity['totals']['net_delta'], 0.001);
    }

    public function test_stock_activity_respects_page_filters_and_supports_unlinked_stocks(): void
    {
        $stock = $this->seedActivityHoldings();
        $user = User::factory()->subscribed('ELITE')->create();

        $this->actingAs($user)->getJson(route('mutual-funds.stock-activity', [
            'stock_id' => $stock->id, 'older' => '2026-09-01', 'newer' => '2026-10-01', 'amc' => 'Beta AMC',
        ]))->assertJsonPath('data.totals.fund_houses', 1)->assertJsonPath('data.totals.selling_funds', 1);

        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 1.0, null, 'Alpha AMC', 'Unlisted Co');
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 2.0, null, 'Alpha AMC', 'Unlisted Co');

        $this->actingAs($user)->getJson(route('mutual-funds.stock-activity', [
            'stock_name' => 'Unlisted Co', 'older' => '2026-09-01', 'newer' => '2026-10-01',
        ]))->assertOk()->assertJsonPath('data.stock.name', 'Unlisted Co')->assertJsonPath('data.totals.buying_funds', 1);
    }

    public function test_stock_activity_validates_input_and_requires_sign_in(): void
    {
        $stock = $this->seedActivityHoldings();

        $this->getJson(route('mutual-funds.stock-activity', ['stock_id' => $stock->id]))->assertUnauthorized();

        $user = User::factory()->subscribed('ELITE')->create();
        $this->actingAs($user)->getJson(route('mutual-funds.stock-activity', ['stock_id' => $stock->id, 'older' => '2020-01-01', 'newer' => '2026-10-01']))
            ->assertStatus(422)->assertJsonValidationErrors('older');
        $this->actingAs($user)->getJson(route('mutual-funds.stock-activity', ['stock_id' => $stock->id, 'older' => '2026-10-01', 'newer' => '2026-10-01']))
            ->assertStatus(422)->assertJsonValidationErrors('newer');
        $this->actingAs($user)->getJson(route('mutual-funds.stock-activity', ['older' => '2026-09-01', 'newer' => '2026-10-01']))
            ->assertStatus(422)->assertJsonValidationErrors('stock_id');
    }

    public function test_trend_page_makes_stocks_and_changes_open_the_fund_house_dialog(): void
    {
        $this->seedActivityHoldings();

        $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.index', ['category' => 'Small Cap', 'total_periods' => 1, 'target_count' => 1, 'market_category' => 'ALL']))
            ->assertOk()
            ->assertSee('data-stock-activity', false)
            ->assertSee('id="mf-stock-activity"', false)
            ->assertSee('mutual-funds\/stock-activity', false)
            ->assertSee('Click to see which fund houses', false);
    }

    public function test_the_stock_filter_shows_only_that_company_even_when_funds_spell_its_name_differently(): void
    {
        $focus = Stock::create(['symbol' => 'CONCORDBIO', 'company_name' => 'Concord Biotech Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        $linked = Stock::create(['symbol' => 'OTHERCO', 'company_name' => 'Other Company Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        // Concord appears unlinked, under the funds' own spelling; another company is linked.
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 2.0, null, 'Alpha AMC', 'Concord Biotech Ltd.');
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 4.0, null, 'Alpha AMC', 'Concord Biotech Ltd.');
        $this->addHolding('Scheme Beta', '2026-09-01', 'Sep-26', 3.0, null, 'Beta AMC', 'Concord Biotech Ltd.');
        $this->addHolding('Scheme Beta', '2026-10-01', 'Oct-26', 1.0, null, 'Beta AMC', 'Concord Biotech Ltd.');
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 5.0, $linked->id, 'Alpha AMC', 'Other Company Ltd.');
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 6.0, $linked->id, 'Alpha AMC', 'Other Company Ltd.');

        $response = $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.index', ['stock' => 'concordbio', 'market_category' => 'ALL', 'total_periods' => 1, 'target_count' => 1]));

        $response->assertOk()
            ->assertSee('Showing mutual fund activity for')
            ->assertSee('Concord Biotech Limited')
            ->assertDontSee('Other Company')
            ->assertSee('1 buy / 1 sell')
            ->assertSee('name="stock" value="CONCORDBIO"', false)
            ->assertSee('Back to its 360° report')
            ->assertSee("document.querySelector('[data-stock-activity]')?.click()", false);
        $this->assertSame($focus->id, collect($response->viewData('matrix')['stocks'])->pluck('stock_id')->unique()->first());
    }

    public function test_an_unknown_stock_symbol_falls_back_to_all_stocks_with_a_notice(): void
    {
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 2.0);
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 4.0);

        $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.index', ['stock' => 'NOSUCH', 'market_category' => 'ALL', 'total_periods' => 1, 'target_count' => 1]))
            ->assertOk()
            ->assertSee('We could not find a stock with the symbol')
            ->assertSee('Example Company');
    }

    public function test_the_fund_house_dialog_also_finds_rows_stored_under_the_funds_spelling(): void
    {
        $stock = Stock::create(['symbol' => 'CONCORDBIO', 'company_name' => 'Concord Biotech Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        $this->addHolding('Scheme Alpha', '2026-09-01', 'Sep-26', 2.0, null, 'Alpha AMC', 'Concord Biotech Ltd.');
        $this->addHolding('Scheme Alpha', '2026-10-01', 'Oct-26', 4.0, null, 'Alpha AMC', 'Concord Biotech Ltd.');

        $this->actingAs(User::factory()->subscribed('ELITE')->create())->getJson(route('mutual-funds.stock-activity', ['stock_id' => $stock->id, 'older' => '2026-09-01', 'newer' => '2026-10-01']))
            ->assertOk()
            ->assertJsonPath('data.totals.buying_funds', 1)
            ->assertJsonPath('data.amcs.0.amc', 'Alpha AMC');
    }

    public function test_the_360_report_links_to_the_stock_specific_page(): void
    {
        $user = User::factory()->subscribed('ELITE')->create();
        $stock = Stock::create(['symbol' => 'CONCORDBIO', 'company_name' => 'Concord Biotech Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        foreach (['S1', 'S2'] as $scheme) {
            $this->addHolding($scheme, '2026-09-01', 'Sep-26', 2.0, $stock->id, 'Alpha AMC', 'Concord Biotech Limited');
            $this->addHolding($scheme, '2026-10-01', 'Oct-26', 3.0, $stock->id, 'Alpha AMC', 'Concord Biotech Limited');
        }

        $this->actingAs($user)->get(route('insights.stock', $stock->symbol))
            ->assertOk()
            ->assertSee(e(route('mutual-funds.index', ['stock' => 'CONCORDBIO', 'market_category' => 'ALL'])), false)
            ->assertDontSee('search=CONCORDBIO', false);
    }

    private function addHolding(
        string $schemeName,
        string $month,
        string $monthLabel,
        float $weight,
        ?int $stockId = null,
        ?string $amc = null,
        string $stockName = 'Example Company'
    ): void {
        MutualFundHolding::create([
            'scheme_code' => $schemeName === 'Scheme Alpha' ? 1 : 2,
            'scheme_name' => $schemeName,
            'category' => 'Small Cap',
            'amc' => $amc,
            'stock_id' => $stockId,
            'stock_key' => 'FC:'.($stockId ?? '1001'),
            'stock_name' => $stockName,
            'month_label' => $monthLabel,
            'holding_month' => $month,
            'shares' => 100,
            'weight_pct' => $weight,
            'value_cr' => 10,
        ]);
    }
}
