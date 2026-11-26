<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\Stock;
use App\Services\NseScraperService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

class BackfillBhavcopyBarsCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_backfill_stores_closes_for_tracked_stocks_on_every_missing_session(): void
    {
        $tracked = Stock::create(['symbol' => 'TRACKED', 'company_name' => 'Tracked Ltd', 'series' => 'EQ']);
        foreach (['2026-11-20', '2026-11-24'] as $date) {
            Daily52wHigh::create(['stock_id' => $tracked->id, 'trade_date' => $date, 'ltp' => 100, 'p_change' => 1]);
        }

        $this->mock(NseScraperService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('fetchBhavcopy')->times(3)->andReturn(['success' => true, 'csv' => 'csv', 'url' => '', 'error' => null]);
            $mock->shouldReceive('parseBhavcopyCsv')->times(3)->andReturn([
                ['symbol' => 'TRACKED', 'series' => 'EQ', 'open' => 99.0, 'high' => 103.0, 'low' => 98.0, 'close' => 101.5, 'volume' => 1000, 'turnover' => 0.0],
                ['symbol' => 'UNTRACKED', 'series' => 'EQ', 'open' => 1.0, 'high' => 1.0, 'low' => 1.0, 'close' => 1.0, 'volume' => 1, 'turnover' => 0.0],
            ]);
        });

        $this->artisan('nse:backfill-bhavcopy', ['--delay' => 0])
            ->expectsOutputToContain('Fetched 3 sessions (3 bars)')
            ->assertSuccessful();

        // 20 Nov (Fri), 23 Nov (Mon, no archive data) and 24 Nov (Tue) are the sessions in range.
        $this->assertDatabaseCount('ohlcv_bars', 3);
        $this->assertDatabaseHas('ohlcv_bars', ['stock_id' => $tracked->id, 'close' => 101.5]);
    }

    public function test_stocks_with_no_price_history_are_filled_in_without_rewriting_existing_prices(): void
    {
        // A "complete" session: 500 stocks already have a close for it.
        $rows = [];
        for ($i = 0; $i < 500; $i++) {
            $rows[] = ['symbol' => "OLD{$i}", 'company_name' => "Old {$i} Limited", 'series' => 'EQ', 'asset_class' => 'EQUITY', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('stocks')->insert($rows);
        $oldIds = Stock::query()->where('symbol', 'like', 'OLD%')->pluck('id');
        DB::table('ohlcv_bars')->insert($oldIds->map(fn (int $id): array => [
            'stock_id' => $id, 'bar_date' => '2026-11-20', 'open' => 10, 'high' => 10, 'low' => 10, 'close' => 10, 'volume' => 1, 'source' => 'OLD', 'created_at' => now(), 'updated_at' => now(),
        ])->all());
        $newcomer = Stock::create(['symbol' => 'NEWCO', 'company_name' => 'Newco Limited', 'series' => 'EQ']);
        Daily52wHigh::create(['stock_id' => $oldIds->first(), 'trade_date' => '2026-11-20', 'ltp' => 10, 'p_change' => 1]);

        $this->mock(NseScraperService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('fetchBhavcopy')->once()->andReturn(['success' => true, 'csv' => 'csv', 'url' => '', 'error' => null]);
            $mock->shouldReceive('parseBhavcopyCsv')->once()->andReturn([
                ['symbol' => 'OLD0', 'series' => 'EQ', 'open' => 99.0, 'high' => 99.0, 'low' => 99.0, 'close' => 99.0, 'volume' => 5, 'turnover' => 0.0],
                ['symbol' => 'NEWCO', 'series' => 'EQ', 'open' => 50.0, 'high' => 52.0, 'low' => 49.0, 'close' => 51.5, 'volume' => 700, 'turnover' => 0.0],
            ]);
        });

        $this->artisan('nse:backfill-bhavcopy', ['--delay' => 0])
            ->expectsOutputToContain('1 stocks have no price history yet')
            ->assertSuccessful();

        $this->assertDatabaseHas('ohlcv_bars', ['stock_id' => $newcomer->id, 'close' => 51.5]);
        $this->assertSame(10.0, (float) DB::table('ohlcv_bars')->where('stock_id', $oldIds->first())->value('close'), 'Existing prices are never rewritten in this mode.');
        $this->assertSame(501, DB::table('ohlcv_bars')->count());
    }
}
