<?php

namespace Tests\Feature;

use App\Models\DailyVolumeGainer;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VolumeGainersControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_holiday_date_falls_back_to_volume_gainers_from_the_previous_trading_day(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $stock = Stock::create([
            'symbol' => 'HOLIDAYVOL',
            'company_name' => 'Holiday Volume Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        DB::table('daily_volume_gainers')->insert([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23 00:00:00',
            'ltp' => 100,
            'week1_change' => 3.5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('volume-gainers.index', ['date' => '2026-11-24']));

        $response->assertOk()
            ->assertSee('HOLIDAYVOL')
            ->assertSee('3.5x')
            ->assertViewHas('selectedDate', '2026-11-23')
            ->assertViewHas('dateWasAdjusted', true)
            ->assertViewHas('totalGainers', 1);
    }

    public function test_empty_volume_gainer_data_renders_without_a_top_gainer(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->get(route('volume-gainers.index'));

        $response->assertOk()
            ->assertSee('N/A')
            ->assertSee('No Volume Gainer records match your criteria for this date.')
            ->assertViewHas('topGainer', null);
    }

    public function test_market_category_filters_volume_gainers(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $mainBoardStock = Stock::create([
            'symbol' => 'MAINVOL',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $smeStock = Stock::create([
            'symbol' => 'SMEVOL',
            'series' => 'SM',
            'asset_class' => 'EQUITY',
        ]);

        foreach ([$mainBoardStock, $smeStock] as $stock) {
            DailyVolumeGainer::create([
                'stock_id' => $stock->id,
                'trade_date' => '2026-11-23',
                'ltp' => 100,
                'week1_change' => 2,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('volume-gainers.index', [
            'date' => '2026-11-23',
            'category' => 'SME',
        ]));

        $response->assertOk()
            ->assertSee('SMEVOL')
            ->assertDontSee('MAINVOL')
            ->assertViewHas('totalGainers', 1)
            ->assertViewHas('topGainer', fn ($topGainer): bool => $topGainer?->stock?->symbol === 'SMEVOL');
    }

    public function test_etf_series_is_filterable_as_a_separate_market_category(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $etfStock = Stock::create([
            'symbol' => 'INDEXETF',
            'series' => 'ETF',
            'asset_class' => 'ETF',
        ]);
        DailyVolumeGainer::create([
            'stock_id' => $etfStock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 100,
            'week1_change' => 2,
        ]);

        $response = $this->actingAs($admin)->get(route('volume-gainers.index', [
            'date' => '2026-11-23',
            'category' => 'ETF',
        ]));

        $response->assertOk()
            ->assertSee('INDEXETF')
            ->assertSee('id="volume-gainer-filters"', false)
            ->assertSee('aria-label="Volume gainer stock results"', false)
            ->assertSee('data-table-export="csv"', false)
            ->assertSee('data-table-export="excel"', false)
            ->assertSee('data-label="LTP (₹)"', false)
            ->assertViewHas('totalGainers', 1)
            ->assertViewHas('topGainer', fn ($topGainer): bool => $topGainer?->stock?->marketCategoryLabel() === 'ETF');
    }

    public function test_sector_and_market_cap_filters_narrow_volume_gainers(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $admin = User::factory()->create(['role' => 'admin']);
        $technologyStock = Stock::create([
            'symbol' => 'TECHVOL',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Information Technology',
            'market_cap_cr' => 2400,
        ]);
        $healthcareStock = Stock::create([
            'symbol' => 'HEALTHVOL',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Healthcare',
            'market_cap_cr' => 12000,
        ]);

        foreach ([$technologyStock, $healthcareStock] as $stock) {
            DailyVolumeGainer::create([
                'stock_id' => $stock->id,
                'trade_date' => '2026-11-23',
                'ltp' => 100,
                'week1_change' => 2,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('volume-gainers.index', [
            'date' => '2026-11-23',
            'sector' => 'Information Technology',
            'market_cap_min' => 1000,
            'market_cap_max' => 5000,
        ]));

        $response->assertOk()
            ->assertSee('TECHVOL')
            ->assertDontSee('HEALTHVOL')
            ->assertViewHas('gainers', fn ($gainers): bool => $gainers->total() === 1);
    }
}
