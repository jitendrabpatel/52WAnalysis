<?php

namespace App\Services;

use Carbon\CarbonImmutable;

/**
 * Resolves a single simulated trade against a trading-session calendar and a
 * sparse price history. Shared by the strategy simulator and the journal
 * forward-test so both always produce identical results.
 *
 * Outcomes:
 *  - CLOSED:  an exit price was determined.
 *  - OPEN:    the holding period has not yet elapsed in the available data.
 *  - NO_DATA: the holding period elapsed but the stock has no price after entry.
 */
class StrategyTradeSimulator
{
    public const TRAILING_STOP_PCT = 0.05;

    public const TARGET_PCT = 0.15;

    public const TRAILING_MAX_HOLD = 20;

    /** @var array<string, int> */
    private array $sessionIndex;

    private int $sessionCount;

    /**
     * @param  list<string>  $sessions  Ordered trading sessions (Y-m-d).
     * @param  array<string, float>  $prices  "{stockId}_{date}" => close
     * @param  array<string, float>  $highs  "{stockId}_{date}" => high
     * @param  array<string, float>  $lows  "{stockId}_{date}" => low
     */
    public function __construct(
        private array $sessions,
        private array $prices,
        private array $highs,
        private array $lows,
    ) {
        $this->sessionIndex = array_flip($sessions);
        $this->sessionCount = count($sessions);
    }

    /**
     * Real trading sessions between the first and last data date: every
     * weekday that is not an NSE holiday, plus every date that has data.
     * Days missing from the archive therefore still count as sessions, so
     * "5 sessions" never silently stretches over a data gap.
     *
     * @param  list<string>  $dataDates
     * @return list<string>
     */
    public static function buildSessions(array $dataDates, TradingCalendarService $calendar): array
    {
        if ($dataDates === []) {
            return [];
        }

        sort($dataDates);
        $known = array_flip($dataDates);
        $last = CarbonImmutable::parse(end($dataDates));
        $sessions = [];

        for ($day = CarbonImmutable::parse($dataDates[0]); $day <= $last; $day = $day->addDay()) {
            $date = $day->toDateString();
            if (isset($known[$date]) || $calendar->isTradingDay($date)) {
                $sessions[] = $date;
            }
        }

        return $sessions;
    }

    public function hasSession(string $date): bool
    {
        return isset($this->sessionIndex[$date]);
    }

    /**
     * @return array{status: string, exit_date: ?string, exit_price: ?float, exit_reason: string, price_date: ?string, price_basis: ?string}
     */
    public function simulate(int $stockId, string $entryDate, float $entryPrice, string $type, int $holdDays): array
    {
        $entryIdx = $this->sessionIndex[$entryDate];

        return $type === 'smart'
            ? $this->trailingStop($stockId, $entryIdx, $entryPrice)
            : $this->fixedHold($stockId, $entryIdx, $holdDays);
    }

    /**
     * @return array{status: string, exit_date: ?string, exit_price: ?float, exit_reason: string, price_date: ?string, price_basis: ?string}
     */
    private function fixedHold(int $stockId, int $entryIdx, int $holdDays): array
    {
        $exitIdx = $entryIdx + $holdDays;
        if ($exitIdx >= $this->sessionCount) {
            return $this->open('Time Horizon');
        }

        return $this->closeAtOrBefore($stockId, $entryIdx, $exitIdx, 'Time Horizon');
    }

    /**
     * @return array{status: string, exit_date: ?string, exit_price: ?float, exit_reason: string, price_date: ?string, price_basis: ?string}
     */
    private function trailingStop(int $stockId, int $entryIdx, float $entryPrice): array
    {
        return $this->applyExitRules(
            $stockId,
            $entryIdx,
            $entryPrice,
            self::TRAILING_MAX_HOLD,
            null,
            self::TARGET_PCT,
            self::TRAILING_STOP_PCT,
            'Max Hold ('.self::TRAILING_MAX_HOLD.'D)',
        );
    }

    /**
     * Fully configurable exit: any mix of a fixed stop-loss, a profit target and
     * a trailing stop, with a time-based exit as the fallback. Percentages are
     * fractions (0.05 = 5%); null disables a rule.
     *
     * @return array{status: string, exit_date: ?string, exit_price: ?float, exit_reason: string, price_date: ?string, price_basis: ?string}
     */
    public function simulateWithRules(
        int $stockId,
        string $entryDate,
        float $entryPrice,
        int $holdDays,
        ?float $stopLossPct,
        ?float $targetPct,
        ?float $trailingStopPct,
    ): array {
        return $this->applyExitRules(
            $stockId,
            $this->sessionIndex[$entryDate],
            $entryPrice,
            $holdDays,
            $stopLossPct,
            $targetPct,
            $trailingStopPct,
            'Time Horizon',
        );
    }

    /**
     * Walks the sessions after entry. Within a bar the worse outcome is assumed:
     * stops are tested before the target, a stop is set from the peak of
     * *previous* sessions, and a gap through the stop fills at the bar's best
     * price instead of the (unreachable) stop level.
     *
     * @return array{status: string, exit_date: ?string, exit_price: ?float, exit_reason: string, price_date: ?string, price_basis: ?string}
     */
    private function applyExitRules(
        int $stockId,
        int $entryIdx,
        float $entryPrice,
        int $holdDays,
        ?float $stopLossPct,
        ?float $targetPct,
        ?float $trailingStopPct,
        string $horizonReason,
    ): array {
        $peak = $entryPrice;
        $target = $targetPct !== null ? $entryPrice * (1 + $targetPct) : null;
        $fixedStop = $stopLossPct !== null ? $entryPrice * (1 - $stopLossPct) : null;
        $lastIdx = min($entryIdx + $holdDays, $this->sessionCount - 1);

        for ($idx = $entryIdx + 1; $idx <= $lastIdx; $idx++) {
            $date = $this->sessions[$idx];
            $key = "{$stockId}_{$date}";
            if (! isset($this->prices[$key])) {
                continue;
            }

            $close = $this->prices[$key];
            $high = max($this->highs[$key] ?? $close, $close);
            $low = $this->lows[$key] ?? $close;

            $trailingStop = $trailingStopPct !== null ? $peak * (1 - $trailingStopPct) : null;
            $stop = max($fixedStop ?? 0.0, $trailingStop ?? 0.0);
            if ($stop > 0 && $low <= $stop) {
                $reason = ($trailingStop !== null && $trailingStop >= ($fixedStop ?? 0.0))
                    ? 'Trailing SL (-'.$this->percentLabel($trailingStopPct).'%)'
                    : 'Stop Loss (-'.$this->percentLabel($stopLossPct).'%)';

                return $this->closed($date, min($stop, $high), $reason, $date);
            }
            if ($target !== null && $high >= $target) {
                return $this->closed($date, $target, 'Target (+'.$this->percentLabel($targetPct).'%)', $date);
            }

            $peak = max($peak, $high);
        }

        $horizonIdx = $entryIdx + $holdDays;
        if ($horizonIdx >= $this->sessionCount) {
            return $this->open($horizonReason);
        }

        return $this->closeAtOrBefore($stockId, $entryIdx, $horizonIdx, $horizonReason);
    }

    private function percentLabel(?float $fraction): string
    {
        return rtrim(rtrim(number_format(($fraction ?? 0) * 100, 2, '.', ''), '0'), '.');
    }

    /**
     * Close on the scheduled session using its price, or the stock's last
     * known price after entry when that session has no quote.
     *
     * @return array{status: string, exit_date: ?string, exit_price: ?float, exit_reason: string, price_date: ?string, price_basis: ?string}
     */
    private function closeAtOrBefore(int $stockId, int $entryIdx, int $exitIdx, string $reason): array
    {
        for ($idx = $exitIdx; $idx > $entryIdx; $idx--) {
            $price = $this->prices["{$stockId}_{$this->sessions[$idx]}"] ?? null;
            if ($price !== null && $price > 0) {
                return $this->closed($this->sessions[$exitIdx], $price, $reason, $this->sessions[$idx]);
            }
        }

        return [
            'status' => 'NO_DATA',
            'exit_date' => $this->sessions[$exitIdx],
            'exit_price' => null,
            'exit_reason' => $reason,
            'price_date' => null,
            'price_basis' => null,
        ];
    }

    /**
     * @return array{status: string, exit_date: ?string, exit_price: ?float, exit_reason: string, price_date: ?string, price_basis: ?string}
     */
    private function closed(string $exitDate, float $price, string $reason, string $priceDate): array
    {
        return [
            'status' => 'CLOSED',
            'exit_date' => $exitDate,
            'exit_price' => $price,
            'exit_reason' => $reason,
            'price_date' => $priceDate,
            'price_basis' => $priceDate === $exitDate ? 'exact' : 'last_known',
        ];
    }

    /**
     * @return array{status: string, exit_date: ?string, exit_price: ?float, exit_reason: string, price_date: ?string, price_basis: ?string}
     */
    private function open(string $reason): array
    {
        return [
            'status' => 'OPEN',
            'exit_date' => null,
            'exit_price' => null,
            'exit_reason' => $reason,
            'price_date' => null,
            'price_basis' => null,
        ];
    }
}
