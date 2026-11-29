<?php

namespace App\Services\FundFlows;

use App\Models\Stock;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Signals mined from month-to-month fund flows (see FundFlowBuilder). Every method reads the
 * mutual_fund_flows table, which only changes when holdings are imported, so results are cached
 * until the next rebuild.
 *
 * By default only actively managed schemes count: index funds and ETFs buy whatever the index
 * holds, so their flows say nothing about a manager's view of a stock.
 */
class FundFlowSignals
{
    public const MAX_BASKET_HOUSES = 5;

    private const CACHE_TTL_SECONDS = 21600;

    private const BUYING = ['new', 'add'];

    private const SELLING = ['trim', 'exit'];

    /**
     * @return Collection<int, array{value: string, date: string, label: string}> newest first
     */
    public function months(): Collection
    {
        return collect($this->remember('months', [], fn (): array => DB::table('mutual_fund_flows')
            ->distinct()
            ->orderByDesc('holding_month')
            ->pluck('holding_month')
            ->map(fn ($month): array => [
                'value' => (string) $month,
                'date' => substr((string) $month, 0, 10),
                'label' => Carbon::parse(substr((string) $month, 0, 10))->format('M-y'),
            ])
            ->all()));
    }

    /**
     * @return Collection<int, string>
     */
    public function amcs(): Collection
    {
        return collect($this->remember('amcs', [], fn (): array => DB::table('mutual_fund_flows')
            ->where('is_passive', false)
            ->whereNotNull('amc')
            ->where('amc', '!=', '')
            ->distinct()
            ->orderBy('amc')
            ->pluck('amc')
            ->all()));
    }

    /**
     * @return Collection<int, string>
     */
    public function categories(): Collection
    {
        return collect($this->remember('categories', [], fn (): array => DB::table('mutual_fund_flows')
            ->where('is_passive', false)
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->all()));
    }

    /**
     * What a chosen group of fund houses did with each stock over the last few months, and how that
     * compares with every other fund house.
     *
     * @param  array<int, string>  $amcs
     * @return array{houses: array<int, string>, months: array<int, string>, rows: array<int, array<string, mixed>>}
     */
    public function basket(array $amcs, ?string $category, int $periods, bool $includePassive, string $side): array
    {
        $amcs = array_values(array_slice(array_unique($amcs), 0, self::MAX_BASKET_HOUSES));
        $months = $this->months()->take(max(1, $periods));
        if ($amcs === [] || $months->isEmpty()) {
            return ['houses' => $amcs, 'months' => [], 'rows' => []];
        }

        return $this->remember('basket', [$amcs, $category, $periods, $includePassive, $side], function () use ($amcs, $category, $months, $includePassive, $side): array {
            $monthValues = $months->pluck('value')->all();
            $first = $months->last()['value'];
            $last = $months->first()['value'];

            $positions = $this->scope($monthValues, $category, $includePassive)
                ->whereIn('amc', $amcs)
                ->select('amc', 'stock_key')
                ->selectRaw('MAX(stock_name) AS stock_name, MAX(stock_id) AS stock_id')
                ->selectRaw('SUM(share_change) AS share_change, SUM(flow_value_cr) AS flow_value_cr')
                ->selectRaw('SUM(CASE WHEN holding_month = ? THEN previous_shares * split_factor ELSE 0 END) AS start_shares', [$first])
                ->selectRaw('SUM(CASE WHEN holding_month = ? THEN shares ELSE 0 END) AS end_shares', [$last])
                ->selectRaw("SUM(CASE WHEN action = 'new' THEN 1 ELSE 0 END) AS opened")
                ->selectRaw("SUM(CASE WHEN action = 'exit' THEN 1 ELSE 0 END) AS exited")
                ->groupBy('amc', 'stock_key')
                ->get();

            $stocks = [];
            foreach ($positions as $position) {
                $stance = $this->stance((float) $position->start_shares, (float) $position->end_shares, (float) $position->share_change);
                if ($stance === null) {
                    continue;
                }

                $stocks[$position->stock_key] ??= [
                    'stock_key' => $position->stock_key,
                    'stock_name' => $position->stock_name,
                    'stock_id' => $position->stock_id ? (int) $position->stock_id : null,
                    'houses' => [],
                    'buying' => 0,
                    'selling' => 0,
                    'flow_value_cr' => 0.0,
                ];
                $stocks[$position->stock_key]['houses'][$position->amc] = $stance;
                $stocks[$position->stock_key]['flow_value_cr'] += (float) $position->flow_value_cr;
                if (in_array($stance['label'], ['New', 'Buying'], true)) {
                    $stocks[$position->stock_key]['buying']++;
                } elseif (in_array($stance['label'], ['Exited', 'Selling'], true)) {
                    $stocks[$position->stock_key]['selling']++;
                }
            }

            $stocks = array_filter($stocks, fn (array $stock): bool => $side === 'selling' ? $stock['selling'] > 0 : $stock['buying'] > 0);
            $industry = $this->restOfIndustry($monthValues, $category, $includePassive, $amcs, array_keys($stocks));

            foreach ($stocks as $key => &$stock) {
                $stock['flow_value_cr'] = round($stock['flow_value_cr'], 2);
                $stock['industry'] = $industry[$key] ?? ['buyers' => 0, 'sellers' => 0, 'flow_value_cr' => 0.0];
                $stock['divergent'] = $side === 'selling'
                    ? $stock['industry']['buyers'] > $stock['industry']['sellers']
                    : $stock['industry']['sellers'] > $stock['industry']['buyers'];
            }
            unset($stock);

            usort($stocks, fn (array $a, array $b): int => $side === 'selling'
                ? [$b['selling'] - $b['buying'], $a['flow_value_cr']] <=> [$a['selling'] - $a['buying'], $b['flow_value_cr']]
                : [$b['buying'] - $b['selling'], $b['flow_value_cr']] <=> [$a['buying'] - $a['selling'], $a['flow_value_cr']]);

            return [
                'houses' => $amcs,
                'months' => $months->pluck('label')->reverse()->values()->all(),
                'rows' => $this->withStockDetails(array_slice($stocks, 0, 150)),
            ];
        });
    }

    /**
     * Stocks that far more schemes bought (or sold) this month than is normal, judged against other
     * stocks this month and against the stock's own earlier months.
     *
     * @return array{rows: array<int, array<string, mixed>>, typical_buyers: float}
     */
    public function unusual(string $month, ?string $category, bool $includePassive, string $side, bool $includeListings = false): array
    {
        return $this->remember('unusual', [$month, $category, $includePassive, $side, $includeListings], function () use ($month, $category, $includePassive, $side, $includeListings): array {
            $current = $this->stockTotals([$month], $category, $includePassive)->keyBy('stock_key');
            $earlierMonths = $this->months()->pluck('value')->filter(fn (string $value): bool => $value < $month)->values()->all();
            $history = [];
            if ($earlierMonths !== []) {
                foreach ($this->stockTotals($earlierMonths, $category, $includePassive, true) as $row) {
                    $history[$row->stock_key]['buyers'][] = (int) $row->buyers;
                    $history[$row->stock_key]['sellers'][] = (int) $row->sellers;
                }
            }

            // Compare only stocks with a real following, so one fund's trade cannot look "unusual".
            // A stock no fund held last month is an IPO or new listing: allotments, not a change of view.
            $followed = $current->filter(fn (object $row): bool => $includeListings
                ? (int) $row->holders_before + (int) $row->opened >= 3
                : (int) $row->holders_before >= 3);
            // Net share of holders on one side: 40 buyers mean little for a stock 250 schemes hold.
            $netShare = fn (object $row): float => ((int) $row->buyers - (int) $row->sellers) / max(1, (int) $row->holders_before + (int) $row->opened);
            [$centre, $spread] = $this->robustCentreAndSpread($followed->map($netShare)->values()->all());

            $rows = [];
            foreach ($followed as $key => $row) {
                $buyers = (int) $row->buyers;
                $sellers = (int) $row->sellers;
                $holders = max(1, (int) $row->holders_before + (int) $row->opened);
                $changePct = $this->changePct($row);
                $zScore = $spread > 0 ? ($netShare($row) - $centre) / $spread : 0.0;
                $usualBuyers = isset($history[$key]) ? array_sum($history[$key]['buyers']) / count($history[$key]['buyers']) : null;
                $usualSellers = isset($history[$key]) ? array_sum($history[$key]['sellers']) / count($history[$key]['sellers']) : null;

                $selling = $side === 'selling';
                $active = $selling ? $sellers : $buyers;
                $usual = $selling ? $usualSellers : $usualBuyers;
                $surge = $usual === null ? null : $active / max(1.0, $usual);
                $directionalZ = $selling ? -$zScore : $zScore;
                // The funds' combined shares must really have moved the same way, not just many tiny trades.
                $sharesMoved = $changePct !== null && ($selling ? $changePct <= -2 : $changePct >= 2);

                $reasons = [];
                if ($sharesMoved && $directionalZ >= 3 && $active >= 5) {
                    $reasons[] = sprintf(
                        '%d%% of its holders were net %s, against %d%% for a typical stock',
                        (int) round(abs($active - ($selling ? $buyers : $sellers)) / $holders * 100),
                        $selling ? 'sellers' : 'buyers',
                        (int) round(abs($centre) * 100)
                    );
                }
                if ($sharesMoved && $surge !== null && $surge >= 3 && $active >= 5) {
                    $reasons[] = sprintf('%d schemes %s it, against about %s a month before', $active, $selling ? 'sold' : 'bought', number_format((float) $usual, 1));
                }
                if ($reasons === []) {
                    continue;
                }

                $rows[] = [
                    'stock_key' => $key,
                    'stock_name' => $row->stock_name,
                    'stock_id' => $row->stock_id ? (int) $row->stock_id : null,
                    'buyers' => $buyers,
                    'sellers' => $sellers,
                    'opened' => (int) $row->opened,
                    'exited' => (int) $row->exited,
                    'usual' => $usual === null ? null : round($usual, 1),
                    'change_pct' => $this->changePct($row),
                    'flow_value_cr' => round((float) $row->flow_value_cr, 2),
                    'score' => round(max($directionalZ, $surge ?? 0), 1),
                    'is_listing' => (int) $row->holders_before === 0,
                    'reasons' => $reasons,
                ];
            }

            usort($rows, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

            return ['rows' => $this->withStockDetails(array_slice($rows, 0, 100)), 'typical_buyers' => round($centre, 1)];
        });
    }

    /**
     * Stocks many schemes bought for the first time (or sold out of completely) this month, with the
     * fund houses behind the move.
     *
     * @return array{rows: array<int, array<string, mixed>>}
     */
    public function entriesAndExits(string $month, ?string $category, bool $includePassive, string $side, bool $includeListings = false): array
    {
        return $this->remember('entries', [$month, $category, $includePassive, $side, $includeListings], function () use ($month, $category, $includePassive, $side, $includeListings): array {
            $action = $side === 'exit' ? 'exit' : 'new';
            $moves = $this->scope([$month], $category, $includePassive)
                ->where('action', $action)
                ->select('stock_key', 'stock_name', 'stock_id', 'amc', 'scheme_name', 'flow_value_cr')
                ->get();

            $stocks = [];
            foreach ($moves as $move) {
                $stocks[$move->stock_key] ??= [
                    'stock_key' => $move->stock_key,
                    'stock_name' => $move->stock_name,
                    'stock_id' => $move->stock_id ? (int) $move->stock_id : null,
                    'schemes' => 0,
                    'houses' => [],
                    'flow_value_cr' => 0.0,
                ];
                $stocks[$move->stock_key]['schemes']++;
                $stocks[$move->stock_key]['houses'][(string) $move->amc] = true;
                $stocks[$move->stock_key]['flow_value_cr'] += (float) $move->flow_value_cr;
            }

            $holders = $this->stockTotals([$month], $category, $includePassive)->keyBy('stock_key');
            foreach ($stocks as $key => &$stock) {
                $stock['houses'] = array_keys($stock['houses']);
                $stock['flow_value_cr'] = round($stock['flow_value_cr'], 2);
                $stock['holders_now'] = (int) ($holders[$key]->holders_now ?? 0);
                $stock['is_listing'] = $side !== 'exit' && (int) ($holders[$key]->holders_before ?? 0) === 0;
            }
            unset($stock);

            if (! $includeListings) {
                $stocks = array_filter($stocks, fn (array $stock): bool => ! $stock['is_listing']);
            }

            usort($stocks, fn (array $a, array $b): int => [count($b['houses']), $b['schemes'], abs($b['flow_value_cr'])] <=> [count($a['houses']), $a['schemes'], abs($a['flow_value_cr'])]);

            return ['rows' => $this->withStockDetails(array_slice($stocks, 0, 100))];
        });
    }

    /**
     * Stocks that funds kept adding to (or cutting) month after month, up to the latest month.
     *
     * @return array{rows: array<int, array<string, mixed>>, months: int}
     */
    public function streaks(?string $category, bool $includePassive, string $side): array
    {
        return $this->remember('streaks', [$category, $includePassive, $side], function () use ($category, $includePassive, $side): array {
            $months = $this->months();
            $perMonth = [];
            foreach ($months as $month) {
                foreach ($this->stockTotals([$month['value']], $category, $includePassive) as $row) {
                    $perMonth[$row->stock_key][$month['value']] = $row;
                }
            }

            $rows = [];
            foreach ($perMonth as $key => $monthsForStock) {
                $streak = 0;
                $growth = 1.0;
                $latest = null;
                foreach ($months as $month) {
                    $row = $monthsForStock[$month['value']] ?? null;
                    $changePct = $row === null ? null : $this->changePct($row);
                    $continues = $row !== null && $changePct !== null && ((int) $row->holders_before >= 3) && ($side === 'down'
                        ? $changePct <= -FundFlowBuilder::HOLD_THRESHOLD_PCT && $row->sellers > $row->buyers
                        : $changePct >= FundFlowBuilder::HOLD_THRESHOLD_PCT && $row->buyers > $row->sellers);
                    if (! $continues) {
                        break;
                    }
                    $latest ??= $row;
                    $streak++;
                    $growth *= 1 + $changePct / 100;
                }

                if ($streak >= 2) {
                    $rows[] = [
                        'stock_key' => $key,
                        'stock_name' => $latest->stock_name,
                        'stock_id' => $latest->stock_id ? (int) $latest->stock_id : null,
                        'streak' => $streak,
                        'cumulative_pct' => round(($growth - 1) * 100, 1),
                        'buyers' => (int) $latest->buyers,
                        'sellers' => (int) $latest->sellers,
                        'holders_now' => (int) $latest->holders_now,
                        'flow_value_cr' => round((float) $latest->flow_value_cr, 2),
                    ];
                }
            }

            usort($rows, fn (array $a, array $b): int => $side === 'down'
                ? [$b['streak'], $a['cumulative_pct']] <=> [$a['streak'], $b['cumulative_pct']]
                : [$b['streak'], $b['cumulative_pct']] <=> [$a['streak'], $a['cumulative_pct']]);

            return ['rows' => $this->withStockDetails(array_slice($rows, 0, 150)), 'months' => $months->count()];
        });
    }

    /**
     * How many schemes hold each stock now compared with a few months ago. A rising holder count from
     * a small base often comes before wider institutional interest.
     *
     * @return array{rows: array<int, array<string, mixed>>, from: string, to: string}
     */
    public function breadth(int $periods, ?string $category, bool $includePassive, string $side, bool $includeListings = false): array
    {
        $months = $this->months()->take(max(1, $periods));
        if ($months->isEmpty()) {
            return ['rows' => [], 'from' => '', 'to' => ''];
        }

        return $this->remember('breadth', [$periods, $category, $includePassive, $side, $includeListings], function () use ($months, $category, $includePassive, $side, $includeListings): array {
            $first = $months->last();
            $last = $months->first();

            $then = $this->stockTotals([$first['value']], $category, $includePassive)->keyBy('stock_key');
            $now = $this->stockTotals([$last['value']], $category, $includePassive)->keyBy('stock_key');

            $rows = [];
            foreach ($now->keys()->merge($then->keys())->unique() as $key) {
                $before = (int) ($then[$key]->holders_before ?? 0);
                $after = (int) ($now[$key]->holders_now ?? 0);
                if ($before === $after || max($before, $after) < 3 || ($before === 0 && ! $includeListings)) {
                    continue;
                }
                $source = $now[$key] ?? $then[$key];
                $rows[] = [
                    'stock_key' => $key,
                    'stock_name' => $source->stock_name,
                    'stock_id' => $source->stock_id ? (int) $source->stock_id : null,
                    'holders_then' => $before,
                    'holders_now' => $after,
                    'change' => $after - $before,
                    'change_pct' => $before > 0 ? round(($after - $before) / $before * 100, 1) : null,
                    'held_value_cr' => round((float) ($now[$key]->held_value_cr ?? 0), 2),
                    'is_listing' => $before === 0,
                ];
            }

            $rows = array_values(array_filter($rows, fn (array $row): bool => $side === 'falling' ? $row['change'] < 0 : $row['change'] > 0));
            usort($rows, fn (array $a, array $b): int => $side === 'falling'
                ? [$a['change'], $b['holders_then']] <=> [$b['change'], $a['holders_then']]
                : [$b['change'], $a['holders_then']] <=> [$a['change'], $b['holders_then']]);

            return [
                'rows' => $this->withStockDetails(array_slice($rows, 0, 150)),
                'from' => $first['label'],
                'to' => $last['label'],
            ];
        });
    }

    /**
     * Where fund money is moving between sectors: net buying per sector month by month, how strong
     * that is relative to what funds already hold there, the change in the sector's share of fund
     * portfolios, and how widely the move is shared across stocks, fund houses and schemes.
     *
     * @param  array<int, string>  $amcs  only these fund houses (empty for all)
     * @return array{months: array<int, string>, rows: array<int, array<string, mixed>>, total_value_cr: float}
     */
    public function sectorShifts(int $periods, ?string $category, bool $includePassive, array $amcs, string $side): array
    {
        $months = $this->months()->take(max(1, $periods))->reverse()->values();
        if ($months->isEmpty()) {
            return ['months' => [], 'rows' => [], 'total_value_cr' => 0.0];
        }
        $amcs = array_values(array_slice(array_unique($amcs), 0, self::MAX_BASKET_HOUSES));

        return $this->remember('sectors', [$periods, $category, $includePassive, $amcs, $side], function () use ($months, $category, $includePassive, $amcs, $side): array {
            $monthValues = $months->pluck('value')->all();
            $first = $months->first()['value'];
            $last = $months->last()['value'];
            // Grouped on the raw column (strict SQL modes reject grouping on an expression); blanks become "Unclassified" below.
            $sector = 'stocks.sector';
            $name = fn (?string $value): string => filled($value) ? (string) $value : 'Unclassified';
            $base = fn (): Builder => $this->sectorScope($monthValues, $category, $includePassive, $amcs);

            $monthly = $base()
                ->selectRaw("{$sector} AS sector, mutual_fund_flows.holding_month AS month")
                ->selectRaw('SUM(mutual_fund_flows.flow_value_cr) AS flow, SUM(mutual_fund_flows.value_cr) AS value')
                ->selectRaw("SUM(CASE WHEN mutual_fund_flows.action IN ('new','add') THEN 1 ELSE 0 END) AS buyers")
                ->selectRaw("SUM(CASE WHEN mutual_fund_flows.action IN ('trim','exit') THEN 1 ELSE 0 END) AS sellers")
                ->groupByRaw("{$sector}, mutual_fund_flows.holding_month")
                ->get()
                ->each(fn (object $row) => $row->sector = $name($row->sector));
            $byStock = $base()
                ->selectRaw("{$sector} AS sector, mutual_fund_flows.stock_key, SUM(mutual_fund_flows.flow_value_cr) AS flow")
                ->groupByRaw("{$sector}, mutual_fund_flows.stock_key")
                ->get()
                ->each(fn (object $row) => $row->sector = $name($row->sector));
            $byHouse = $base()
                ->selectRaw("{$sector} AS sector, mutual_fund_flows.amc, SUM(mutual_fund_flows.flow_value_cr) AS flow")
                ->groupByRaw("{$sector}, mutual_fund_flows.amc")
                ->get()
                ->each(fn (object $row) => $row->sector = $name($row->sector));

            $totals = ['start' => 0.0, 'end' => 0.0];
            $sectors = [];
            foreach ($monthly as $row) {
                $entry = &$sectors[$row->sector];
                $entry ??= ['flows' => [], 'value_start' => 0.0, 'value_end' => 0.0, 'buyers' => 0, 'sellers' => 0];
                $entry['flows'][(string) $row->month] = ($entry['flows'][(string) $row->month] ?? 0.0) + (float) $row->flow;
                $entry['buyers'] += (int) $row->buyers;
                $entry['sellers'] += (int) $row->sellers;
                if ((string) $row->month === (string) $first) {
                    // Holdings before the window's first month: this month's value minus what was bought in it.
                    $entry['value_start'] += (float) $row->value - (float) $row->flow;
                    $totals['start'] += (float) $row->value - (float) $row->flow;
                }
                if ((string) $row->month === (string) $last) {
                    $entry['value_end'] += (float) $row->value;
                    $totals['end'] += (float) $row->value;
                }
                unset($entry);
            }

            $count = fn (Collection $rows, string $name, bool $positive): int => $rows->where('sector', $name)->filter(fn (object $row): bool => $positive ? (float) $row->flow > 0.005 : (float) $row->flow < -0.005)->count();

            $rows = [];
            foreach ($sectors as $sectorName => $entry) {
                $series = array_map(fn (string $month): float => round($entry['flows'][$month] ?? 0.0, 2), $monthValues);
                $net = array_sum($series);
                $shareStart = $totals['start'] > 0 ? $entry['value_start'] / $totals['start'] * 100 : 0.0;
                $shareEnd = $totals['end'] > 0 ? $entry['value_end'] / $totals['end'] * 100 : 0.0;

                $rows[] = [
                    'sector' => $sectorName,
                    'series' => $series,
                    'net_flow_cr' => round($net, 2),
                    'intensity_pct' => $entry['value_start'] > 0 ? round($net / $entry['value_start'] * 100, 1) : null,
                    'share_start' => round($shareStart, 2),
                    'share_end' => round($shareEnd, 2),
                    'share_change' => round($shareEnd - $shareStart, 2),
                    'held_value_cr' => round($entry['value_end'], 0),
                    'stocks_bought' => $count($byStock, $sectorName, true),
                    'stocks_sold' => $count($byStock, $sectorName, false),
                    'houses_buying' => $count($byHouse, $sectorName, true),
                    'houses_selling' => $count($byHouse, $sectorName, false),
                    'schemes_buying' => $entry['buyers'],
                    'schemes_selling' => $entry['sellers'],
                    'signal' => $this->rotationSignal($series, $entry['value_start']),
                ];
            }

            // Biggest money moves first (in or out); "Unclassified" always last.
            usort($rows, fn (array $a, array $b): int => $side === 'out'
                ? [$a['sector'] === 'Unclassified', $a['net_flow_cr']] <=> [$b['sector'] === 'Unclassified', $b['net_flow_cr']]
                : [$a['sector'] === 'Unclassified', -$a['net_flow_cr']] <=> [$b['sector'] === 'Unclassified', -$b['net_flow_cr']]);

            return [
                'months' => $months->pluck('label')->all(),
                'rows' => $rows,
                'total_value_cr' => round($totals['end'], 0),
            ];
        });
    }

    /**
     * The stocks behind one sector's flows (the detail when a sector is clicked).
     *
     * @param  array<int, string>  $amcs
     * @return array<int, array<string, mixed>>
     */
    public function sectorStocks(string $sector, int $periods, ?string $category, bool $includePassive, array $amcs): array
    {
        $months = $this->months()->take(max(1, $periods))->pluck('value')->all();
        $amcs = array_values(array_slice(array_unique($amcs), 0, self::MAX_BASKET_HOUSES));
        $last = $months[0] ?? null;

        $rows = $this->sectorScope($months, $category, $includePassive, $amcs)
            ->when($sector === 'Unclassified', fn (Builder $query) => $query->where(fn (Builder $blank) => $blank->whereNull('stocks.sector')->orWhere('stocks.sector', '')), fn (Builder $query) => $query->where('stocks.sector', $sector))
            ->select('mutual_fund_flows.stock_key')
            ->selectRaw('MAX(mutual_fund_flows.stock_name) AS stock_name, MAX(mutual_fund_flows.stock_id) AS stock_id')
            ->selectRaw('SUM(mutual_fund_flows.flow_value_cr) AS flow_value_cr')
            ->selectRaw("SUM(CASE WHEN mutual_fund_flows.action IN ('new','add') THEN 1 ELSE 0 END) AS buyers")
            ->selectRaw("SUM(CASE WHEN mutual_fund_flows.action IN ('trim','exit') THEN 1 ELSE 0 END) AS sellers")
            ->selectRaw("SUM(CASE WHEN mutual_fund_flows.action = 'new' THEN 1 ELSE 0 END) AS opened")
            ->selectRaw("SUM(CASE WHEN mutual_fund_flows.action = 'exit' THEN 1 ELSE 0 END) AS exited")
            ->selectRaw('SUM(CASE WHEN mutual_fund_flows.holding_month = ? THEN mutual_fund_flows.value_cr ELSE 0 END) AS held_value_cr', [$last])
            ->groupBy('mutual_fund_flows.stock_key')
            ->get()
            ->map(fn (object $row): array => [
                'stock_key' => $row->stock_key,
                'stock_name' => $row->stock_name,
                'stock_id' => $row->stock_id ? (int) $row->stock_id : null,
                'flow_value_cr' => round((float) $row->flow_value_cr, 2),
                'buyers' => (int) $row->buyers,
                'sellers' => (int) $row->sellers,
                'opened' => (int) $row->opened,
                'exited' => (int) $row->exited,
                'held_value_cr' => round((float) $row->held_value_cr, 2),
            ])
            ->filter(fn (array $row): bool => $row['buyers'] + $row['sellers'] > 0)
            ->sortByDesc(fn (array $row): float => abs($row['flow_value_cr']))
            ->values()
            ->all();

        return $this->withStockDetails($rows);
    }

    /**
     * In plain words, what the month-by-month net flows of a sector add up to.
     *
     * @param  array<int, float>  $series  oldest month first
     */
    private function rotationSignal(array $series, float $startValue): string
    {
        // Ignore flows too small to matter for the sector's size (under 0.25% of its holdings).
        $floor = max(1.0, $startValue * 0.0025);
        $signs = array_map(fn (float $flow): int => $flow > $floor ? 1 : ($flow < -$floor ? -1 : 0), $series);
        $latest = end($signs);
        $earlier = array_slice($signs, 0, -1);
        $earlierNet = array_sum(array_slice($series, 0, -1));

        return match (true) {
            count($series) > 1 && $latest === 1 && $earlierNet < -$floor => 'Rotating in',
            count($series) > 1 && $latest === -1 && $earlierNet > $floor => 'Rotating out',
            ! in_array(0, $signs, true) && ! in_array(-1, $signs, true) => 'Steady buying',
            ! in_array(0, $signs, true) && ! in_array(1, $signs, true) => 'Steady selling',
            $latest === 1 && $earlier !== [] && end($series) > max(array_slice($series, 0, -1)) => 'Buying picking up',
            $latest === -1 && $earlier !== [] && end($series) < min(array_slice($series, 0, -1)) => 'Selling picking up',
            default => 'Mixed',
        };
    }

    /**
     * Flows joined to their stock's sector.
     *
     * @param  array<int, string>  $months
     * @param  array<int, string>  $amcs
     */
    private function sectorScope(array $months, ?string $category, bool $includePassive, array $amcs): Builder
    {
        return DB::table('mutual_fund_flows')
            ->leftJoin('stocks', 'stocks.id', '=', 'mutual_fund_flows.stock_id')
            ->whereIn('mutual_fund_flows.holding_month', $months)
            ->where('mutual_fund_flows.action', '!=', 'launch')
            ->when(! $includePassive, fn (Builder $query) => $query->where('mutual_fund_flows.is_passive', false))
            ->when($category !== null, fn (Builder $query) => $query->where('mutual_fund_flows.category', $category))
            ->when($amcs !== [], fn (Builder $query) => $query->whereIn('mutual_fund_flows.amc', $amcs));
    }

    /**
     * Scheme by scheme, what each fund did with one stock between two months (the detail behind
     * every count on the page).
     *
     * @param  array<int, string>  $amcs  limit to these fund houses (the basket); empty for all
     * @param  bool  $excludeAmcs  show every fund house except $amcs instead ("other fund houses")
     * @return array{stock_name: string, stock_id: int|null, schemes: array<int, array<string, mixed>>}
     */
    public function schemesFor(string $stockKey, string $fromMonth, string $toMonth, ?string $category, bool $includePassive, array $amcs = [], bool $excludeAmcs = false): array
    {
        $months = $this->months()
            ->filter(fn (array $month): bool => $month['date'] >= $fromMonth && $month['date'] <= $toMonth)
            ->pluck('value')
            ->all();
        $first = $this->months()->firstWhere('date', $fromMonth)['value'] ?? null;
        $last = $this->months()->firstWhere('date', $toMonth)['value'] ?? null;
        if ($months === [] || $first === null || $last === null) {
            return ['stock_name' => '', 'stock_id' => null, 'schemes' => []];
        }

        $rows = $this->scope($months, $category, $includePassive)
            ->where('stock_key', $stockKey)
            ->when($amcs !== [] && ! $excludeAmcs, fn (Builder $query) => $query->whereIn('amc', $amcs))
            ->when($amcs !== [] && $excludeAmcs, fn (Builder $query) => $query->where(fn (Builder $others) => $others->whereNotIn('amc', $amcs)->orWhereNull('amc')))
            ->select('scheme_name')
            ->selectRaw('MAX(amc) AS amc, MAX(category) AS category, MAX(stock_name) AS stock_name, MAX(stock_id) AS stock_id')
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN previous_shares * split_factor ELSE 0 END) AS start_shares', [$first])
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN shares ELSE 0 END) AS end_shares', [$last])
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN previous_weight_pct ELSE 0 END) AS start_weight', [$first])
            ->selectRaw('SUM(CASE WHEN holding_month = ? THEN weight_pct ELSE 0 END) AS end_weight', [$last])
            ->selectRaw('SUM(share_change) AS share_change, SUM(flow_value_cr) AS flow_value_cr')
            ->groupBy('scheme_name')
            ->get();

        $schemes = [];
        foreach ($rows as $row) {
            $stance = $this->stance((float) $row->start_shares, (float) $row->end_shares, (float) $row->share_change);
            if ($stance === null) {
                continue;
            }
            $schemes[] = [
                'scheme' => $row->scheme_name,
                'amc' => $row->amc,
                'category' => $row->category,
                'stance' => $stance['label'],
                'change_pct' => $stance['change_pct'],
                'start_shares' => (int) round((float) $row->start_shares),
                'end_shares' => (int) $row->end_shares,
                'start_weight' => round((float) $row->start_weight, 2),
                'end_weight' => round((float) $row->end_weight, 2),
                'flow_value_cr' => round((float) $row->flow_value_cr, 2),
            ];
        }

        usort($schemes, fn (array $a, array $b): int => abs($b['flow_value_cr']) <=> abs($a['flow_value_cr']));

        return [
            'stock_name' => (string) ($rows->first()->stock_name ?? ''),
            'stock_id' => ($rows->first()->stock_id ?? null) ? (int) $rows->first()->stock_id : null,
            'schemes' => $schemes,
        ];
    }

    /**
     * @param  array<int, string>  $months
     */
    private function scope(array $months, ?string $category, bool $includePassive): Builder
    {
        return DB::table('mutual_fund_flows')
            ->whereIn('holding_month', $months)
            ->where('action', '!=', 'launch')
            ->when(! $includePassive, fn (Builder $query) => $query->where('is_passive', false))
            ->when($category !== null, fn (Builder $query) => $query->where('category', $category));
    }

    /**
     * Per-stock totals for the given months (per stock and month when $perMonth is true).
     *
     * @param  array<int, string>  $months
     * @return Collection<int, object>
     */
    private function stockTotals(array $months, ?string $category, bool $includePassive, bool $perMonth = false): Collection
    {
        $buying = "'".implode("','", self::BUYING)."'";
        $selling = "'".implode("','", self::SELLING)."'";

        return $this->scope($months, $category, $includePassive)
            ->select('stock_key')
            ->when($perMonth, fn (Builder $query) => $query->addSelect('holding_month')->groupBy('holding_month'))
            ->selectRaw('MAX(stock_name) AS stock_name, MAX(stock_id) AS stock_id')
            ->selectRaw("SUM(CASE WHEN action IN ({$buying}) THEN 1 ELSE 0 END) AS buyers")
            ->selectRaw("SUM(CASE WHEN action IN ({$selling}) THEN 1 ELSE 0 END) AS sellers")
            ->selectRaw("SUM(CASE WHEN action = 'new' THEN 1 ELSE 0 END) AS opened")
            ->selectRaw("SUM(CASE WHEN action = 'exit' THEN 1 ELSE 0 END) AS exited")
            ->selectRaw('SUM(CASE WHEN previous_shares > 0 THEN 1 ELSE 0 END) AS holders_before')
            ->selectRaw('SUM(CASE WHEN shares > 0 THEN 1 ELSE 0 END) AS holders_now')
            ->selectRaw('SUM(previous_shares * split_factor) AS previous_shares, SUM(share_change) AS share_change')
            ->selectRaw('SUM(flow_value_cr) AS flow_value_cr, SUM(value_cr) AS held_value_cr')
            ->groupBy('stock_key')
            ->get();
    }

    private function changePct(object $row): ?float
    {
        return (float) $row->previous_shares > 0 ? round((float) $row->share_change / (float) $row->previous_shares * 100, 1) : null;
    }

    /**
     * @return array{label: string, change_pct: float|null}|null
     */
    private function stance(float $start, float $end, float $change): ?array
    {
        return match (true) {
            $start <= 0 && $end > 0 => ['label' => 'New', 'change_pct' => null],
            $start > 0 && $end <= 0 => ['label' => 'Exited', 'change_pct' => -100.0],
            $start <= 0 => null,
            $change / $start * 100 >= FundFlowBuilder::HOLD_THRESHOLD_PCT => ['label' => 'Buying', 'change_pct' => round($change / $start * 100, 1)],
            $change / $start * 100 <= -FundFlowBuilder::HOLD_THRESHOLD_PCT => ['label' => 'Selling', 'change_pct' => round($change / $start * 100, 1)],
            default => ['label' => 'Holding', 'change_pct' => round($change / $start * 100, 1)],
        };
    }

    /**
     * Buyers, sellers and rupee flow from every fund house outside the basket, for the same stocks.
     *
     * @param  array<int, string>  $months
     * @param  array<int, string>  $amcs
     * @param  array<int, string>  $stockKeys
     * @return array<string, array{buyers: int, sellers: int, flow_value_cr: float}>
     */
    private function restOfIndustry(array $months, ?string $category, bool $includePassive, array $amcs, array $stockKeys): array
    {
        $result = [];
        foreach (array_chunk($stockKeys, 500) as $chunk) {
            $rows = $this->scope($months, $category, $includePassive)
                ->where(fn (Builder $query) => $query->whereNotIn('amc', $amcs)->orWhereNull('amc'))
                ->whereIn('stock_key', $chunk)
                ->select('stock_key')
                ->selectRaw("SUM(CASE WHEN action IN ('new','add') THEN 1 ELSE 0 END) AS buyers")
                ->selectRaw("SUM(CASE WHEN action IN ('trim','exit') THEN 1 ELSE 0 END) AS sellers")
                ->selectRaw('SUM(flow_value_cr) AS flow_value_cr')
                ->groupBy('stock_key')
                ->get();
            foreach ($rows as $row) {
                $result[$row->stock_key] = ['buyers' => (int) $row->buyers, 'sellers' => (int) $row->sellers, 'flow_value_cr' => round((float) $row->flow_value_cr, 2)];
            }
        }

        return $result;
    }

    /**
     * Median and a robust spread (scaled median absolute deviation), falling back to the standard
     * deviation when most values are identical.
     *
     * @param  array<int, int|float>  $values
     * @return array{0: float, 1: float}
     */
    private function robustCentreAndSpread(array $values): array
    {
        if ($values === []) {
            return [0.0, 0.0];
        }

        $median = $this->median($values);
        $spread = 1.4826 * $this->median(array_map(fn ($value): float => abs($value - $median), $values));
        if ($spread <= 0) {
            $mean = array_sum($values) / count($values);
            $spread = sqrt(array_sum(array_map(fn ($value): float => ($value - $mean) ** 2, $values)) / count($values));
        }

        return [$median, $spread];
    }

    /**
     * @param  array<int, int|float>  $values
     */
    private function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * Adds symbol, sector and market cap for stocks linked to the stock directory.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function withStockDetails(array $rows): array
    {
        $stocks = Stock::query()
            ->whereIn('id', array_filter(array_column($rows, 'stock_id')))
            ->get(['id', 'symbol', 'sector', 'market_cap_cr'])
            ->keyBy('id');

        return array_map(function (array $row) use ($stocks): array {
            $stock = $row['stock_id'] ? $stocks->get($row['stock_id']) : null;

            return $row + [
                'symbol' => $stock?->symbol,
                'sector' => $stock?->sector,
                'market_cap_cr' => $stock?->market_cap_cr !== null ? (float) $stock->market_cap_cr : null,
            ];
        }, array_values($rows));
    }

    /**
     * Cache a result until the next flow rebuild (or a few hours). Results are plain arrays because
     * the cache store does not restore objects.
     *
     * @param  array<int, mixed>  $arguments
     */
    private function remember(string $name, array $arguments, Closure $compute): mixed
    {
        $version = Cache::get(FundFlowBuilder::CACHE_VERSION_KEY, 1);

        return Cache::remember("mutual-funds.signals.v{$version}.{$name}.".md5(json_encode($arguments)), self::CACHE_TTL_SECONDS, $compute);
    }
}
