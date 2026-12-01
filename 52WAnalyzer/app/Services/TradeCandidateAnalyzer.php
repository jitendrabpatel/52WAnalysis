<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns raw 52-week-high / volume-gainer signals into trade plans using the stored daily bars:
 * a technical stop (recent swing low or two ATRs, whichever is closer, never inside normal noise),
 * targets in multiples of that risk, the room left to the last high, trend and liquidity checks, and
 * a 0-100 setup score whose every point is explained. For past sessions it also follows what the
 * price did afterwards (stopped, target hit or still open), so the method can be judged on results.
 */
class TradeCandidateAnalyzer
{
    /** Calendar days of bars to load: enough for a 50-day average and the three-month high. */
    private const HISTORY_DAYS = 120;

    private const SWING_LOW_SESSIONS = 10;

    private const FLAT_STOP_PCT = 5.0;

    /**
     * @param  Collection<int, object>  $candidates  from ArchiveMarketDataService::candidatesFor()
     * @return Collection<int, object>
     */
    public function analyse(Collection $candidates, string $signalDate): Collection
    {
        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $bars = DB::table('ohlcv_bars')
            ->whereIn('stock_id', $candidates->map(fn (object $candidate): int => (int) $candidate->stock->id)->all())
            ->whereDate('bar_date', '>=', Carbon::parse($signalDate)->subDays(self::HISTORY_DAYS)->toDateString())
            ->orderBy('bar_date')
            ->get(['stock_id', 'bar_date', 'high', 'low', 'close', 'volume'])
            ->groupBy('stock_id');

        return $candidates->map(function (object $candidate) use ($bars, $signalDate): object {
            $stockBars = ($bars->get($candidate->stock->id) ?? collect())
                ->map(fn (object $bar): array => [
                    'date' => substr((string) $bar->bar_date, 0, 10),
                    'high' => (float) $bar->high,
                    'low' => (float) $bar->low,
                    'close' => (float) $bar->close,
                    'volume' => (float) $bar->volume,
                ])
                ->filter(fn (array $bar): bool => $bar['close'] > 0)
                ->values();

            return $this->plan($candidate, $stockBars->where('date', '<=', $signalDate)->values(), $stockBars->where('date', '>', $signalDate)->values());
        });
    }

    /**
     * @param  Collection<int, array{date: string, high: float, low: float, close: float, volume: float}>  $history  up to and including the signal day
     * @param  Collection<int, array{date: string, high: float, low: float, close: float, volume: float}>  $after
     */
    private function plan(object $candidate, Collection $history, Collection $after): object
    {
        $signalBar = $history->last();
        $onSignalDay = $signalBar !== null && $signalBar['date'] === substr((string) $candidate->archive_date, 0, 10);
        $prior = $onSignalDay ? $history->slice(0, -1)->values() : $history;
        $entry = $onSignalDay ? $signalBar['close'] : (float) $candidate->entry_price;

        $atr = $this->atr($history);
        $sma20 = $this->average($history->pluck('close')->take(-20), 20);
        $sma50 = $this->average($history->pluck('close')->take(-50), 50);
        $swingLow = $prior->count() >= 5 ? (float) $prior->take(-self::SWING_LOW_SESSIONS)->min('low') : null;
        $priorHigh = $prior->isEmpty() ? null : (float) $prior->max('high');
        $averageVolume = $this->average($prior->pluck('volume')->take(-20), 10);
        $volumeRatio = $onSignalDay && $averageVolume ? $signalBar['volume'] / $averageVolume : null;
        $turnoverCr = $prior->count() >= 10
            ? $prior->take(-20)->avg(fn (array $bar): float => $bar['close'] * $bar['volume']) / 1e7
            : null;
        $closeInRange = $onSignalDay && $signalBar['high'] > $signalBar['low']
            ? ($signalBar['close'] - $signalBar['low']) / ($signalBar['high'] - $signalBar['low'])
            : null;
        $extension = $sma20 ? ($entry / $sma20 - 1) * 100 : null;

        [$stop, $stopMethod] = $this->stop($entry, $atr, $swingLow);
        $risk = max(0.01, $entry - $stop);
        $riskPct = $risk / $entry * 100;
        $roomToHighR = $priorHigh !== null && $priorHigh > $entry * 1.005 ? ($priorHigh - $entry) / $risk : null;

        $candidate->entry_price = round($entry, 2);
        $candidate->stop_loss = round($stop, 2);
        $candidate->stop_method = $stopMethod;
        $candidate->risk_pct = round($riskPct, 2);
        $candidate->target_1r = round($entry + $risk, 2);
        $candidate->target_2r = round($entry + 2 * $risk, 2);
        $candidate->target_3r = round($entry + 3 * $risk, 2);
        $candidate->rr_ratio = $roomToHighR === null ? null : round($roomToHighR, 1);
        $candidate->prior_high = $priorHigh === null ? null : round($priorHigh, 2);
        $candidate->atr = $atr === null ? null : round($atr, 2);
        $candidate->sma20 = $sma20 === null ? null : round($sma20, 2);
        $candidate->sma50 = $sma50 === null ? null : round($sma50, 2);
        $candidate->extension_pct = $extension === null ? null : round($extension, 1);
        $candidate->volume_ratio = $volumeRatio === null ? null : round($volumeRatio, 1);
        $candidate->turnover_cr = $turnoverCr === null ? null : round($turnoverCr, 2);
        $candidate->close_in_range = $closeInRange === null ? null : round($closeInRange * 100);
        $candidate->has_history = $atr !== null;

        [$score, $reasons, $flags] = $this->score($candidate, $entry, $sma20, $sma50);
        $candidate->score = $score;
        $candidate->grade = $score >= 75 ? 'A' : ($score >= 60 ? 'B' : 'C');
        $candidate->reasons = $reasons;
        $candidate->flags = $flags;
        $candidate->outcome = $this->outcome($candidate, $after);

        return $candidate;
    }

    /**
     * @return array{0: float, 1: string}
     */
    private function stop(float $entry, ?float $atr, ?float $swingLow): array
    {
        if ($atr === null || $atr <= 0) {
            return [$entry * (1 - self::FLAT_STOP_PCT / 100), 'Flat 5% (too little price history)'];
        }

        $atrStop = $entry - 2 * $atr;
        $swingStop = $swingLow !== null && $swingLow < $entry ? $swingLow * 0.995 : null;
        [$stop, $method] = $swingStop !== null && $swingStop > $atrStop
            ? [$swingStop, 'Below the 10-day swing low']
            : [$atrStop, '2 × ATR below entry'];

        // A stop inside one day's normal range gets hit by noise.
        if ($entry - $stop < $atr) {
            return [$entry - $atr, '1 × ATR (swing low too close)'];
        }

        return [$stop, $method];
    }

    /**
     * @return array{0: int, 1: array<int, array{points: int, text: string}>, 2: array<int, string>}
     */
    private function score(object $candidate, float $entry, ?float $sma20, ?float $sma50): array
    {
        $reasons = [];
        $flags = [];
        $add = function (int $points, string $text) use (&$reasons): void {
            $reasons[] = ['points' => $points, 'text' => $text];
        };

        if ($candidate->source_type === 'BOTH') {
            $add(15, 'New 52-week high on heavy volume');
        }
        $streak = (int) $candidate->consecutive_days;
        if ($streak >= 2 && $streak <= 5) {
            $add(5, "Fresh streak ({$streak} days at highs)");
        } elseif ($streak > 10) {
            $add(-5, "Long streak ({$streak} days): late in the move");
        }

        if ($sma20 !== null && $sma50 !== null) {
            if ($entry > $sma20 && $sma20 > $sma50) {
                $add(15, 'Uptrend: price above a rising 20-day over 50-day average');
            } elseif ($entry > $sma50) {
                $add(5, 'Above the 50-day average');
            } else {
                $add(-10, 'Below the 50-day average');
            }
        } elseif ($sma20 !== null && $entry > $sma20) {
            $add(5, 'Above the 20-day average (under 50 days of history)');
        }

        if ($candidate->extension_pct !== null) {
            if ($candidate->extension_pct > 20) {
                $add(-15, sprintf('Extended %.0f%% above the 20-day average: chase risk', $candidate->extension_pct));
                $flags[] = 'Extended';
            } elseif ($candidate->extension_pct <= 8) {
                $add(10, sprintf('Close to its base (%.0f%% above the 20-day average)', $candidate->extension_pct));
            }
        }

        if ($candidate->volume_ratio !== null) {
            if ($candidate->volume_ratio >= 3) {
                $add(15, sprintf('Volume %.1f× the 20-day average', $candidate->volume_ratio));
            } elseif ($candidate->volume_ratio >= 1.5) {
                $add(10, sprintf('Volume %.1f× the 20-day average', $candidate->volume_ratio));
            } elseif ($candidate->volume_ratio < 0.8) {
                $add(-5, 'Volume below average on the signal day');
            }
        }

        if ($candidate->close_in_range !== null) {
            if ($candidate->close_in_range >= 75) {
                $add(10, 'Closed near the day’s high');
            } elseif ($candidate->close_in_range < 50) {
                $add(-10, 'Closed in the lower half of the day’s range: selling into strength');
                $flags[] = 'Weak close';
            }
        }

        if ($candidate->risk_pct <= 6) {
            $add(10, sprintf('Tight risk (%.1f%% to the stop)', $candidate->risk_pct));
        } elseif ($candidate->risk_pct > 10) {
            $add(-10, sprintf('Wide stop (%.1f%% risk)', $candidate->risk_pct));
            $flags[] = 'Wide stop';
        }

        if ($candidate->turnover_cr !== null) {
            if ($candidate->turnover_cr >= 5) {
                $add(5, sprintf('Liquid (₹%.1f cr traded a day)', $candidate->turnover_cr));
            } elseif ($candidate->turnover_cr < 1) {
                $add(-15, sprintf('Thinly traded (₹%.2f cr a day)', $candidate->turnover_cr));
                $flags[] = 'Thin';
            }
        }

        if ($candidate->daily_change_pct > 10) {
            $add(-5, sprintf('Up %.1f%% on the day: wait for a calmer entry', $candidate->daily_change_pct));
        }
        if ($candidate->rr_ratio !== null && $candidate->rr_ratio < 1.5) {
            $add(-10, sprintf('Prior high only %.1fR away', $candidate->rr_ratio));
            $flags[] = 'Near resistance';
        }
        if (! $candidate->has_history) {
            $flags[] = 'Little history';
        }

        $score = 40 + array_sum(array_column($reasons, 'points'));

        return [max(0, min(100, $score)), $reasons, $flags];
    }

    /**
     * What the price did after the signal, checking each later session in order. A session that
     * touches both the stop and a target is counted as stopped (the cautious reading).
     *
     * @param  Collection<int, array{date: string, high: float, low: float, close: float, volume: float}>  $after
     * @return array{status: string, label: string, return_pct: float, sessions: int}|null
     */
    private function outcome(object $candidate, Collection $after): ?array
    {
        if ($after->isEmpty()) {
            return null;
        }

        $reachedT1 = false;
        foreach ($after->values() as $index => $bar) {
            if ($bar['low'] <= $candidate->stop_loss) {
                return ['status' => 'stopped', 'label' => 'Stopped out', 'return_pct' => round(($candidate->stop_loss / $candidate->entry_price - 1) * 100, 1), 'sessions' => $index + 1];
            }
            if ($bar['high'] >= $candidate->target_2r) {
                return ['status' => 'target', 'label' => '2R target hit', 'return_pct' => round(($candidate->target_2r / $candidate->entry_price - 1) * 100, 1), 'sessions' => $index + 1];
            }
            $reachedT1 = $reachedT1 || $bar['high'] >= $candidate->target_1r;
        }

        return [
            'status' => $reachedT1 ? 'partial' : 'open',
            'label' => $reachedT1 ? 'Reached 1R, still open' : 'Still open',
            'return_pct' => round(($after->last()['close'] / $candidate->entry_price - 1) * 100, 1),
            'sessions' => $after->count(),
        ];
    }

    /**
     * Fourteen-session average true range.
     *
     * @param  Collection<int, array{date: string, high: float, low: float, close: float, volume: float}>  $bars
     */
    private function atr(Collection $bars): ?float
    {
        if ($bars->count() < 15) {
            return null;
        }
        $ranges = [];
        $recent = $bars->take(-15)->values();
        for ($index = 1; $index < $recent->count(); $index++) {
            $previousClose = $recent[$index - 1]['close'];
            $ranges[] = max($recent[$index]['high'] - $recent[$index]['low'], abs($recent[$index]['high'] - $previousClose), abs($recent[$index]['low'] - $previousClose));
        }

        return array_sum($ranges) / count($ranges);
    }

    /**
     * @param  Collection<int, float>  $values
     */
    private function average(Collection $values, int $needed): ?float
    {
        return $values->count() >= $needed ? (float) $values->avg() : null;
    }
}
