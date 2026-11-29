<?php

namespace App\Services\FundFlows;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Turns monthly holdings snapshots into month-to-month flows: for every scheme and stock, whether the
 * scheme opened, added to, trimmed, exited or held its position, measured in shares.
 *
 * Shares are used instead of portfolio weight because a weight moves with the share price even when
 * the fund does nothing. Bonus issues and splits multiply every holder's shares by the same ratio,
 * which would look like heavy buying, so those are detected and adjusted for.
 */
class FundFlowBuilder
{
    /**
     * A position change smaller than this (in %) is treated as holding steady, not buying or selling.
     */
    public const HOLD_THRESHOLD_PCT = 1.0;

    /**
     * Bumped after every rebuild so cached signals are recomputed.
     */
    public const CACHE_VERSION_KEY = 'mutual-funds.flows.version';

    /**
     * Share ratios that bonus issues, splits and consolidations produce.
     */
    private const CORPORATE_ACTION_RATIOS = [1.1, 1.2, 1.25, 4 / 3, 1.5, 2, 2.5, 3, 4, 5, 6, 10, 20, 0.5, 0.2, 0.1];

    private const PASSIVE_CATEGORY = 'Index Funds / ETFs';

    /**
     * Rebuild every month-to-month flow from the stored holdings.
     *
     * @return array<string, int> number of flow rows per month
     */
    public function rebuild(): array
    {
        $months = DB::table('mutual_fund_holdings')->distinct()->orderBy('holding_month')->pluck('holding_month')->values();
        $written = [];

        DB::table('mutual_fund_flows')->delete();

        for ($index = 1; $index < $months->count(); $index++) {
            $written[substr((string) $months[$index], 0, 10)] = $this->buildMonth((string) $months[$index - 1], (string) $months[$index]);
        }

        Cache::forever(self::CACHE_VERSION_KEY, (int) Cache::get(self::CACHE_VERSION_KEY, 1) + 1);

        return $written;
    }

    public static function isPassive(string $schemeName, string $category): bool
    {
        return $category === self::PASSIVE_CATEGORY
            || preg_match('/\bETF\b|\bIndex\b|\bFoF\b|Fund of Funds?/i', $schemeName) === 1;
    }

    /**
     * The ratio every holder's shares were multiplied by (bonus/split), or 1 when there was none.
     *
     * Funds trade independently, so when most holders' shares changed by exactly the same common
     * ratio, it was a corporate action rather than buying.
     *
     * @param  array<int, float>  $ratios  current shares / previous shares, one per scheme holding in both months
     */
    public static function corporateActionFactor(array $ratios): float
    {
        if (count($ratios) < 3) {
            return 1.0;
        }

        sort($ratios);
        $median = $ratios[intdiv(count($ratios), 2)];

        $snapped = null;
        foreach (self::CORPORATE_ACTION_RATIOS as $ratio) {
            if (abs($median / $ratio - 1) <= 0.005) {
                $snapped = $ratio;
                break;
            }
        }
        if ($snapped === null) {
            return 1.0;
        }

        $matching = count(array_filter($ratios, static fn (float $ratio): bool => abs($ratio / $snapped - 1) <= 0.01));

        return $matching / count($ratios) >= 0.6 ? (float) $snapped : 1.0;
    }

    private function buildMonth(string $previousMonth, string $month): int
    {
        $previous = $this->snapshot($previousMonth);
        $current = $this->snapshot($month);

        $previousSchemes = $previous->mapWithKeys(fn (array $row): array => [$row['scheme_name'] => true])->all();
        $currentSchemes = $current->mapWithKeys(fn (array $row): array => [$row['scheme_name'] => true])->all();

        $ratiosByStock = [];
        foreach ($current as $key => $row) {
            $before = $previous[$key] ?? null;
            if ($before !== null && $before['shares'] > 0 && $row['shares'] > 0) {
                $ratiosByStock[$row['stock_key']][] = $row['shares'] / $before['shares'];
            }
        }
        $factors = array_map(self::corporateActionFactor(...), $ratiosByStock);
        $prices = $this->monthEndPrices($month, $current, $previous, $factors);

        $rows = [];
        foreach ($current as $key => $row) {
            $before = $previous[$key] ?? null;
            $rows[] = $this->flowRow($row, $before, $factors[$row['stock_key']] ?? 1.0, $previousMonth, $month, isset($previousSchemes[$row['scheme_name']]), $prices[$row['stock_key']] ?? 0.0);
        }

        foreach ($previous as $key => $before) {
            // A scheme missing from this month's data was not exported, not sold out: skip it.
            if (! isset($current[$key]) && isset($currentSchemes[$before['scheme_name']])) {
                $rows[] = $this->flowRow(null, $before, $factors[$before['stock_key']] ?? 1.0, $previousMonth, $month, true, $prices[$before['stock_key']] ?? 0.0);
            }
        }

        DB::transaction(function () use ($rows): void {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('mutual_fund_flows')->insert($chunk);
            }
        });

        return count($rows);
    }

    /**
     * Each stock's month-end price, in rupee crore per share.
     *
     * The market close from our own price history comes first. Fund-reported holding values are
     * only a fallback, and their middle value is used: many funds' reported values are worked out
     * from an out-of-date fund size, so one fund's figure can be far from the real price.
     *
     * @param  Collection<string, array<string, mixed>>  $current
     * @param  Collection<string, array<string, mixed>>  $previous
     * @param  array<string, float>  $factors
     * @return array<string, float>
     */
    private function monthEndPrices(string $month, Collection $current, Collection $previous, array $factors): array
    {
        $start = Carbon::parse(substr($month, 0, 10))->startOfMonth();
        $stockIds = $current->merge($previous)->pluck('stock_id', 'stock_key')->filter()->all();

        $closes = [];
        foreach (array_chunk(array_unique(array_values($stockIds)), 500) as $chunk) {
            $latest = DB::table('ohlcv_bars')
                ->select('stock_id')
                ->selectRaw('MAX(bar_date) AS bar_date')
                ->whereIn('stock_id', $chunk)
                ->whereBetween('bar_date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])
                ->groupBy('stock_id');
            DB::table('ohlcv_bars')
                ->joinSub($latest, 'month_end', fn ($join) => $join->on('month_end.stock_id', '=', 'ohlcv_bars.stock_id')->on('month_end.bar_date', '=', 'ohlcv_bars.bar_date'))
                ->pluck('ohlcv_bars.close', 'ohlcv_bars.stock_id')
                ->each(function ($close, $stockId) use (&$closes): void {
                    $closes[(int) $stockId] = (float) $close;
                });
        }

        $reported = [];
        foreach ($current as $row) {
            if ($row['shares'] > 0 && (float) $row['value_cr'] > 0) {
                $reported[$row['stock_key']]['now'][] = (float) $row['value_cr'] / $row['shares'];
            }
        }
        foreach ($previous as $row) {
            if ($row['shares'] > 0 && (float) $row['value_cr'] > 0) {
                $reported[$row['stock_key']]['before'][] = (float) $row['value_cr'] / $row['shares'] / ($factors[$row['stock_key']] ?? 1.0);
            }
        }

        $prices = [];
        foreach ($current->merge($previous)->pluck('stock_key')->unique() as $stockKey) {
            $stockId = $stockIds[$stockKey] ?? null;
            $prices[$stockKey] = match (true) {
                $stockId !== null && ($closes[(int) $stockId] ?? 0) > 0 => $closes[(int) $stockId] / 10_000_000,
                isset($reported[$stockKey]['now']) => self::median($reported[$stockKey]['now']),
                isset($reported[$stockKey]['before']) => self::median($reported[$stockKey]['before']),
                default => 0.0,
            };
        }

        return $prices;
    }

    /**
     * @param  array<int, float>  $values
     */
    private static function median(array $values): float
    {
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * @param  array<string, mixed>|null  $now
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>
     */
    private function flowRow(?array $now, ?array $before, float $factor, string $previousMonth, string $month, bool $schemeExistedBefore, float $pricePerShareCr = 0.0): array
    {
        $source = $now ?? $before;
        $shares = (int) ($now['shares'] ?? 0);
        $previousShares = (int) ($before['shares'] ?? 0);
        $adjustedPrevious = (int) round($previousShares * $factor);
        $change = $shares - $adjustedPrevious;
        $changePct = $adjustedPrevious > 0 ? round($change / $adjustedPrevious * 100, 2) : null;

        $action = match (true) {
            ! $schemeExistedBefore => 'launch',
            $adjustedPrevious === 0 && $shares > 0 => 'new',
            $shares === 0 && $adjustedPrevious > 0 => 'exit',
            $changePct !== null && $changePct >= self::HOLD_THRESHOLD_PCT => 'add',
            $changePct !== null && $changePct <= -self::HOLD_THRESHOLD_PCT => 'trim',
            default => 'hold',
        };

        return [
            'holding_month' => substr($month, 0, 10),
            'previous_month' => substr($previousMonth, 0, 10),
            'scheme_name' => $source['scheme_name'],
            'scheme_code' => $source['scheme_code'],
            'amc' => $source['amc'],
            'category' => $source['category'],
            'is_passive' => self::isPassive($source['scheme_name'], $source['category']),
            'stock_key' => $source['stock_key'],
            'stock_id' => $now['stock_id'] ?? $before['stock_id'] ?? null,
            'stock_name' => $source['stock_name'],
            'previous_shares' => $previousShares,
            'shares' => $shares,
            'split_factor' => round($factor, 4),
            'share_change' => $change,
            'change_pct' => $changePct === null ? null : max(-999999, min(999999, $changePct)),
            'action' => $action,
            'weight_pct' => (float) ($now['weight_pct'] ?? 0),
            'previous_weight_pct' => (float) ($before['weight_pct'] ?? 0),
            // Rupee values at the month-end price: holding now, and shares bought (+) or sold (-).
            'value_cr' => $pricePerShareCr > 0 ? round($shares * $pricePerShareCr, 2) : (float) ($now['value_cr'] ?? 0),
            'flow_value_cr' => round($change * $pricePerShareCr, 2),
        ];
    }

    /**
     * @return Collection<string, array<string, mixed>> keyed by scheme and stock
     */
    private function snapshot(string $month): Collection
    {
        $rows = [];
        DB::table('mutual_fund_holdings')
            ->select('scheme_name', 'scheme_code', 'amc', 'category', 'stock_key', 'stock_id', 'stock_name', 'shares', 'weight_pct', 'value_cr')
            ->where('holding_month', $month)
            ->orderBy('id')
            ->chunk(5000, function (Collection $chunk) use (&$rows): void {
                foreach ($chunk as $row) {
                    $rows[$row->scheme_name."\x1f".$row->stock_key] = (array) $row;
                }
            });

        return collect($rows);
    }
}
