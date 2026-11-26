<?php

namespace App\Console\Commands;

use App\Models\Stock;
use App\Services\ArchiveMarketDataService;
use App\Services\NseScraperService;
use App\Services\StrategyTradeSimulator;
use App\Services\TradingCalendarService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('nse:backfill-bhavcopy {--from= : First session (Y-m-d), defaults to the first archive date} {--to= : Last session (Y-m-d), defaults to the latest archive date} {--force : Re-fetch sessions that already have bars} {--delay=1 : Seconds to wait between NSE requests}')]
#[Description('Backfill daily OHLCV closes from NSE bhavcopy so strategy simulations can price every exit')]
class BackfillBhavcopyBarsCommand extends Command
{
    private const MIN_COMPLETE_SESSION_BAR_COUNT = 500;

    /** A session is complete when it holds at least this share of the typical session's bars. */
    private const COMPLETE_SESSION_SHARE = 0.9;

    public function handle(
        NseScraperService $scraper,
        ArchiveMarketDataService $marketData,
        TradingCalendarService $calendar,
    ): int {
        $sessions = StrategyTradeSimulator::buildSessions($marketData->tradingDates(), $calendar);
        if ($sessions === []) {
            $this->warn('No archive dates found; nothing to backfill.');

            return self::SUCCESS;
        }

        $from = (string) ($this->option('from') ?: $sessions[0]);
        $to = (string) ($this->option('to') ?: end($sessions));
        $sessions = array_values(array_filter($sessions, static fn (string $date): bool => $date >= $from && $date <= $to));

        $stockIds = Stock::query()->pluck('id', 'symbol');
        $barsPerDate = DB::table('ohlcv_bars')->selectRaw('bar_date, COUNT(*) AS bars')->groupBy('bar_date')->pluck('bars', 'bar_date');
        $typicalBarCount = $barsPerDate->isEmpty() ? 0 : (int) $barsPerDate->sort()->values()->get(intdiv($barsPerDate->count(), 2));
        $completeThreshold = max(self::MIN_COMPLETE_SESSION_BAR_COUNT, (int) floor($typicalBarCount * self::COMPLETE_SESSION_SHARE));
        // Stocks added after the last backfill (or never priced) have no history at all. Complete sessions
        // are still fetched for them, but only their rows are written, so nothing already stored is rewritten.
        $withoutHistory = Stock::query()
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ohlcv_bars')->whereColumn('ohlcv_bars.stock_id', 'stocks.id'))
            ->pluck('id', 'symbol');
        if ($withoutHistory->isNotEmpty() && ! $this->option('force')) {
            $this->line("{$withoutHistory->count()} stocks have no price history yet; filling them in.");
        }
        $summary = ['fetched' => 0, 'skipped' => 0, 'unavailable' => 0, 'bars' => 0];

        foreach ($sessions as $date) {
            $existing = (int) ($barsPerDate[$date.' 00:00:00'] ?? $barsPerDate[$date] ?? 0);
            $sessionComplete = $existing >= $completeThreshold;
            $onlyFillNewStocks = ! $this->option('force') && $sessionComplete && $withoutHistory->isNotEmpty();
            if (! $this->option('force') && $sessionComplete && $withoutHistory->isEmpty()) {
                $summary['skipped']++;

                continue;
            }

            $result = $scraper->fetchBhavcopy($date);
            if (! $result['success']) {
                $this->warn("{$date}: bhavcopy unavailable ({$result['error']})");
                $summary['unavailable']++;

                continue;
            }

            $records = [];
            foreach ($scraper->parseBhavcopyCsv($result['csv']) as $bar) {
                $stockId = ($onlyFillNewStocks ? $withoutHistory : $stockIds)[$bar['symbol']] ?? null;
                if ($stockId === null || $bar['close'] === null || $bar['close'] <= 0) {
                    continue;
                }

                $records[] = [
                    'stock_id' => $stockId,
                    'bar_date' => $date,
                    'open' => $bar['open'],
                    'high' => $bar['high'],
                    'low' => $bar['low'],
                    'close' => $bar['close'],
                    'volume' => $bar['volume'],
                    'source' => 'NSE',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            foreach (array_chunk($records, 500) as $chunk) {
                DB::table('ohlcv_bars')->upsert($chunk, ['stock_id', 'bar_date'], ['open', 'high', 'low', 'close', 'volume', 'source', 'updated_at']);
            }

            $summary['fetched']++;
            $summary['bars'] += count($records);
            $this->line("{$date}: stored ".count($records).' bars');

            if ((int) $this->option('delay') > 0) {
                sleep((int) $this->option('delay'));
            }
        }

        $this->info("Fetched {$summary['fetched']} sessions ({$summary['bars']} bars), skipped {$summary['skipped']} complete, {$summary['unavailable']} unavailable.");

        return self::SUCCESS;
    }
}
