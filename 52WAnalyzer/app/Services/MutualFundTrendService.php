<?php

namespace App\Services;

use App\Models\Stock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MutualFundTrendService
{
    private const FACET_CACHE_TTL_SECONDS = 86400;

    /**
     * Versioned keys: the cache store only restores scalars and arrays (not
     * objects), so facets are cached as plain arrays and rebuilt on read.
     */
    private const FACET_CACHE_KEYS = [
        'mutual-funds.facets.v2.categories',
        'mutual-funds.facets.v2.amcs',
        'mutual-funds.facets.v2.months',
    ];

    /**
     * Holdings only change on import, which bumps the cache version, so comparisons can be kept for weeks.
     */
    private const TRANSITION_CACHE_TTL_SECONDS = 30 * 86400;

    /**
     * Bumping this number orphans every cached month-to-month comparison at once.
     */
    private const TRANSITION_CACHE_VERSION_KEY = 'mutual-funds.transitions.version';

    /**
     * Clear the cached filter facets and month comparisons after holdings are imported.
     */
    public static function flushFacetCache(): void
    {
        foreach (self::FACET_CACHE_KEYS as $key) {
            Cache::forget($key);
        }

        Cache::forever(self::TRANSITION_CACHE_VERSION_KEY, (int) Cache::get(self::TRANSITION_CACHE_VERSION_KEY, 1) + 1);
    }

    /**
     * Changes whenever holdings are imported; a warm-up done under an older version is out of date.
     */
    public static function cacheVersion(): int
    {
        return (int) Cache::get(self::TRANSITION_CACHE_VERSION_KEY, 1);
    }

    /**
     * @return Collection<int, string>
     */
    public function availableCategories(): Collection
    {
        return collect(Cache::remember(self::FACET_CACHE_KEYS[0], self::FACET_CACHE_TTL_SECONDS, fn (): array => DB::table('mutual_fund_holdings')
            ->select('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->all()));
    }

    /**
     * @return Collection<int, string>
     */
    public function availableAmcs(): Collection
    {
        return collect(Cache::remember(self::FACET_CACHE_KEYS[1], self::FACET_CACHE_TTL_SECONDS, fn (): array => DB::table('mutual_fund_holdings')
            ->whereNotNull('amc')
            ->where('amc', '!=', '')
            ->distinct()
            ->orderBy('amc')
            ->pluck('amc')
            ->all()));
    }

    /**
     * @return Collection<int, object{holding_month: string, month_label: string}>
     */
    public function availableMonths(): Collection
    {
        $months = Cache::remember(self::FACET_CACHE_KEYS[2], self::FACET_CACHE_TTL_SECONDS, fn (): array => DB::table('mutual_fund_holdings')
            ->select('holding_month')
            ->selectRaw('MAX(month_label) AS month_label')
            ->groupBy('holding_month')
            ->orderByDesc('holding_month')
            ->get()
            ->map(static fn (object $month): array => (array) $month)
            ->all());

        return collect($months)->map(static fn (array $month): object => (object) $month)->values();
    }

    /**
     * @return array{
     *     categories: Collection<int, string>,
     *     months: Collection<int, object{holding_month: string, month_label: string}>,
     *     transitions: list<string>,
     *     stocks: list<array<string, mixed>>,
     *     scheme_count: int,
     *     scheme_name: ?string,
     *     total_stock_count: int
     * }
     */
    /**
     * @param  array{
     *     amc?: ?string,
     *     sector?: ?string,
     *     market_cap_min?: ?float,
     *     market_cap_max?: ?float,
     *     holding_change_min?: ?float,
     *     holding_change_max?: ?float
     * }  $filters
     */
    public function buildMatrix(
        string $category,
        int $totalPeriods,
        int $targetCount,
        ?string $smartFilter,
        string $search,
        string $marketCategory = Stock::DEFAULT_MARKET_CATEGORY,
        ?int $schemeCode = null,
        array $filters = []
    ): array {
        $categories = $this->availableCategories();
        $months = $this->availableMonths();
        $monthsToCompare = min($totalPeriods, max(0, $months->count() - 1));
        $selectedCategory = $category === 'ALL' ? null : $category;
        $search = trim($search);

        $transitions = [];
        for ($index = 0; $index < $monthsToCompare; $index++) {
            $newer = $months[$index];
            $older = $months[$index + 1];
            $transitions[] = [
                'label' => "{$older->month_label} -> {$newer->month_label}",
                'older' => $older->holding_month,
                'newer' => $newer->holding_month,
            ];
        }

        $stockRows = [];
        foreach ($transitions as $transition) {
            $rows = $this->transitionRows(
                $transition['older'],
                $transition['newer'],
                $selectedCategory,
                $search,
                $marketCategory,
                $schemeCode,
                $filters['amc'] ?? null,
                $filters['focus'] ?? null
            );

            foreach ($rows as $row) {
                $stockName = (string) $row->stock_name;
                $stockKey = $row->stock_id ? 'STOCK:'.$row->stock_id : 'NAME:'.$stockName;
                if (! isset($stockRows[$stockKey])) {
                    $stockRows[$stockKey] = [
                        'stock_name' => $stockName,
                        'stock_id' => $row->stock_id ? (int) $row->stock_id : null,
                        'values' => array_fill_keys(
                            array_column($transitions, 'label'),
                            null
                        ),
                        'net_values' => [],
                        'buying_funds' => [],
                        'selling_funds' => [],
                        'fund_counts' => [],
                        'positive_periods' => 0,
                        'negative_periods' => 0,
                        'active_periods' => 0,
                        'sector' => null,
                        'market_cap_cr' => null,
                    ];
                }

                $label = $transition['label'];
                $averageChange = (float) $row->average_delta;
                $stockRows[$stockKey]['values'][$label] = round($averageChange, 2);
                $stockRows[$stockKey]['net_values'][$label] = round((float) $row->net_delta, 2);
                $stockRows[$stockKey]['buying_funds'][$label] = (int) $row->buying_funds;
                $stockRows[$stockKey]['selling_funds'][$label] = (int) $row->selling_funds;
                $stockRows[$stockKey]['fund_counts'][$label] = (int) $row->fund_count;
                $stockRows[$stockKey]['active_periods']++;

                if ($averageChange > 0.005) {
                    $stockRows[$stockKey]['positive_periods']++;
                } elseif ($averageChange < -0.005) {
                    $stockRows[$stockKey]['negative_periods']++;
                }
            }
        }

        $stockRows = array_values(array_filter(
            $stockRows,
            static function (array $row) use ($smartFilter, $targetCount): bool {
                return match ($smartFilter) {
                    'positive' => $row['positive_periods'] >= $targetCount,
                    'negative' => $row['negative_periods'] >= $targetCount,
                    default => true,
                };
            }
        ));
        $stockIds = array_values(array_unique(array_filter(array_column($stockRows, 'stock_id'))));
        $stocksById = Stock::query()->with('marketIndices:id,name')->whereIn('id', $stockIds)->get()->keyBy('id');
        foreach ($stockRows as &$stockRow) {
            $stock = $stockRow['stock_id'] ? $stocksById->get($stockRow['stock_id']) : null;
            $stockRow['market_category'] = $stock?->marketCategoryLabel() ?? Stock::MARKET_CATEGORIES['OTHER'];
            $stockRow['index_names'] = $stock?->marketIndices->pluck('name')->all() ?? [];
            $stockRow['sector'] = $stock?->sector;
            $stockRow['market_cap_cr'] = $stock?->market_cap_cr !== null
                ? (float) $stock->market_cap_cr
                : null;
        }
        unset($stockRow);

        $stockRows = array_values(array_filter($stockRows, static function (array $row) use ($filters): bool {
            if (($filters['sector'] ?? null) !== null && $row['sector'] !== $filters['sector']) {
                return false;
            }

            if (($filters['market_cap_min'] ?? null) !== null
                && ($row['market_cap_cr'] === null || $row['market_cap_cr'] < $filters['market_cap_min'])) {
                return false;
            }
            if (($filters['market_cap_max'] ?? null) !== null
                && ($row['market_cap_cr'] === null || $row['market_cap_cr'] > $filters['market_cap_max'])) {
                return false;
            }

            $latestTransition = array_key_first($row['values']);
            $latestChange = $latestTransition === null ? null : $row['values'][$latestTransition];
            if (($filters['holding_change_min'] ?? null) !== null
                && ($latestChange === null || $latestChange < $filters['holding_change_min'])) {
                return false;
            }
            if (($filters['holding_change_max'] ?? null) !== null
                && ($latestChange === null || $latestChange > $filters['holding_change_max'])) {
                return false;
            }

            return true;
        }));

        usort(
            $stockRows,
            static fn (array $left, array $right): int => strcasecmp($left['stock_name'], $right['stock_name'])
        );

        $schemeQuery = DB::table('mutual_fund_holdings')->distinct();
        if ($selectedCategory !== null) {
            $schemeQuery->where('category', $selectedCategory);
        }
        if ($schemeCode !== null) {
            $schemeQuery->where('scheme_code', $schemeCode);
        }
        if (($filters['amc'] ?? null) !== null) {
            $schemeQuery->where('amc', $filters['amc']);
        }

        return [
            'categories' => $categories,
            'months' => $months,
            'transitions' => array_column($transitions, 'label'),
            'transition_months' => array_column($transitions, null, 'label'),
            'stocks' => $stockRows,
            'scheme_count' => $schemeQuery->count('scheme_name'),
            'scheme_name' => $schemeCode === null
                ? null
                : DB::table('mutual_fund_holdings')
                    ->where('scheme_code', $schemeCode)
                    ->orderBy('scheme_name')
                    ->value('scheme_name'),
            'total_stock_count' => count($stockRows),
        ];
    }

    /**
     * @param  list<int>  $stockIds
     * @return Collection<int, object{stock_id: int, change: float, latest_month: string, previous_month: string}>
     */
    public function latestStockSignals(array $stockIds): Collection
    {
        if ($stockIds === []) {
            return collect();
        }

        // What actively managed funds did in the latest month, in split-adjusted shares (the same
        // figures as the Fund Flow Tracker). Summing portfolio weights instead misleads: the total moves
        // with prices and with how many schemes were imported each month.
        $latestMonth = DB::table('mutual_fund_flows')->max('holding_month');
        if ($latestMonth === null) {
            return collect();
        }

        $signals = collect();
        foreach (array_chunk($stockIds, 500) as $stockIdChunk) {
            $rows = DB::table('mutual_fund_flows')
                ->select('stock_id')
                ->selectRaw('MAX(previous_month) AS previous_month')
                ->selectRaw('SUM(previous_shares) AS previous_shares, SUM(shares) AS shares, SUM(flow_value_cr) AS flow_value_cr')
                ->selectRaw('SUM(CASE WHEN share_change > 0 THEN 1 ELSE 0 END) AS buyers, SUM(CASE WHEN share_change < 0 THEN 1 ELSE 0 END) AS sellers')
                ->selectRaw('SUM(CASE WHEN shares > 0 THEN 1 ELSE 0 END) AS holders')
                ->where('holding_month', $latestMonth)
                ->where('is_passive', false)
                ->whereIn('stock_id', $stockIdChunk)
                ->groupBy('stock_id')
                ->get();

            foreach ($rows as $row) {
                $previousShares = (float) $row->previous_shares;
                $signals->put((int) $row->stock_id, (object) [
                    'stock_id' => (int) $row->stock_id,
                    'change_pct' => $previousShares > 0 ? round(((float) $row->shares / $previousShares - 1) * 100, 1) : null,
                    'buyers' => (int) $row->buyers,
                    'sellers' => (int) $row->sellers,
                    'holders' => (int) $row->holders,
                    'flow_value_cr' => round((float) $row->flow_value_cr, 1),
                    'latest_month' => date('M-y', strtotime((string) $latestMonth)),
                    'previous_month' => $row->previous_month ? date('M-y', strtotime((string) $row->previous_month)) : null,
                ]);
            }
        }

        return $signals;
    }

    /**
     * Which fund houses bought or sold one stock between two months. A scheme
     * counts as buying or selling by the change in its portfolio weight, the
     * same rule the trend matrix uses, so the counts always agree with it.
     *
     * @return array{
     *     totals: array<string, int|float>,
     *     amcs: list<array<string, mixed>>
     * }
     */
    public function stockActivity(
        ?int $stockId,
        ?string $stockName,
        string $olderMonth,
        string $newerMonth,
        ?string $category = null,
        ?int $schemeCode = null,
        ?string $amc = null,
        array $unlinkedNames = [],
    ): array {
        $query = DB::table('mutual_fund_holdings')
            ->select('scheme_name', 'stock_key', 'amc', 'category')
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN weight_pct ELSE 0 END) AS old_weight', [$olderMonth])
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN weight_pct ELSE 0 END) AS new_weight', [$newerMonth])
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN shares ELSE 0 END) AS old_shares', [$olderMonth])
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN shares ELSE 0 END) AS new_shares', [$newerMonth])
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN value_cr ELSE 0 END) AS old_value', [$olderMonth])
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN value_cr ELSE 0 END) AS new_value', [$newerMonth])
            ->whereIn('holding_month', [$olderMonth, $newerMonth])
            ->groupBy('scheme_name', 'stock_key', 'amc', 'category');

        if ($stockId !== null) {
            // $unlinkedNames: fund-reported spellings of this stock on rows that carry no stock id.
            $query->where(function (Builder $match) use ($stockId, $unlinkedNames): void {
                $match->where('stock_id', $stockId);
                if ($unlinkedNames !== []) {
                    $match->orWhere(fn (Builder $unlinked) => $unlinked->whereNull('stock_id')->whereIn('stock_name', $unlinkedNames));
                }
            });
        } else {
            $query->whereNull('stock_id')->where('stock_name', $stockName);
        }
        if ($category !== null) {
            $query->where('category', $category);
        }
        if ($schemeCode !== null) {
            $query->where('scheme_code', $schemeCode);
        }
        if ($amc !== null) {
            $query->where('amc', $amc);
        }

        $amcs = [];
        $totals = ['buying_funds' => 0, 'selling_funds' => 0, 'unchanged_funds' => 0, 'new_entries' => 0, 'exits' => 0, 'net_delta' => 0.0];

        foreach ($query->get() as $row) {
            $oldWeight = (float) $row->old_weight;
            $newWeight = (float) $row->new_weight;
            $delta = $newWeight - $oldWeight;
            $status = match (true) {
                $oldWeight <= 0 && $newWeight > 0 => 'new',
                $newWeight <= 0 && $oldWeight > 0 => 'exit',
                $delta > 0.005 => 'buy',
                $delta < -0.005 => 'sell',
                default => 'flat',
            };

            $house = $row->amc !== null && $row->amc !== '' ? $row->amc : 'Unknown fund house';
            $amcs[$house] ??= [
                'amc' => $house, 'buying' => 0, 'selling' => 0, 'unchanged' => 0,
                'net_delta' => 0.0, 'shares_change' => 0, 'value_change_cr' => 0.0, 'schemes' => [],
            ];

            $bucket = match ($status) {
                'new', 'buy' => 'buying',
                'exit', 'sell' => 'selling',
                default => 'unchanged',
            };
            $amcs[$house][$bucket]++;
            $totals[$bucket.'_funds']++;
            $totals['new_entries'] += $status === 'new' ? 1 : 0;
            $totals['exits'] += $status === 'exit' ? 1 : 0;
            $totals['net_delta'] += $delta;

            $amcs[$house]['net_delta'] += $delta;
            $amcs[$house]['shares_change'] += (int) $row->new_shares - (int) $row->old_shares;
            $amcs[$house]['value_change_cr'] += (float) $row->new_value - (float) $row->old_value;
            $amcs[$house]['schemes'][] = [
                'scheme_name' => $row->scheme_name,
                'category' => $row->category,
                'old_weight' => round($oldWeight, 2),
                'new_weight' => round($newWeight, 2),
                'delta' => round($delta, 2),
                'shares_change' => (int) $row->new_shares - (int) $row->old_shares,
                'status' => $status,
            ];
        }

        $list = array_map(static function (array $house): array {
            usort($house['schemes'], static fn (array $left, array $right): int => abs($right['delta']) <=> abs($left['delta']));
            $house['net_delta'] = round($house['net_delta'], 2);
            $house['value_change_cr'] = round($house['value_change_cr'], 2);

            return $house;
        }, array_values($amcs));
        usort($list, static fn (array $left, array $right): int => abs($right['net_delta']) <=> abs($left['net_delta']));

        $totals['net_delta'] = round($totals['net_delta'], 2);
        $totals['fund_houses'] = count($list);

        return ['totals' => $totals, 'amcs' => $list];
    }

    /**
     * @return Collection<int, object{
     *     stock_name: string,
     *     net_delta: float,
     *     average_delta: float,
     *     buying_funds: int,
     *     selling_funds: int,
     *     fund_count: int
     * }>
     */
    private function transitionRows(
        string $olderMonth,
        string $newerMonth,
        ?string $category,
        string $search,
        string $marketCategory,
        ?int $schemeCode,
        ?string $amc,
        ?array $focus = null
    ): Collection {
        // Comparing two months groups ~160k holdings and takes seconds; holdings only change on import,
        // so each filter combination is computed once and reused until the next import.
        $cacheKey = 'mutual-funds.transitions.v'.Cache::get(self::TRANSITION_CACHE_VERSION_KEY, 1).'.'
            .md5(json_encode([$olderMonth, $newerMonth, $category, $search, $marketCategory, $schemeCode, $amc, $focus]));
        $compute = fn (): array => Cache::remember($cacheKey, self::TRANSITION_CACHE_TTL_SECONDS, fn (): array => $this
            ->queryTransitionRows($olderMonth, $newerMonth, $category, $search, $marketCategory, $schemeCode, $amc, $focus)
            ->map(fn (object $row): array => (array) $row)
            ->all());

        // When many visitors arrive on a cold cache, one computes and the rest wait for its result
        // instead of all running the same heavy query at once.
        $rows = Cache::get($cacheKey);
        if (! is_array($rows)) {
            try {
                $rows = Cache::lock($cacheKey.'.lock', 120)->block(90, $compute);
            } catch (LockTimeoutException) {
                $rows = $compute();
            }
        }

        return collect($rows)->map(fn (array $row): object => (object) $row);
    }

    /**
     * @param  array{id: int|null, name: string, names: array<int, string>}|null  $focus
     * @return Collection<int, object>
     */
    private function queryTransitionRows(
        string $olderMonth,
        string $newerMonth,
        ?string $category,
        string $search,
        string $marketCategory,
        ?int $schemeCode,
        ?string $amc,
        ?array $focus
    ): Collection {
        $older = $this->monthChanges($olderMonth, -1, $category, $search, $marketCategory, $schemeCode, $amc, $focus);
        $newer = $this->monthChanges($newerMonth, 1, $category, $search, $marketCategory, $schemeCode, $amc, $focus);
        $combined = $older->unionAll($newer);

        $schemeChanges = DB::query()
            ->fromSub($combined, 'monthly_changes')
            ->select('scheme_name', 'stock_key', 'stock_name', 'stock_id')
            ->selectRaw('SUM(delta) AS scheme_delta')
            ->groupBy('scheme_name', 'stock_key', 'stock_name', 'stock_id');

        return DB::query()
            ->fromSub($schemeChanges, 'scheme_changes')
            ->select('stock_name', 'stock_id')
            ->selectRaw('SUM(scheme_delta) AS net_delta')
            ->selectRaw('AVG(scheme_delta) AS average_delta')
            ->selectRaw('SUM(CASE WHEN scheme_delta > 0.005 THEN 1 ELSE 0 END) AS buying_funds')
            ->selectRaw('SUM(CASE WHEN scheme_delta < -0.005 THEN 1 ELSE 0 END) AS selling_funds')
            ->selectRaw('COUNT(*) AS fund_count')
            ->groupBy('stock_name', 'stock_id')
            ->get();
    }

    private function monthChanges(
        string $month,
        int $direction,
        ?string $category,
        string $search,
        string $marketCategory,
        ?int $schemeCode,
        ?string $amc,
        ?array $focus = null
    ): Builder {
        $query = DB::table('mutual_fund_holdings')
            ->select('scheme_name', 'stock_key', 'stock_name', 'stock_id')
            ->selectRaw('SUM(weight_pct) * ? AS delta', [$direction])
            ->where('holding_month', $month)
            ->groupBy('scheme_name', 'stock_key', 'stock_name', 'stock_id');

        if ($focus !== null) {
            // One stock only. Funds spell the company their own way and many rows carry no stock id,
            // so rows match by id or by a fund-reported name, and are presented as a single stock.
            $query = DB::table('mutual_fund_holdings')
                ->select('scheme_name', 'stock_key')
                ->selectRaw('? AS stock_name', [$focus['name']])
                ->selectRaw('? AS stock_id', [$focus['id']])
                ->selectRaw('SUM(weight_pct) * ? AS delta', [$direction])
                ->where('holding_month', $month)
                ->where(function (Builder $match) use ($focus): void {
                    $match->where('stock_id', $focus['id']);
                    if ($focus['names'] !== []) {
                        $match->orWhere(fn (Builder $unlinked) => $unlinked->whereNull('stock_id')->whereIn('stock_name', $focus['names']));
                    }
                })
                ->groupBy('scheme_name', 'stock_key');

            if ($category !== null) {
                $query->where('category', $category);
            }
            if ($schemeCode !== null) {
                $query->where('scheme_code', $schemeCode);
            }
            if ($amc !== null) {
                $query->where('amc', $amc);
            }

            return $query;
        }

        if ($category !== null) {
            $query->where('category', $category);
        }
        if ($schemeCode !== null) {
            $query->where('scheme_code', $schemeCode);
        }
        if ($amc !== null) {
            $query->where('amc', $amc);
        }

        if ($search !== '') {
            $searchPattern = "%{$search}%";
            $query->where(function (Builder $query) use ($searchPattern): void {
                $query->where('stock_name', 'like', $searchPattern)
                    ->orWhereIn('stock_id', Stock::query()
                        ->where('symbol', 'like', $searchPattern)
                        ->orWhere('company_name', 'like', $searchPattern)
                        ->select('id'));
            });
        }

        if ($marketCategory !== 'ALL') {
            $query->whereIn('stock_id', Stock::query()->marketCategory($marketCategory)->select('id'));
        }

        return $query;
    }
}
