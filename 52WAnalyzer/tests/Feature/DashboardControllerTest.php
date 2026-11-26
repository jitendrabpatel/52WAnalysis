<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\DailySummary;
use App\Models\DailyVolumeGainer;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_breakout_and_continuing_cards_use_counts_from_high_records_not_stale_summary(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $newStock = Stock::create([
            'symbol' => 'NEWBREAK',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $continuingStock = Stock::create([
            'symbol' => 'STREAK',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);

        Daily52wHigh::create([
            'stock_id' => $newStock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 100,
            'high_price' => 101,
            'p_change' => 2,
            'consecutive_days' => 1,
            'is_new' => true,
        ]);
        Daily52wHigh::create([
            'stock_id' => $continuingStock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 100,
            'high_price' => 101,
            'p_change' => 2,
            'consecutive_days' => 2,
            'is_new' => false,
        ]);
        DailySummary::create([
            'trade_date' => '2026-11-23',
            'category' => '52WH',
            'total_count' => 2,
            'new_count' => 0,
            'repeated_count' => 0,
            'dropped_count' => 0,
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard', ['date' => '2026-11-23']));

        $response->assertOk()
            ->assertViewHas('new52whCount', 1)
            ->assertViewHas('continuingCount', 1)
            ->assertSee('NEWBREAK')
            ->assertSee('STREAK');
    }

    public function test_holiday_date_falls_back_to_the_latest_available_52_week_high_data(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $stock = Stock::create([
            'symbol' => 'HOLIDAYHIGH',
            'company_name' => 'Holiday High Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        DB::table('daily_52w_highs')->insert([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23 00:00:00',
            'ltp' => 100,
            'high_price' => 101,
            'p_change' => 2,
            'consecutive_days' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard', ['date' => '2026-11-24']));

        $response->assertOk()
            ->assertSee('HOLIDAYHIGH')
            ->assertViewHas('selectedDate', '2026-11-23')
            ->assertViewHas('dateWasAdjusted', true)
            ->assertViewHas('records', fn ($records): bool => $records->total() === 1);
    }

    public function test_market_category_filters_dashboard_rows_and_volume_counts(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $mainBoardStock = Stock::create([
            'symbol' => 'MAINBOARD',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $smeStock = Stock::create([
            'symbol' => 'SMECO-SM',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);

        foreach ([$mainBoardStock, $smeStock] as $stock) {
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

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'date' => '2026-11-23',
            'category' => 'SME',
        ]));

        $response->assertOk()
            ->assertSee('SMECO')
            ->assertDontSee('MAINBOARD')
            ->assertSee('id="dashboard-filter-drawer"', false)
            ->assertSee('aria-label="52-week high stock results"', false)
            ->assertSee('data-table-export="csv"', false)
            ->assertSee('data-table-export="excel"', false)
            ->assertSee('data-label="LTP (₹)"', false)
            ->assertViewHas('total52whCount', 1)
            ->assertViewHas('totalVgCount', 1);
    }

    public function test_sector_and_market_cap_filters_narrow_dashboard_rows(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $technologyStock = Stock::create([
            'symbol' => 'TECHCAP',
            'company_name' => 'Technology Cap Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Information Technology',
            'market_cap_cr' => 2400,
        ]);
        $healthcareStock = Stock::create([
            'symbol' => 'HEALTHCAP',
            'company_name' => 'Healthcare Cap Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Healthcare',
            'market_cap_cr' => 12000,
        ]);

        foreach ([$technologyStock, $healthcareStock] as $stock) {
            Daily52wHigh::create([
                'stock_id' => $stock->id,
                'trade_date' => '2026-11-23',
                'ltp' => 100,
                'high_price' => 101,
                'p_change' => 2,
                'consecutive_days' => 1,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'date' => '2026-11-23',
            'sector' => 'Information Technology',
            'market_cap_min' => 1000,
            'market_cap_max' => 5000,
        ]));

        $response->assertOk()
            ->assertSee('TECHCAP')
            ->assertDontSee('HEALTHCAP')
            ->assertViewHas('records', fn ($records): bool => $records->total() === 1);
    }

    public function test_dashboard_rejects_a_market_cap_range_with_minimum_above_maximum(): void
    {
        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson(route('dashboard', ['market_cap_min' => 5000, 'market_cap_max' => 1000]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['market_cap_max']);
    }

    public function test_dashboard_search_matches_stock_sectors(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $technologyStock = Stock::create([
            'symbol' => 'TECHSTOCK',
            'company_name' => 'Technology Stock Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Information Technology',
        ]);
        $otherStock = Stock::create([
            'symbol' => 'OTHERSTOCK',
            'company_name' => 'Other Stock Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Consumer Goods',
        ]);

        foreach ([$technologyStock, $otherStock] as $stock) {
            Daily52wHigh::create([
                'stock_id' => $stock->id,
                'trade_date' => '2026-11-23',
                'ltp' => 100,
                'high_price' => 101,
                'p_change' => 2,
                'consecutive_days' => 1,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'date' => '2026-11-23',
            'search' => 'technology',
        ]));

        $response->assertOk()
            ->assertViewHas('records', fn ($records): bool => $records->total() === 1
                && $records->first()?->stock->symbol === 'TECHSTOCK');
    }

    public function test_etf_company_names_override_generic_equity_metadata_without_symbol_false_positives(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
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
                'high_price' => 101,
                'p_change' => 2,
                'consecutive_days' => 1,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'date' => '2026-11-23',
            'category' => 'ETF',
        ]));

        $response->assertOk()
            ->assertSee('BANKETF')
            ->assertDontSee('JETFREIGHT')
            ->assertViewHas('records', fn ($records): bool => $records->total() === 1);

        $this->assertSame('ETF', $etf->fresh()->asset_class);
        $this->assertSame('ETF', $etf->marketCategoryKey());
        $this->assertSame('MAIN_BOARD', $ordinaryStock->marketCategoryKey());
        $this->assertTrue(Stock::query()->marketCategory('MAIN_BOARD')->whereKey($ordinaryStock->id)->exists());
    }
}
