<?php

namespace App\Services;

use App\Models\Daily52wHigh;
use App\Models\DailySummary;
use App\Models\DailyVolumeGainer;
use App\Models\DataArchive;
use App\Models\OhlcvBar;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DailyAnalysisService
{
    public function __construct(
        protected NseScraperService $scraper,
        protected VolumeGainersService $vgService,
        protected DataArchiveService $archiveService,
        protected TradingCalendarService $calendar,
    ) {}

    /**
     * Run the complete end-to-end daily data pipeline:
     * 1. Scrape 52-Week High list from NSE
     * 2. Ingest stocks, calculate streaks & 30-day appearances
     * 3. Scrape live Volume Gainers
     * 4. Scrape Bhavcopy, ingest OHLCV bars, and calculate market-wide volume gainers
     * 5. Compute Daily Summary deltas (New, Repeated, Dropped, Top Stock)
     * 6. Save raw files & metadata to DataArchive
     */
    public function runDailyAnalysis(?string $tradeDate = null, array $options = []): array
    {
        $force = ! empty($options['force']);
        $cumulative = ! empty($options['cumulative']);
        $intradayOnly = ! empty($options['intraday_only']);

        if (! $tradeDate) {
            $tradeDate = $this->calendar->getLatestTradingDay();
        } elseif (! $force && ! $this->calendar->isTradingDay($tradeDate)) {
            $reason = $this->calendar->getNonTradingReason($tradeDate);
            $latestTradingDay = $this->calendar->getLatestTradingDay($tradeDate);

            // If the latest actual trading day is already processed, do not duplicate
            if (Daily52wHigh::where('trade_date', $latestTradingDay)->exists()) {
                Log::info("Daily analysis skipped for non-trading date {$tradeDate} ({$reason}). Latest session {$latestTradingDay} is already in DB.");

                return [
                    'trade_date' => $latestTradingDay,
                    '52wh_count' => Daily52wHigh::where('trade_date', $latestTradingDay)->count(),
                    '52wh_new' => 0,
                    'vg_count' => DailyVolumeGainer::where('trade_date', $latestTradingDay)->count(),
                    'bhavcopy_bars' => OhlcvBar::where('bar_date', $latestTradingDay)->count(),
                    'market_wide_vg' => 0,
                    'archive_saved' => true,
                    'status' => 'SKIPPED_HOLIDAY',
                    'messages' => [
                        "Market is closed on {$tradeDate} ({$reason}).",
                        "Latest trading session is {$latestTradingDay} (already synced).",
                    ],
                ];
            } else {
                Log::info("Date {$tradeDate} is a non-trading day ({$reason}). Redirecting sync to latest valid trading day: {$latestTradingDay}.");
                $tradeDate = $latestTradingDay;
            }
        }

        Log::info("Starting daily analysis pipeline for date: {$tradeDate}");

        $result = [
            'trade_date' => $tradeDate,
            '52wh_count' => 0,
            'current_52wh_count' => 0,
            '52wh_new' => 0,
            'vg_count' => 0,
            'current_vg_count' => 0,
            'bhavcopy_bars' => 0,
            'market_wide_vg' => 0,
            'archive_saved' => false,
            'status' => 'PENDING',
            'messages' => [],
        ];

        // -------------------------------------------------------------
        // Step 1: 52-Week High Ingestion
        // -------------------------------------------------------------
        $res52wh = $this->scraper->fetch52WeekHighs();
        $raw52whRows = $res52wh['data'];
        $raw52whJson = $res52wh['raw'];

        if (! empty($raw52whRows)) {
            $count52wh = $this->process52WeekHighs($raw52whRows, $tradeDate);
            $result['52wh_count'] = $count52wh;
            $result['current_52wh_count'] = $count52wh;
            $result['messages'][] = "Ingested {$count52wh} 52-Week High stocks.";
        } else {
            $msg = $res52wh['error'] ?: 'NSE returned empty 52WH data (possible holiday or off-market hours).';
            Log::warning($msg);
            $result['messages'][] = $msg;
        }

        // -------------------------------------------------------------
        // Step 2: Live Volume Gainers Ingestion
        // -------------------------------------------------------------
        $resVg = $this->scraper->fetchLiveVolumeGainers();
        $rawVgRows = $resVg['data'];
        $rawVgJson = $resVg['raw'];

        if (! empty($rawVgRows)) {
            $countVg = $this->vgService->ingestLiveSnapshot($rawVgRows, $tradeDate);
            $result['vg_count'] = $countVg;
            $result['current_vg_count'] = $countVg;
            $result['messages'][] = "Ingested {$countVg} live Volume Gainer stocks from NSE.";
        } else {
            $msg = $resVg['error'] ?: 'NSE returned empty Volume Gainers data.';
            Log::warning($msg);
            $result['messages'][] = $msg;
        }

        $rawBhavCsv = null;
        if ($intradayOnly) {
            $result['messages'][] = 'Bhavcopy processing skipped for the intraday snapshot.';
        } else {
            // -------------------------------------------------------------
            // Step 3: Bhavcopy & Market-Wide Volume Gainers
            // -------------------------------------------------------------
            $resBhav = $this->scraper->fetchBhavcopy($tradeDate);
            $rawBhavCsv = $resBhav['csv'];

            if (! empty($rawBhavCsv)) {
                $parsedBars = $this->scraper->parseBhavcopyCsv($rawBhavCsv);
                $ingestedBars = $this->ingestBhavcopyBars($parsedBars, $tradeDate);
                $result['bhavcopy_bars'] = $ingestedBars;
                $result['messages'][] = "Ingested {$ingestedBars} OHLCV bars from Bhavcopy.";

                // Compute market-wide volume gainers from OHLCV bars (breaks the 25 limit!)
                $mwCount = $this->vgService->computeMarketWideVolumeGainers($tradeDate);
                $result['market_wide_vg'] = $mwCount;
                $result['messages'][] = "Market-wide scan identified {$mwCount} volume breakouts (>= 1.5x rolling avg).";
            } else {
                // Check if ohlcv_bars already exist for today (e.g. from prior runs or preloaded data)
                $existingBars = OhlcvBar::where('bar_date', $tradeDate)->count();
                if ($existingBars > 0) {
                    $mwCount = $this->vgService->computeMarketWideVolumeGainers($tradeDate);
                    $result['market_wide_vg'] = $mwCount;
                    $result['messages'][] = "Market-wide scan from existing bars identified {$mwCount} volume breakouts.";
                } else {
                    $result['messages'][] = "Bhavcopy not available yet for {$tradeDate}; market-wide scan skipped.";
                }
            }
        }

        // Total volume gainers count for today after live + market-wide
        $result['vg_count'] = DailyVolumeGainer::whereDate('trade_date', $tradeDate)->count();

        // -------------------------------------------------------------
        // Step 4: Compute Daily Summaries (52WH & VG)
        // -------------------------------------------------------------
        $summary52wh = $this->deriveDailySummary($tradeDate, '52WH');
        $summaryVg = $this->deriveDailySummary($tradeDate, 'VG');

        $result['52wh_new'] = $summary52wh->new_count ?? 0;

        // -------------------------------------------------------------
        // Step 5: Save Archive
        // -------------------------------------------------------------
        if ($cumulative) {
            if ($raw52whJson) {
                $raw52whJson = $this->archiveService->mergeSnapshotJson(
                    $this->archiveService->getRawContent($tradeDate, '52wh'),
                    $raw52whJson
                );
            }
            if ($rawVgJson) {
                $rawVgJson = $this->archiveService->mergeSnapshotJson(
                    $this->archiveService->getRawContent($tradeDate, 'vg'),
                    $rawVgJson
                );
            }

            $result['52wh_count'] = Daily52wHigh::whereDate('trade_date', $tradeDate)->count();
            $result['vg_count'] = DailyVolumeGainer::whereDate('trade_date', $tradeDate)->count();
            $result['messages'][] = 'Cumulative intraday snapshot preserved all symbols seen so far today.';
        }

        $archiveStatus = ($result['52wh_count'] > 0 || $result['vg_count'] > 0) ? 'COMPLETE' : 'PARTIAL';
        $archive = $this->archiveService->archiveDay(
            tradeDate: $tradeDate,
            raw52whJson: $raw52whJson ?: null,
            rawVgJson: $rawVgJson ?: null,
            rawBhavcopyCsv: $rawBhavCsv ?: null,
            total52wh: $result['52wh_count'],
            totalVg: $result['vg_count'],
            status: $archiveStatus,
            notes: implode(' | ', $result['messages'])
        );

        $result['archive_saved'] = (bool) $archive;
        $result['status'] = $archiveStatus;

        Log::info("Completed daily analysis pipeline for {$tradeDate}. 52WH: {$result['52wh_count']}, VG: {$result['vg_count']}");

        return $result;
    }

    /**
     * Import a previously downloaded 52-week-high and volume-gainer archive.
     *
     * @param  list<array<string, mixed>>  $rows52wh
     * @param  list<array<string, mixed>>  $rowsVg
     * @return array{trade_date: string, 52wh_count: int, vg_count: int}
     */
    public function importArchiveSnapshot(
        string $tradeDate,
        array $rows52wh,
        string $raw52whJson,
        array $rowsVg,
        string $rawVgJson
    ): array {
        return DB::transaction(function () use ($tradeDate, $rows52wh, $raw52whJson, $rowsVg, $rawVgJson): array {
            Daily52wHigh::whereDate('trade_date', $tradeDate)->delete();
            DailyVolumeGainer::whereDate('trade_date', $tradeDate)->delete();

            $count52wh = $this->process52WeekHighs($rows52wh, $tradeDate);
            $countVg = $this->importArchivedVolumeGainers($rowsVg, $tradeDate);

            $this->deriveDailySummary($tradeDate, '52WH');
            $this->deriveDailySummary($tradeDate, 'VG');

            $status = ($count52wh > 0 || $countVg > 0) ? 'COMPLETE' : 'PARTIAL';
            $this->archiveService->archiveDay(
                tradeDate: $tradeDate,
                raw52whJson: $raw52whJson,
                rawVgJson: $rawVgJson,
                total52wh: $count52wh,
                totalVg: $countVg,
                status: $status,
                notes: 'Imported 52-week-high and volume-gainer JSON archive.'
            );

            return [
                'trade_date' => $tradeDate,
                '52wh_count' => $count52wh,
                'vg_count' => $countVg,
            ];
        });
    }

    /**
     * Add the stocks an uploaded file lists that are not stored for the day yet; rows already stored
     * are kept as they are. Streaks on the following days are then recounted, since they may now run
     * through this day.
     *
     * @param  list<array<string, mixed>>  $rows52wh  rows in the NSE 52-week-high JSON format
     * @param  list<array<string, mixed>>  $rowsVg  rows with volume in shares and turnover in rupee lakh
     * @return array{52wh_added: int, 52wh_kept: int, vg_added: int, vg_kept: int, streaks_recounted: int}
     */
    public function mergeArchiveRows(string $tradeDate, array $rows52wh, array $rowsVg, string $note): array
    {
        return DB::transaction(function () use ($tradeDate, $rows52wh, $rowsVg, $note): array {
            $stored52wh = $this->storedSymbols(Daily52wHigh::class, $tradeDate);
            $storedVg = $this->storedSymbols(DailyVolumeGainer::class, $tradeDate);
            $new52wh = array_values(array_filter($rows52wh, fn (array $row): bool => ! isset($stored52wh[strtoupper((string) $row['symbol'])])));
            $newVg = array_values(array_filter($rowsVg, fn (array $row): bool => ! isset($storedVg[strtoupper((string) $row['symbol'])])));

            $added52wh = $new52wh === [] ? 0 : $this->process52WeekHighs($new52wh, $tradeDate);
            $addedVg = $newVg === [] ? 0 : $this->importArchivedVolumeGainers($newVg, $tradeDate);
            $recounted = 0;
            if ($added52wh > 0) {
                $this->deriveDailySummary($tradeDate, '52WH');
                $recounted = $this->recountStreaksAfter($tradeDate);
            }
            if ($addedVg > 0) {
                $this->deriveDailySummary($tradeDate, 'VG');
            }

            $total52wh = Daily52wHigh::whereDate('trade_date', $tradeDate)->count();
            $totalVg = DailyVolumeGainer::whereDate('trade_date', $tradeDate)->count();
            $archive = DataArchive::whereDate('trade_date', $tradeDate)->first();
            $notes = trim(($archive?->notes ? $archive->notes.' ' : '').$note);
            if ($archive) {
                $archive->fill(['total_52wh' => $total52wh, 'total_vg' => $totalVg, 'status' => 'COMPLETE', 'notes' => mb_substr($notes, -1000)])->save();
            } else {
                DataArchive::create(['trade_date' => $tradeDate, 'source' => 'UPLOAD', 'total_52wh' => $total52wh, 'total_vg' => $totalVg, 'status' => 'COMPLETE', 'notes' => $note]);
            }

            return [
                '52wh_added' => $added52wh,
                '52wh_kept' => count($rows52wh) - count($new52wh),
                'vg_added' => $addedVg,
                'vg_kept' => count($rowsVg) - count($newVg),
                'streaks_recounted' => $recounted,
            ];
        });
    }

    /**
     * Symbols already stored for the day, as a lookup.
     *
     * @param  class-string<Daily52wHigh|DailyVolumeGainer>  $model
     * @return array<string, true>
     */
    public function storedSymbols(string $model, string $tradeDate): array
    {
        return $model::query()->whereDate('trade_date', $tradeDate)->join('stocks', 'stocks.id', '=', 'stock_id')
            ->pluck('stocks.symbol')->mapWithKeys(fn (string $symbol): array => [strtoupper($symbol) => true])->all();
    }

    /**
     * Recount 52-week-high streaks and 30-day appearances for every day after $tradeDate (needed when a
     * missed day is filled in later). Returns how many rows changed.
     */
    public function recountStreaksAfter(string $tradeDate): int
    {
        $tradeDate = substr($tradeDate, 0, 10);
        $dates = Daily52wHigh::query()->distinct()->orderBy('trade_date')->pluck('trade_date')
            ->map(fn ($date): string => substr((string) $date, 0, 10))->unique()->values()->all();
        $start = array_search($tradeDate, $dates, true);
        if ($start === false || $start === count($dates) - 1) {
            return 0;
        }

        $byDate = [];
        DB::table('daily_52w_highs')->whereDate('trade_date', '>=', $dates[max(0, $start - 30)])
            ->orderBy('id')->get(['id', 'stock_id', 'trade_date', 'consecutive_days', 'total_appearances_30d', 'is_new'])
            ->each(function (object $row) use (&$byDate): void {
                $byDate[substr((string) $row->trade_date, 0, 10)][(int) $row->stock_id] = $row;
            });

        $changed = 0;
        for ($index = $start + 1; $index < count($dates); $index++) {
            $date = $dates[$index];
            $previous = $byDate[$dates[$index - 1]] ?? [];
            $window = array_slice($dates, max(0, $index - 29), $index - max(0, $index - 29) + 1);
            $dateChanged = false;
            foreach ($byDate[$date] ?? [] as $stockId => $row) {
                $consecutive = isset($previous[$stockId]) ? (int) $previous[$stockId]->consecutive_days + 1 : 1;
                $appearances = count(array_filter($window, fn (string $day): bool => isset($byDate[$day][$stockId])));
                if ((int) $row->consecutive_days === $consecutive && (int) $row->total_appearances_30d === $appearances) {
                    continue;
                }
                DB::table('daily_52w_highs')->where('id', $row->id)->update(['consecutive_days' => $consecutive, 'total_appearances_30d' => $appearances, 'is_new' => $consecutive === 1]);
                $row->consecutive_days = $consecutive;
                $row->total_appearances_30d = $appearances;
                $changed++;
                $dateChanged = true;
            }
            if ($dateChanged) {
                $this->deriveDailySummary($date, '52WH');
            }
        }

        return $changed;
    }

    /**
     * Process and insert 52-Week High records with streak and 30-day appearance tracking.
     */
    protected function process52WeekHighs(array $rows, string $tradeDate): int
    {
        // Find previous distinct trading date in daily_52w_highs before today
        $prevDate = Daily52wHigh::where('trade_date', '<', $tradeDate)
            ->max('trade_date');

        // Fetch previous day streaks in memory for fast lookup
        $prevStreaks = [];
        if ($prevDate) {
            $prevRecords = Daily52wHigh::where('trade_date', $prevDate)
                ->pluck('consecutive_days', 'stock_id')
                ->toArray();
            $prevStreaks = $prevRecords;
        }

        // Last 30 distinct trading dates up to today
        $last30Dates = Daily52wHigh::where('trade_date', '<=', $tradeDate)
            ->distinct()
            ->orderBy('trade_date', 'desc')
            ->limit(30)
            ->pluck('trade_date')
            ->toArray();

        $count = 0;
        foreach ($rows as $row) {
            $symbol = strtoupper(trim($row['symbol'] ?? ''));
            if (empty($symbol)) {
                continue;
            }

            $company = trim($row['comapnyName'] ?? $row['companyName'] ?? $row['company'] ?? '');
            $series = strtoupper(trim($row['series'] ?? 'EQ'));
            $stock = Stock::firstOrNew(['symbol' => $symbol]);
            $stock->updateListingDetails($series, $company !== '' ? $company : null);

            // Calculate streak
            $consecutive = isset($prevStreaks[$stock->id]) ? ($prevStreaks[$stock->id] + 1) : 1;
            $isNew = ($consecutive === 1);

            // Calculate 30-day appearances
            $appearances30d = Daily52wHigh::where('stock_id', $stock->id)
                ->whereIn('trade_date', $last30Dates)
                ->whereDate('trade_date', '!=', $tradeDate)
                ->count() + 1;

            $ltp = isset($row['ltp']) ? (float) $row['ltp'] : null;
            $high = isset($row['new52WHL']) ? (float) $row['new52WHL'] : (isset($row['high']) ? (float) $row['high'] : null);
            $prevClose = isset($row['prevClose']) ? (float) $row['prevClose'] : null;
            $change = isset($row['change']) ? (float) $row['change'] : null;
            $pChange = isset($row['pChange']) ? (float) $row['pChange'] : null;
            $prev52WHL = isset($row['prev52WHL']) ? (float) $row['prev52WHL'] : null;
            $prev52WDate = null;
            if (! empty($row['prevHLDate'])) {
                try {
                    $d = date_create((string) $row['prevHLDate']);
                    if ($d instanceof \DateTimeInterface) {
                        $prev52WDate = $d->format('Y-m-d');
                    }
                } catch (\Throwable) {
                }
            }

            $attributes = [
                'ltp' => $ltp,
                'high_price' => $high ?: $ltp,
                'prev_close' => $prevClose,
                'change_val' => $change,
                'p_change' => $pChange,
                'prev_52w_high' => $prev52WHL,
                'prev_52w_date' => $prev52WDate,
                'consecutive_days' => $consecutive,
                'total_appearances_30d' => $appearances30d,
                'is_new' => $isNew,
            ];
            $dailyHigh = Daily52wHigh::where('stock_id', $stock->id)
                ->whereDate('trade_date', $tradeDate)
                ->first();

            if ($dailyHigh) {
                $dailyHigh->fill($attributes)->save();
            } else {
                Daily52wHigh::create([
                    'stock_id' => $stock->id,
                    'trade_date' => $tradeDate,
                    ...$attributes,
                ]);
            }

            $count++;
        }

        return $count;
    }

    /**
     * Import a historical volume snapshot without incrementing live intraday session counts.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    protected function importArchivedVolumeGainers(array $rows, string $tradeDate): int
    {
        $count = 0;

        foreach ($rows as $row) {
            $symbol = strtoupper(trim((string) ($row['symbol'] ?? '')));
            if ($symbol === '') {
                continue;
            }

            $company = trim((string) ($row['companyName'] ?? $row['company'] ?? ''));
            $stock = Stock::firstOrNew(['symbol' => $symbol]);
            $series = trim((string) ($row['series'] ?? $stock->series ?? 'EQ'));
            $stock->updateListingDetails($series, $company !== '' ? $company : null);

            $confidence = (string) ($row['confidence'] ?? '★');
            $sessionsSeen = match ($confidence) {
                '★★' => 2,
                '★★★' => 3,
                default => 1,
            };

            DailyVolumeGainer::updateOrCreate(
                [
                    'stock_id' => $stock->id,
                    'trade_date' => $tradeDate,
                ],
                [
                    'volume' => isset($row['volume']) ? (int) $row['volume'] : null,
                    'week1_avg_volume' => isset($row['week1AvgVolume']) ? (int) $row['week1AvgVolume'] : null,
                    'week1_change' => isset($row['week1volChange'])
                        ? (float) $row['week1volChange']
                        : (isset($row['week1Change']) ? (float) $row['week1Change'] : null),
                    'week2_avg_volume' => isset($row['week2AvgVolume']) ? (int) $row['week2AvgVolume'] : null,
                    'week2_change' => isset($row['week2volChange'])
                        ? (float) $row['week2volChange']
                        : (isset($row['week2Change']) ? (float) $row['week2Change'] : null),
                    'ltp' => isset($row['ltp']) ? (float) $row['ltp'] : null,
                    'p_change' => isset($row['pChange']) ? (float) $row['pChange'] : null,
                    'turnover_lakhs' => isset($row['turnover'])
                        ? (float) $row['turnover']
                        : (isset($row['turnoverLakhs']) ? (float) $row['turnoverLakhs'] : null),
                    'sessions_seen' => $sessionsSeen,
                    'confidence' => $confidence,
                ]
            );

            $count++;
        }

        return $count;
    }

    /**
     * Bulk insert/update OHLCV bars from Bhavcopy.
     */
    protected function ingestBhavcopyBars(array $bars, string $tradeDate): int
    {
        $count = 0;
        $chunks = array_chunk($bars, 500);

        foreach ($chunks as $chunk) {
            foreach ($chunk as $b) {
                $symbol = $b['symbol'];
                $stock = Stock::firstOrNew(['symbol' => $symbol]);
                $stock->updateListingDetails($b['series'] ?? 'EQ', $stock->company_name);

                OhlcvBar::updateOrCreate(
                    [
                        'stock_id' => $stock->id,
                        'bar_date' => $tradeDate,
                    ],
                    [
                        'open' => $b['open'],
                        'high' => $b['high'],
                        'low' => $b['low'],
                        'close' => $b['close'],
                        'volume' => $b['volume'],
                        'source' => 'NSE',
                    ]
                );

                $count++;
            }
        }

        return $count;
    }

    /**
     * Compute and persist Daily Summary for 52WH or VG.
     */
    public function deriveDailySummary(string $tradeDate, string $category): ?DailySummary
    {
        if ($category === '52WH') {
            $todayStockIds = Daily52wHigh::where('trade_date', $tradeDate)
                ->pluck('stock_id')
                ->toArray();

            $prevDate = Daily52wHigh::where('trade_date', '<', $tradeDate)->max('trade_date');
            $prevStockIds = $prevDate
                ? Daily52wHigh::where('trade_date', $prevDate)->pluck('stock_id')->toArray()
                : [];

            // Top stock by consecutive days
            $topRecord = Daily52wHigh::with('stock')
                ->where('trade_date', $tradeDate)
                ->orderBy('consecutive_days', 'desc')
                ->first();

            $topStock = $topRecord ? "{$topRecord->stock->symbol} ({$topRecord->consecutive_days})" : null;
            $topScore = $topRecord ? (float) $topRecord->consecutive_days : null;
        } else {
            $todayStockIds = DailyVolumeGainer::where('trade_date', $tradeDate)
                ->pluck('stock_id')
                ->toArray();

            $prevDate = DailyVolumeGainer::where('trade_date', '<', $tradeDate)->max('trade_date');
            $prevStockIds = $prevDate
                ? DailyVolumeGainer::where('trade_date', $prevDate)->pluck('stock_id')->toArray()
                : [];

            // Top stock by volume multiplier (week1_change)
            $topRecord = DailyVolumeGainer::with('stock')
                ->where('trade_date', $tradeDate)
                ->orderBy('week1_change', 'desc')
                ->first();

            $topStock = $topRecord ? "{$topRecord->stock->symbol} ({$topRecord->week1_change}x)" : null;
            $topScore = $topRecord ? (float) $topRecord->week1_change : null;
        }

        if (empty($todayStockIds) && empty($prevStockIds)) {
            return null;
        }

        $todaySet = array_flip($todayStockIds);
        $prevSet = array_flip($prevStockIds);

        $newCount = 0;
        $repeatedCount = 0;
        foreach ($todayStockIds as $id) {
            if (isset($prevSet[$id])) {
                $repeatedCount++;
            } else {
                $newCount++;
            }
        }

        $droppedCount = 0;
        foreach ($prevStockIds as $id) {
            if (! isset($todaySet[$id])) {
                $droppedCount++;
            }
        }

        $attributes = [
            'total_count' => count($todayStockIds),
            'new_count' => $newCount,
            'repeated_count' => $repeatedCount,
            'dropped_count' => $droppedCount,
            'top_stock' => $topStock,
            'top_score' => $topScore,
        ];
        $summary = DailySummary::query()
            ->whereDate('trade_date', $tradeDate)
            ->where('category', $category)
            ->first();

        if ($summary) {
            $summary->fill($attributes)->save();

            return $summary;
        }

        return DailySummary::create([
            'trade_date' => $tradeDate,
            'category' => $category,
            ...$attributes,
        ]);
    }
}
