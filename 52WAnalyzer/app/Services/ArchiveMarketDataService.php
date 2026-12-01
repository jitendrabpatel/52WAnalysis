<?php

namespace App\Services;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\OhlcvBar;
use App\Models\Stock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ArchiveMarketDataService
{
    public function latestArchiveDate(): ?string
    {
        $latestDate = collect([
            DB::table('daily_52w_highs')->max('trade_date'),
            DB::table('daily_volume_gainers')->max('trade_date'),
        ])->filter()->max();

        return $latestDate ? substr((string) $latestDate, 0, 10) : null;
    }

    /**
     * @return list<string>
     */
    public function tradingDates(): array
    {
        return collect()
            ->merge(DB::table('daily_52w_highs')->distinct()->pluck('trade_date'))
            ->merge(DB::table('daily_volume_gainers')->distinct()->pluck('trade_date'))
            ->merge(DB::table('ohlcv_bars')->distinct()->pluck('bar_date'))
            ->map(static fn ($date): string => substr((string) $date, 0, 10))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Trading dates whose official closes are known. A trailing session that
     * has archive snapshots but no OHLCV bars at all (today, before the
     * bhavcopy is published) is not settled, so trades exiting on it are
     * still open rather than "missing a price".
     *
     * @return list<string>
     */
    public function settledTradingDates(): array
    {
        $dates = $this->tradingDates();
        $datesWithBars = DB::table('ohlcv_bars')
            ->selectRaw('SUBSTR(bar_date, 1, 10) AS bar_day')
            ->distinct()
            ->pluck('bar_day')
            ->flip();

        if ($datesWithBars->isEmpty()) {
            return $dates;
        }

        while ($dates !== [] && ! $datesWithBars->has(end($dates))) {
            array_pop($dates);
        }

        return $dates;
    }

    /**
     * @return Collection<int, object{
     *     stock: Stock,
     *     source_type: string,
     *     source_label: string,
     *     archive_date: string,
     *     entry_price: float,
     *     stop_loss: float,
     *     target_1r: float,
     *     target_2r: float,
     *     target_3r: float,
     *     rr_ratio: float,
     *     daily_change_pct: float,
     *     consecutive_days: int,
     *     week1_change: float,
     *     confidence: ?string,
     *     priority: float
     * }>
     */
    public function latestCandidates(): Collection
    {
        return $this->candidatesFor($this->latestArchiveDate());
    }

    /**
     * Sessions that have 52-week-high or volume-gainer signals, newest first.
     *
     * @return list<string>
     */
    public function signalDates(int $limit = 20): array
    {
        return collect()
            ->merge(DB::table('daily_52w_highs')->distinct()->orderByDesc('trade_date')->limit($limit)->pluck('trade_date'))
            ->merge(DB::table('daily_volume_gainers')->distinct()->orderByDesc('trade_date')->limit($limit)->pluck('trade_date'))
            ->map(static fn ($date): string => substr((string) $date, 0, 10))
            ->unique()
            ->sortDesc()
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * Signal sessions on or before a date, newest first (used for education examples on older data).
     *
     * @return list<string>
     */
    public function signalDatesOnOrBefore(string $date, int $limit = 20): array
    {
        return collect()
            ->merge(DB::table('daily_52w_highs')->whereDate('trade_date', '<=', $date)->distinct()->orderByDesc('trade_date')->limit($limit)->pluck('trade_date'))
            ->merge(DB::table('daily_volume_gainers')->whereDate('trade_date', '<=', $date)->distinct()->orderByDesc('trade_date')->limit($limit)->pluck('trade_date'))
            ->map(static fn ($day): string => substr((string) $day, 0, 10))
            ->unique()
            ->sortDesc()
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * The same candidates as latestCandidates(), for any signal session.
     *
     * @return Collection<int, object>
     */
    public function candidatesFor(?string $archiveDate): Collection
    {
        if ($archiveDate === null) {
            return collect();
        }

        $highs = Daily52wHigh::query()
            ->with('stock.marketIndices')
            ->whereDate('trade_date', $archiveDate)
            ->orderBy('stock_id')
            ->get()
            ->keyBy('stock_id');
        $volumeGainers = DailyVolumeGainer::query()
            ->with('stock.marketIndices')
            ->whereDate('trade_date', $archiveDate)
            ->orderBy('stock_id')
            ->get()
            ->keyBy('stock_id');

        return $highs->keys()
            ->merge($volumeGainers->keys())
            ->unique()
            ->map(function (int|string $stockId) use ($archiveDate, $highs, $volumeGainers): ?object {
                $high = $highs->get($stockId);
                $volumeGainer = $volumeGainers->get($stockId);
                $stock = $high?->stock ?? $volumeGainer?->stock;

                if (! $stock || $stock->series !== 'EQ' || str_ends_with($stock->symbol, '-SM') || str_ends_with($stock->symbol, '-ST')) {
                    return null;
                }

                $entryPrice = (float) ($high?->ltp ?? $volumeGainer?->ltp ?? 0);
                $dailyChange = (float) ($high?->p_change ?? $volumeGainer?->p_change ?? 0);
                if ($entryPrice <= 0 || $dailyChange >= 19.5) {
                    return null;
                }

                $isConfluence = $high !== null && $volumeGainer !== null;
                $riskPerShare = max(0.01, round($entryPrice * 0.05, 2));
                $sourceType = $isConfluence ? 'BOTH' : ($high !== null ? '52WH' : 'VG');
                $sourceLabel = match ($sourceType) {
                    'BOTH' => '52W high + volume gainer',
                    '52WH' => '52W high',
                    default => 'Volume gainer',
                };

                return (object) [
                    'stock' => $stock,
                    'source_type' => $sourceType,
                    'source_label' => $sourceLabel,
                    'archive_date' => $archiveDate,
                    'entry_price' => $entryPrice,
                    'stop_loss' => round($entryPrice - $riskPerShare, 2),
                    'target_1r' => round($entryPrice + $riskPerShare, 2),
                    'target_2r' => round($entryPrice + 2 * $riskPerShare, 2),
                    'target_3r' => round($entryPrice + 3 * $riskPerShare, 2),
                    'rr_ratio' => 2.0,
                    'daily_change_pct' => $dailyChange,
                    'consecutive_days' => (int) ($high?->consecutive_days ?? 0),
                    'week1_change' => (float) ($volumeGainer?->week1_change ?? 0),
                    'confidence' => $volumeGainer?->confidence,
                    'priority' => ($isConfluence ? 100000 : 0)
                        + (int) ($high?->consecutive_days ?? 0) * 100
                        + min(100, (float) ($volumeGainer?->week1_change ?? 0)),
                ];
            })
            ->filter()
            ->sort(static function (object $left, object $right): int {
                $priorityComparison = $right->priority <=> $left->priority;

                return $priorityComparison !== 0
                    ? $priorityComparison
                    : strcmp($left->stock->symbol, $right->stock->symbol);
            })
            ->values();
    }

    /**
     * @param  list<int>  $stockIds
     * @return array{prices: array<string, float>, highs: array<string, float>, lows: array<string, float>}
     */
    public function priceMapsForStockIds(array $stockIds, string $fromDate): array
    {
        $stockIds = array_values(array_unique(array_map('intval', $stockIds)));
        $priceMaps = ['prices' => [], 'highs' => [], 'lows' => []];
        if ($stockIds === []) {
            return $priceMaps;
        }

        // Chunked, model-free queries: a full-history run touches >100k rows and
        // must fit comfortably inside a default 128 MB PHP request.
        foreach (array_chunk($stockIds, 400) as $chunk) {
            foreach (['daily_52w_highs', 'daily_volume_gainers'] as $table) {
                foreach (DB::table($table)
                    ->whereIn('stock_id', $chunk)
                    ->whereDate('trade_date', '>=', $fromDate)
                    ->select(['stock_id', 'trade_date', 'ltp'])
                    ->cursor() as $snapshot) {
                    $price = (float) $snapshot->ltp;
                    if ($price <= 0) {
                        continue;
                    }

                    $key = $snapshot->stock_id.'_'.substr((string) $snapshot->trade_date, 0, 10);
                    $priceMaps['prices'][$key] = $price;
                    $priceMaps['highs'][$key] = $price;
                    $priceMaps['lows'][$key] = $price;
                }
            }

            foreach (DB::table('ohlcv_bars')
                ->whereIn('stock_id', $chunk)
                ->whereDate('bar_date', '>=', $fromDate)
                ->select(['stock_id', 'bar_date', 'high', 'low', 'close'])
                ->cursor() as $bar) {
                $close = (float) $bar->close;
                if ($close <= 0) {
                    continue;
                }

                $key = $bar->stock_id.'_'.substr((string) $bar->bar_date, 0, 10);
                $priceMaps['prices'][$key] = $close;
                $priceMaps['highs'][$key] = max($close, (float) $bar->high);
                $priceMaps['lows'][$key] = (float) $bar->low > 0 ? (float) $bar->low : $close;
            }
        }

        return $priceMaps;
    }

    /**
     * @param  list<int>  $stockIds
     * @return Collection<int, object{price: float, price_date: string, source: string}>
     */
    public function latestQuotesForStockIds(array $stockIds): Collection
    {
        $stockIds = array_values(array_unique(array_map('intval', $stockIds)));
        if ($stockIds === []) {
            return collect();
        }

        $quotes = [];
        foreach ([
            [Daily52wHigh::query()->whereIn('stock_id', $stockIds)->orderByDesc('trade_date')->get(['stock_id', 'trade_date', 'ltp']), '52W archive'],
            [DailyVolumeGainer::query()->whereIn('stock_id', $stockIds)->orderByDesc('trade_date')->get(['stock_id', 'trade_date', 'ltp']), 'Volume archive'],
        ] as [$snapshots, $source]) {
            foreach ($snapshots as $snapshot) {
                $price = (float) $snapshot->ltp;
                if ($price <= 0) {
                    continue;
                }

                $stockId = (int) $snapshot->stock_id;
                $priceDate = substr((string) $snapshot->trade_date, 0, 10);
                $existing = $quotes[$stockId] ?? null;
                if ($existing === null || $priceDate > $existing['price_date']) {
                    $quotes[$stockId] = ['price' => $price, 'price_date' => $priceDate, 'source' => $source];
                } elseif ($priceDate === $existing['price_date'] && $existing['source'] !== $source) {
                    $quotes[$stockId]['source'] = '52W / volume archive';
                }
            }
        }

        $bars = OhlcvBar::query()
            ->whereIn('stock_id', $stockIds)
            ->orderByDesc('bar_date')
            ->get(['stock_id', 'bar_date', 'close']);

        foreach ($bars as $bar) {
            $price = (float) $bar->close;
            if ($price <= 0) {
                continue;
            }

            $stockId = (int) $bar->stock_id;
            $priceDate = substr((string) $bar->bar_date, 0, 10);
            $existing = $quotes[$stockId] ?? null;
            if ($existing === null || $priceDate >= $existing['price_date']) {
                $quotes[$stockId] = ['price' => $price, 'price_date' => $priceDate, 'source' => 'OHLCV close'];
            }
        }

        return collect($quotes)->map(static fn (array $quote): object => (object) $quote);
    }
}
