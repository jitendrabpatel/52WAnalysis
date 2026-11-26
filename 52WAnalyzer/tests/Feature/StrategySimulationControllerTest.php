<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\Stock;
use App\Models\User;
use App\Services\FeatureAccess;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StrategySimulationControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Migrations seed these modules on hold; these tests exercise them while live.
        app(FeatureAccess::class)->reset('strategy_simulator');
    }

    public function test_simulation_uses_archive_dates_and_snapshot_prices_without_ohlcv_bars(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $stock = Stock::create(['symbol' => 'JSONBACK', 'company_name' => 'JSON Backtest Ltd', 'series' => 'EQ']);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-20',
            'ltp' => 100,
            'p_change' => 2,
        ]);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 110,
            'p_change' => 1,
        ]);

        $response = $this->actingAs($admin)->get(route('strategy-simulation.index', [
            'universe' => '52WH',
            'capital' => 10000,
            'from_date' => '2026-11-20',
            'to_date' => '2026-11-20',
            'active_strat' => 'btst',
        ]));

        $response->assertOk()
            ->assertViewHas('minDbDate', '2026-11-20')
            ->assertViewHas('maxDbDate', '2026-11-23')
            ->assertSee('JSONBACK');

        $strategies = $response->viewData('strategyResults');
        $this->assertSame(1, $strategies['btst']['total_trades']);
        $this->assertSame(1, $strategies['btst']['closed_trades']);
        $this->assertSame(1000.0, $strategies['btst']['total_pnl']);
    }

    public function test_simulation_filters_generic_equity_etfs_by_market_category(): void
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

        foreach ([$etf, $ordinaryStock] as $stock) {
            foreach (['2026-11-20' => 100, '2026-11-23' => 110] as $date => $price) {
                Daily52wHigh::create([
                    'stock_id' => $stock->id,
                    'trade_date' => $date,
                    'ltp' => $price,
                    'p_change' => 2,
                ]);
            }
        }

        $response = $this->actingAs($admin)->get(route('strategy-simulation.index', [
            'universe' => '52WH',
            'market_category' => 'ETF',
            'capital' => 10000,
            'from_date' => '2026-11-20',
            'to_date' => '2026-11-20',
            'active_strat' => 'btst',
        ]));

        $response->assertOk()
            ->assertSee('BANKETF')
            ->assertDontSee('MAINBOARD')
            ->assertViewHas('strategyResults', fn (array $results): bool => $results['btst']['total_trades'] === 1);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function archiveUniverseCases(): array
    {
        return [
            '52-week-high archive' => ['52WH', 2],
            'volume-gainer archive' => ['VG', 2],
            'same-day confluence' => ['BOTH', 1],
        ];
    }

    #[DataProvider('archiveUniverseCases')]
    public function test_simulation_uses_each_selected_json_universe(string $universe, int $expectedTrades): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $highOnly = Stock::create(['symbol' => 'HIGHONLY', 'series' => 'EQ']);
        $volumeOnly = Stock::create(['symbol' => 'VOLUMEONLY', 'series' => 'EQ']);
        $confluence = Stock::create(['symbol' => 'CONFLUENCE', 'series' => 'EQ']);

        foreach ([
            [$highOnly, 'high'],
            [$volumeOnly, 'volume'],
            [$confluence, 'both'],
        ] as [$stock, $source]) {
            if ($source !== 'volume') {
                foreach (['2026-11-20' => 100, '2026-11-23' => 110] as $date => $price) {
                    Daily52wHigh::create([
                        'stock_id' => $stock->id,
                        'trade_date' => $date,
                        'ltp' => $price,
                        'p_change' => 2,
                    ]);
                }
            }

            if ($source !== 'high') {
                foreach (['2026-11-20' => 100, '2026-11-23' => 110] as $date => $price) {
                    DailyVolumeGainer::create([
                        'stock_id' => $stock->id,
                        'trade_date' => $date,
                        'ltp' => $price,
                        'p_change' => 2,
                        'week1_change' => 2,
                    ]);
                }
            }
        }

        $response = $this->actingAs($admin)->get(route('strategy-simulation.index', [
            'universe' => $universe,
            'capital' => 10000,
            'from_date' => '2026-11-20',
            'to_date' => '2026-11-20',
            'active_strat' => 'btst',
        ]));

        $response->assertOk();
        $strategies = $response->viewData('strategyResults');
        $this->assertSame($expectedTrades, $strategies['btst']['total_trades']);
        $this->assertSame($expectedTrades, $strategies['btst']['closed_trades']);
    }

    public function test_forward_test_journal_records_exit_pnl_from_archive_quotes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $stock = Stock::create(['symbol' => 'JSONFORWARD', 'company_name' => 'JSON Forward Ltd', 'series' => 'EQ']);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-20',
            'ltp' => 100,
            'p_change' => 2,
        ]);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 110,
            'p_change' => 1,
        ]);

        $response = $this->actingAs($admin)->post(route('strategy-simulation.forward-test-journal'), [
            'strategy_key' => 'btst',
            'universe' => '52WH',
            'capital' => 10000,
            'from_date' => '2026-11-20',
            'to_date' => '2026-11-20',
            'mode' => 'CLOSED_ONLY',
        ]);

        $response->assertRedirect(route('journal.index'));
        $this->assertDatabaseHas('trade_journal', [
            'stock_id' => $stock->id,
            'status' => 'WON',
            'exit_price' => 110,
            'pnl' => 1000,
        ]);
    }

    public function test_elapsed_trades_without_prices_are_reported_as_no_data_and_flat_trades_count_as_closed(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $flat = Stock::create(['symbol' => 'FLATCO', 'company_name' => 'Flat Ltd', 'series' => 'EQ']);
        $missing = Stock::create(['symbol' => 'MISSINGCO', 'company_name' => 'Missing Ltd', 'series' => 'EQ']);
        $other = Stock::create(['symbol' => 'OTHERCO', 'company_name' => 'Other Ltd', 'series' => 'EQ']);

        foreach ([$flat, $missing] as $stock) {
            Daily52wHigh::create(['stock_id' => $stock->id, 'trade_date' => '2026-11-20', 'ltp' => 100, 'p_change' => 2]);
        }
        // Flat trade exits at the same price; MISSINGCO never trades again; OTHERCO only defines the next session.
        Daily52wHigh::create(['stock_id' => $flat->id, 'trade_date' => '2026-11-23', 'ltp' => 100, 'p_change' => 0]);
        Daily52wHigh::create(['stock_id' => $other->id, 'trade_date' => '2026-11-23', 'ltp' => 50, 'p_change' => 1]);

        $response = $this->actingAs($admin)->get(route('strategy-simulation.index', [
            'universe' => '52WH',
            'capital' => 10000,
            'from_date' => '2026-11-20',
            'to_date' => '2026-11-20',
            'active_strat' => 'btst',
        ]));

        $btst = $response->viewData('strategyResults')['btst'];
        $this->assertSame(2, $btst['total_trades']);
        $this->assertSame(1, $btst['closed_trades']);
        $this->assertSame(1, $btst['flats']);
        $this->assertSame(0, $btst['open_trades']);
        $this->assertSame(1, $btst['no_data_trades']);
    }
}
