<?php

namespace App\Services;

use App\Models\Stock;
use Illuminate\Support\Facades\DB;

/**
 * Runs a parameterised simulation: filters entry signals, resolves each trade
 * through the shared exit simulator, and returns everything the Lab displays.
 */
class SimulationEngine
{
    public function __construct(
        private readonly ArchiveMarketDataService $marketData,
        private readonly TradingCalendarService $calendar,
        private readonly SimulationSignalService $signals,
        private readonly SimulationStatistics $statistics,
    ) {}

    /**
     * Free preview: how many signals pass the entry filters and why others
     * were dropped, without simulating a single outcome.
     *
     * @return array{signal_count: int, filtered: array<string, int>, sessions_in_range: int, data_through: ?string, min_date: ?string, max_date: ?string}
     */
    public function preview(SimulationParameters $parameters): array
    {
        $context = $this->prepare($parameters);

        return [
            'signal_count' => count($context['entries']),
            'filtered' => $context['filtered'],
            'sessions_in_range' => $context['sessions_in_range'],
            'data_through' => $context['data_through'],
            'min_date' => $context['sessions'][0] ?? null,
            'max_date' => $context['data_through'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function run(SimulationParameters $parameters): array
    {
        $context = $this->prepare($parameters);
        $combinations = $parameters->combinations();
        $simulator = $context['simulator'];
        $isSweep = count($combinations) > 1;
        $maxStoredTrades = (int) config('credits.limits.max_stored_trades');

        $sweep = [];
        $primary = null;

        foreach ($combinations as $index => $combination) {
            $trades = [];
            $closedOutcomes = [];

            foreach ($context['entries'] as $entry) {
                $outcome = $simulator->simulateWithRules(
                    $entry['stock_id'],
                    $entry['entry_date'],
                    $entry['entry_price'],
                    $combination['hold'],
                    $this->fraction($combination['stop_loss']),
                    $this->fraction($combination['target']),
                    $this->fraction($parameters->trailingStopPct),
                );

                $pnl = $pnlPct = null;
                $status = $outcome['status'];
                if ($status === 'CLOSED' && $outcome['exit_price'] !== null) {
                    $pnl = ($outcome['exit_price'] - $entry['entry_price']) * $entry['quantity'];
                    $pnlPct = (($outcome['exit_price'] - $entry['entry_price']) / $entry['entry_price']) * 100;
                    $status = $pnl > 0 ? 'WON' : ($pnl < 0 ? 'LOST' : 'FLAT');
                    $closedOutcomes[] = [
                        'exit_date' => $outcome['exit_date'],
                        'pnl' => $pnl,
                        'pnl_pct' => $pnlPct,
                        'invested' => $entry['invested'],
                        'estimated' => $outcome['price_basis'] !== 'exact',
                    ];
                }

                $trades[] = [
                    'symbol' => $entry['symbol'],
                    'entry_date' => $entry['entry_date'],
                    'entry_price' => round($entry['entry_price'], 2),
                    'exit_date' => $outcome['exit_date'],
                    'exit_price' => $outcome['exit_price'] !== null ? round($outcome['exit_price'], 2) : null,
                    'exit_reason' => $outcome['exit_reason'],
                    'price_basis' => $outcome['price_basis'],
                    'quantity' => $entry['quantity'],
                    'pnl' => $pnl !== null ? round($pnl, 2) : null,
                    'pnl_pct' => $pnlPct !== null ? round($pnlPct, 2) : null,
                    'status' => $status,
                ];
            }

            $summary = $this->statistics->summarize($closedOutcomes, $trades);

            if ($isSweep) {
                $sweep[] = [
                    'hold' => $combination['hold'],
                    'stop_loss' => $combination['stop_loss'],
                    'target' => $combination['target'],
                    'summary' => $summary,
                ];
            }

            if ($primary === null || ($isSweep && $summary['reward_score'] > $primary['summary']['reward_score'])) {
                $primary = [
                    'index' => $index,
                    'combination' => $combination,
                    'summary' => $summary,
                    'trades' => $trades,
                    'closed' => $closedOutcomes,
                ];
            }
        }

        $sweep = collect($sweep)->sortByDesc(fn (array $row): float => (float) $row['summary']['reward_score'])->values()->all();
        $storedTrades = array_slice($primary['trades'], 0, $maxStoredTrades);

        return [
            'summary' => $primary['summary'],
            'best_combination' => $isSweep ? $primary['combination'] : null,
            'sweep' => $isSweep ? $sweep : null,
            'equity_curve' => $this->statistics->equityCurve($primary['closed']),
            'exit_reasons' => $this->exitReasons($primary['trades']),
            'monthly' => $this->monthly($primary['trades']),
            'trades' => $storedTrades,
            'trades_truncated' => count($primary['trades']) > count($storedTrades),
            'signal_count' => count($context['entries']),
            'filtered' => $context['filtered'],
            'data_through' => $context['data_through'],
        ];
    }

    /**
     * Number of sessions between two dates, for pricing a run before executing it.
     */
    public function sessionsInRange(string $fromDate, string $toDate): int
    {
        $sessions = StrategyTradeSimulator::buildSessions($this->marketData->settledTradingDates(), $this->calendar);

        return count(array_filter($sessions, static fn (string $date): bool => $date >= $fromDate && $date <= $toDate));
    }

    public function dataThrough(): ?string
    {
        $dates = $this->marketData->settledTradingDates();

        return $dates === [] ? null : end($dates);
    }

    /**
     * Applies every entry filter and resolves entry prices.
     *
     * @return array{
     *     entries: list<array{stock_id: int, symbol: string, entry_date: string, entry_price: float, quantity: int, invested: float}>,
     *     filtered: array<string, int>,
     *     simulator: StrategyTradeSimulator,
     *     sessions: list<string>,
     *     sessions_in_range: int,
     *     data_through: ?string
     * }
     */
    private function prepare(SimulationParameters $parameters): array
    {
        $dataDates = $this->marketData->settledTradingDates();
        $sessions = StrategyTradeSimulator::buildSessions($dataDates, $this->calendar);
        $sessionIndex = array_flip($sessions);
        $dataThrough = $dataDates === [] ? null : end($dataDates);

        $filtered = ['sme_or_circuit' => 0, 'consecutive_days' => 0, 'price_change' => 0, 'reemergence' => 0, 'volume' => 0, 'no_entry_price' => 0];

        // Full history is loaded so re-emergence can look back before the test window.
        $history = $this->signals->fetch($parameters->universe, '1900-01-01', $parameters->toDate, $parameters->marketCategory);

        $appearances = [];
        $candidates = [];
        foreach ($history as $signal) {
            $date = substr((string) $signal->trade_date, 0, 10);
            $signalIdx = $sessionIndex[$date] ?? null;
            if ($signalIdx === null) {
                continue;
            }
            $appearances[$signal->stock_id][] = $signalIdx;

            if ($date < $parameters->fromDate || $date > $parameters->toDate) {
                continue;
            }
            $signal->trade_date_str = $date;
            $signal->session_idx = $signalIdx;
            $candidates[] = $signal;
        }

        $stockIds = array_values(array_unique(array_map(static fn (object $signal): int => (int) $signal->stock_id, $candidates)));
        $priceMaps = $this->marketData->priceMapsForStockIds($stockIds, $parameters->fromDate);
        $volumes = $parameters->usesVolumeFilter() ? $this->volumeHistory($stockIds, $parameters) : [];

        $entries = [];
        foreach ($candidates as $signal) {
            if ($this->isExcluded($signal, $parameters)) {
                $filtered['sme_or_circuit']++;

                continue;
            }
            if ($parameters->minConsecutiveDays > 0 && $signal->consecutive_days !== null && (int) $signal->consecutive_days < $parameters->minConsecutiveDays) {
                $filtered['consecutive_days']++;

                continue;
            }
            $change = (float) $signal->p_change;
            if (($parameters->minPChange !== null && $change < $parameters->minPChange)
                || ($parameters->maxPChange !== null && $change > $parameters->maxPChange)) {
                $filtered['price_change']++;

                continue;
            }
            if ($parameters->usesReemergenceFilter() && ! $this->hasReemerged($appearances[$signal->stock_id] ?? [], $signal->session_idx, $parameters->reemergenceMinGap)) {
                $filtered['reemergence']++;

                continue;
            }
            if ($parameters->usesVolumeFilter() && ! $this->passesVolumeFilter($volumes[$signal->stock_id] ?? [], $signal->trade_date_str, $sessions, $signal->session_idx, $parameters)) {
                $filtered['volume']++;

                continue;
            }

            $entryDate = $signal->trade_date_str;
            $entryPrice = (float) ($priceMaps['prices']["{$signal->stock_id}_{$entryDate}"] ?? $signal->ltp);
            if ($parameters->entryMode === 'next_close') {
                $entryDate = $sessions[$signal->session_idx + 1] ?? null;
                $entryPrice = $entryDate !== null ? (float) ($priceMaps['prices']["{$signal->stock_id}_{$entryDate}"] ?? 0) : 0.0;
            }

            $quantity = $entryPrice > 0 ? (int) floor($parameters->capital / $entryPrice) : 0;
            if ($entryDate === null || $quantity < 1) {
                $filtered['no_entry_price']++;

                continue;
            }

            $entries[] = [
                'stock_id' => (int) $signal->stock_id,
                'symbol' => $signal->symbol,
                'entry_date' => $entryDate,
                'entry_price' => $entryPrice,
                'quantity' => $quantity,
                'invested' => $quantity * $entryPrice,
            ];
        }

        $inRange = count(array_filter($sessions, static fn (string $date): bool => $date >= $parameters->fromDate && $date <= $parameters->toDate));

        return [
            'entries' => $entries,
            'filtered' => $filtered,
            'simulator' => new StrategyTradeSimulator($sessions, $priceMaps['prices'], $priceMaps['highs'], $priceMaps['lows']),
            'sessions' => $sessions,
            'sessions_in_range' => $inRange,
            'data_through' => $dataThrough,
        ];
    }

    private function isExcluded(object $signal, SimulationParameters $parameters): bool
    {
        if ($parameters->excludeSme && (in_array($signal->series, ['SM', 'ST'], true)
            || str_ends_with($signal->symbol, '-SM')
            || str_ends_with($signal->symbol, '-ST'))) {
            return true;
        }

        return $parameters->excludeUc && ((float) $signal->p_change >= 19.5 || (float) $signal->ltp <= 0);
    }

    /**
     * A stock "re-emerges" when it shows up again after being absent from the
     * universe for at least $minGap sessions (and has appeared before).
     *
     * @param  list<int>  $appearanceIdx
     */
    private function hasReemerged(array $appearanceIdx, int $signalIdx, int $minGap): bool
    {
        $previous = null;
        foreach ($appearanceIdx as $idx) {
            if ($idx < $signalIdx && ($previous === null || $idx > $previous)) {
                $previous = $idx;
            }
        }

        return $previous !== null && ($signalIdx - $previous) >= $minGap;
    }

    /**
     * Signal-day volume must be at least N x the average of the previous
     * $volumeAvgSessions sessions that have volume data.
     *
     * @param  array<string, int>  $stockVolumes  date => volume
     * @param  list<string>  $sessions
     */
    private function passesVolumeFilter(array $stockVolumes, string $signalDate, array $sessions, int $signalIdx, SimulationParameters $parameters): bool
    {
        $signalVolume = $stockVolumes[$signalDate] ?? null;
        if ($signalVolume === null || $signalVolume <= 0) {
            return false;
        }

        $previous = [];
        for ($idx = $signalIdx - 1; $idx >= max(0, $signalIdx - $parameters->volumeAvgSessions); $idx--) {
            $volume = $stockVolumes[$sessions[$idx]] ?? null;
            if ($volume !== null && $volume > 0) {
                $previous[] = $volume;
            }
        }

        if (count($previous) < (int) ceil($parameters->volumeAvgSessions / 2)) {
            return false;
        }

        return $signalVolume >= (array_sum($previous) / count($previous)) * (float) $parameters->minVolumeRatio;
    }

    /**
     * @param  list<int>  $stockIds
     * @return array<int, array<string, int>>
     */
    private function volumeHistory(array $stockIds, SimulationParameters $parameters): array
    {
        if ($stockIds === []) {
            return [];
        }

        $volumes = [];
        $lookbackFrom = date('Y-m-d', strtotime($parameters->fromDate.' -'.($parameters->volumeAvgSessions * 2 + 10).' days'));

        foreach (array_chunk($stockIds, 500) as $chunk) {
            DB::table('ohlcv_bars')
                ->whereIn('stock_id', $chunk)
                ->whereDate('bar_date', '>=', $lookbackFrom)
                ->whereDate('bar_date', '<=', $parameters->toDate)
                ->orderBy('bar_date')
                ->get(['stock_id', 'bar_date', 'volume'])
                ->each(function (object $bar) use (&$volumes): void {
                    $volumes[(int) $bar->stock_id][substr((string) $bar->bar_date, 0, 10)] = (int) $bar->volume;
                });
        }

        return $volumes;
    }

    private function fraction(?float $percent): ?float
    {
        return $percent === null ? null : $percent / 100;
    }

    /**
     * @param  list<array<string, mixed>>  $trades
     * @return array<string, int>
     */
    private function exitReasons(array $trades): array
    {
        $reasons = [];
        foreach ($trades as $trade) {
            if (! in_array($trade['status'], ['WON', 'LOST', 'FLAT'], true)) {
                continue;
            }
            $label = preg_replace('/\s*\(.*\)$/', '', (string) $trade['exit_reason']) ?: 'Time Horizon';
            $reasons[$label] = ($reasons[$label] ?? 0) + 1;
        }
        arsort($reasons);

        return $reasons;
    }

    /**
     * @param  list<array<string, mixed>>  $trades
     * @return array<string, array{trades: int, pnl: float}>
     */
    private function monthly(array $trades): array
    {
        $months = [];
        foreach ($trades as $trade) {
            if ($trade['pnl'] === null) {
                continue;
            }
            $month = substr((string) $trade['exit_date'], 0, 7);
            $months[$month] ??= ['trades' => 0, 'pnl' => 0.0];
            $months[$month]['trades']++;
            $months[$month]['pnl'] = round($months[$month]['pnl'] + $trade['pnl'], 2);
        }
        ksort($months);

        return $months;
    }
}
