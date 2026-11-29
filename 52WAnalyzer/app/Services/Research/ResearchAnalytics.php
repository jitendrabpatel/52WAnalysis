<?php

namespace App\Services\Research;

/**
 * Pure calculations used by research reports: growth rates, trend direction, technical indicators,
 * beta and market-implied growth. No database or network access, so every number is reproducible.
 */
class ResearchAnalytics
{
    /**
     * Compound annual growth between the first and last positive values.
     *
     * @param  array<int, float|null>  $values  oldest first
     */
    public static function cagr(array $values, ?int $years = null): ?float
    {
        $values = array_values(array_filter($values, fn ($value): bool => $value !== null));
        if (count($values) < 2) {
            return null;
        }
        $years ??= count($values) - 1;
        $start = $values[count($values) - 1 - $years] ?? null;
        $end = $values[count($values) - 1];
        if ($start === null || $start <= 0 || $end <= 0 || $years <= 0) {
            return null;
        }

        return round((($end / $start) ** (1 / $years) - 1) * 100, 1);
    }

    /**
     * Whether a metric is improving, stable or deteriorating over its recent values (least-squares
     * slope relative to the average level). For costs or risks pass $higherIsBetter = false.
     *
     * @param  array<int, float|null>  $values  oldest first
     */
    public static function trend(array $values, bool $higherIsBetter = true, float $tolerance = 0.03): string
    {
        $values = array_values(array_filter($values, fn ($value): bool => $value !== null));
        $n = count($values);
        if ($n < 3) {
            return 'Not enough data';
        }
        $meanX = ($n - 1) / 2;
        $meanY = array_sum($values) / $n;
        $num = 0.0;
        $den = 0.0;
        foreach ($values as $x => $y) {
            $num += ($x - $meanX) * ($y - $meanY);
            $den += ($x - $meanX) ** 2;
        }
        $slope = $den > 0 ? $num / $den : 0.0;
        $relative = abs($meanY) > 0.0001 ? $slope / abs($meanY) : $slope;
        if (abs($relative) < $tolerance) {
            return 'Stable';
        }

        return ($relative > 0) === $higherIsBetter ? 'Improving' : 'Deteriorating';
    }

    /**
     * @param  array<int, float>  $closes
     */
    public static function sma(array $closes, int $period): ?float
    {
        return count($closes) >= $period ? array_sum(array_slice($closes, -$period)) / $period : null;
    }

    /**
     * Relative Strength Index (Wilder), 0–100.
     *
     * @param  array<int, float>  $closes
     */
    public static function rsi(array $closes, int $period = 14): ?float
    {
        if (count($closes) <= $period) {
            return null;
        }
        $gain = 0.0;
        $loss = 0.0;
        for ($i = 1; $i <= $period; $i++) {
            $change = $closes[$i] - $closes[$i - 1];
            $gain += max(0, $change);
            $loss += max(0, -$change);
        }
        $gain /= $period;
        $loss /= $period;
        for ($i = $period + 1; $i < count($closes); $i++) {
            $change = $closes[$i] - $closes[$i - 1];
            $gain = ($gain * ($period - 1) + max(0, $change)) / $period;
            $loss = ($loss * ($period - 1) + max(0, -$change)) / $period;
        }

        return $loss == 0.0 ? 100.0 : round(100 - 100 / (1 + $gain / $loss), 1);
    }

    /**
     * Average Directional Index (Wilder): trend strength, 0–100 (above 25 = a trending stock).
     *
     * @param  array<int, array{high: float, low: float, close: float}>  $bars
     */
    public static function adx(array $bars, int $period = 14): ?float
    {
        $count = count($bars);
        if ($count < $period * 2 + 1) {
            return null;
        }
        $tr = [];
        $plusDm = [];
        $minusDm = [];
        for ($i = 1; $i < $count; $i++) {
            $up = $bars[$i]['high'] - $bars[$i - 1]['high'];
            $down = $bars[$i - 1]['low'] - $bars[$i]['low'];
            $plusDm[] = $up > $down && $up > 0 ? $up : 0.0;
            $minusDm[] = $down > $up && $down > 0 ? $down : 0.0;
            $tr[] = max($bars[$i]['high'] - $bars[$i]['low'], abs($bars[$i]['high'] - $bars[$i - 1]['close']), abs($bars[$i]['low'] - $bars[$i - 1]['close']));
        }
        $smooth = fn (array $values): array => self::wilder($values, $period);
        $atr = $smooth($tr);
        $plus = $smooth($plusDm);
        $minus = $smooth($minusDm);
        $dx = [];
        foreach ($atr as $i => $range) {
            if ($range <= 0) {
                continue;
            }
            $pdi = 100 * $plus[$i] / $range;
            $mdi = 100 * $minus[$i] / $range;
            $dx[] = ($pdi + $mdi) > 0 ? 100 * abs($pdi - $mdi) / ($pdi + $mdi) : 0.0;
        }
        if (count($dx) < $period) {
            return null;
        }
        $adx = self::wilder($dx, $period);

        return round((float) end($adx), 1);
    }

    /**
     * Beta of daily returns against the market over the dates both series share.
     *
     * @param  array<string, float>  $stock  date => close
     * @param  array<string, float>  $market  date => close
     */
    public static function beta(array $stock, array $market): ?float
    {
        $dates = array_values(array_intersect(array_keys($stock), array_keys($market)));
        sort($dates);
        $s = [];
        $m = [];
        for ($i = 1; $i < count($dates); $i++) {
            $prev = $dates[$i - 1];
            $date = $dates[$i];
            if ($stock[$prev] > 0 && $market[$prev] > 0) {
                $s[] = $stock[$date] / $stock[$prev] - 1;
                $m[] = $market[$date] / $market[$prev] - 1;
            }
        }
        if (count($s) < 60) {
            return null;
        }
        $meanS = array_sum($s) / count($s);
        $meanM = array_sum($m) / count($m);
        $cov = 0.0;
        $var = 0.0;
        foreach ($s as $i => $value) {
            $cov += ($value - $meanS) * ($m[$i] - $meanM);
            $var += ($m[$i] - $meanM) ** 2;
        }

        return $var > 0 ? round($cov / $var, 2) : null;
    }

    /**
     * Perpetual earnings growth the current P/E implies at a given cost of equity (Gordon model).
     */
    public static function impliedGrowth(?float $pe, float $costOfEquity = 0.12): ?float
    {
        if ($pe === null || $pe <= 0) {
            return null;
        }

        return round(($costOfEquity * $pe - 1) / ($pe + 1) * 100, 1);
    }

    /**
     * Recent swing lows (support) and highs (resistance): local extremes over ±$span sessions.
     *
     * @param  array<int, array{high: float, low: float, close: float}>  $bars
     * @return array{support: array<int, float>, resistance: array<int, float>}
     */
    public static function levels(array $bars, int $span = 5): array
    {
        $last = (float) (end($bars)['close'] ?? 0);
        $support = [];
        $resistance = [];
        $count = count($bars);
        for ($i = $span; $i < $count - $span; $i++) {
            $window = array_slice($bars, $i - $span, $span * 2 + 1);
            if ($bars[$i]['low'] == min(array_column($window, 'low')) && $bars[$i]['low'] < $last) {
                $support[] = round($bars[$i]['low'], 2);
            }
            if ($bars[$i]['high'] == max(array_column($window, 'high')) && $bars[$i]['high'] > $last) {
                $resistance[] = round($bars[$i]['high'], 2);
            }
        }
        rsort($support);
        sort($resistance);

        return ['support' => array_slice(array_values(array_unique($support)), 0, 2), 'resistance' => array_slice(array_values(array_unique($resistance)), 0, 2)];
    }

    /**
     * @param  array<int, float>  $values
     * @return array<int, float>
     */
    private static function wilder(array $values, int $period): array
    {
        $out = [];
        $sum = array_sum(array_slice($values, 0, $period));
        $out[$period - 1] = $sum / $period;
        for ($i = $period; $i < count($values); $i++) {
            $out[$i] = ($out[$i - 1] * ($period - 1) + $values[$i]) / $period;
        }

        return $out;
    }
}
