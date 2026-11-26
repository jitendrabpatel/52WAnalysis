<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\Stock;
use App\Models\TradeSetup;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class TradingEngineControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_candidate_page_uses_latest_archive_signals_instead_of_stale_trade_setups(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $confluenceStock = Stock::create(['symbol' => 'JSONHIGH', 'company_name' => 'JSON High Ltd', 'series' => 'EQ']);
        $volumeStock = Stock::create(['symbol' => 'JSONVOL', 'company_name' => 'JSON Volume Ltd', 'series' => 'EQ']);
        $staleStock = Stock::create(['symbol' => 'STALESETUP', 'company_name' => 'Old Setup Ltd', 'series' => 'EQ']);

        Daily52wHigh::create([
            'stock_id' => $confluenceStock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 100,
            'p_change' => 2,
            'consecutive_days' => 3,
        ]);
        DailyVolumeGainer::create([
            'stock_id' => $confluenceStock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 100,
            'week1_change' => 4,
            'confidence' => '★★',
        ]);
        DailyVolumeGainer::create([
            'stock_id' => $volumeStock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 50,
            'p_change' => 1,
            'week1_change' => 2,
            'confidence' => '★',
        ]);
        TradeSetup::create([
            'stock_id' => $staleStock->id,
            'trade_date' => '2026-11-20',
            'entry_price' => 999,
            'stop_loss' => 900,
            'status' => 'CANDIDATE',
        ]);

        $response = $this->actingAs($admin)->get(route('trading-engine.candidates'));

        $response->assertOk()
            ->assertSee('JSONHIGH')
            ->assertSee('JSONVOL')
            ->assertDontSee('STALESETUP')
            ->assertViewHas('archiveDate', '2026-11-23')
            ->assertViewHas('confluenceCount', 1)
            ->assertViewHas('candidates', function ($candidates): bool {
                return $candidates->total() === 2
                    && $candidates->getCollection()->firstWhere('source_type', 'BOTH')?->entry_price === 100.0;
            });
    }

    public function test_candidate_page_filters_etfs_and_does_not_match_tickers_containing_etf(): void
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

        $response = $this->actingAs($admin)->get(route('trading-engine.candidates', [
            'market_category' => 'ETF',
        ]));

        $response->assertOk()
            ->assertSee('BANKETF')
            ->assertDontSee('JETFREIGHT')
            ->assertViewHas('candidates', fn ($candidates): bool => $candidates->total() === 1);
    }
}
