<?php

namespace App\Services\Insights;

use App\Models\Portfolio;
use App\Models\Stock;
use App\Services\FundFlows\FundFlowSignals;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The detailed half of a stock's 360° report: position health, risk and price levels, month-by-
 * month fund flows (in shares), sector context and a factual watch list. Everything is computed
 * from data the app already stores; nothing here is a recommendation to buy or sell.
 */
class StockDeepDive
{
    /** Share of a day's volume one can sell without moving the price much (a common rule of thumb). */
    private const PARTICIPATION = 0.10;

    public function __construct(private readonly FundFlowSignals $signals) {}

    /**
     * @param  array<string, mixed>|null  $position  the user's row from PortfolioService::analyze()
     * @param  array<int, array<string, mixed>>  $positions  every row of that portfolio
     * @return array<string, mixed>
     */
    public function build(Stock $stock, ?array $position = null, ?Portfolio $portfolio = null, array $positions = []): array
    {
        $bars = DB::table('ohlcv_bars')
            ->where('stock_id', $stock->id)
            ->whereNotNull('close')
            ->orderByDesc('bar_date')
            ->limit(250)
            ->get(['bar_date', 'high', 'low', 'close', 'volume'])
            ->reverse()
            ->values();

        $risk = $this->risk($stock, $bars);
        $flows = $this->flows($stock);
        $sector = $this->sector($stock, $positions);
        $holding = $position !== null && $portfolio !== null ? $this->position($stock, $position, $portfolio, $positions, $risk) : null;

        return [
            'risk' => $risk,
            'flows' => $flows,
            'sector' => $sector,
            'position' => $holding,
            'watch' => $this->watchList($risk, $flows, $sector, $holding),
        ];
    }

    /**
     * @param  Collection<int, object>  $bars
     * @return array<string, mixed>
     */
    private function risk(Stock $stock, Collection $bars): array
    {
        if ($bars->count() < 10) {
            return ['available' => false, 'reason' => 'Not enough price history yet (needs at least 10 sessions).'];
        }

        $closes = $bars->map(fn (object $bar): float => (float) $bar->close)->all();
        $count = count($closes);
        $last = $closes[$count - 1];
        $returns = [];
        for ($i = 1; $i < $count; $i++) {
            if ($closes[$i - 1] > 0) {
                $returns[] = $closes[$i] / $closes[$i - 1] - 1;
            }
        }
        $mean = array_sum($returns) / max(1, count($returns));
        $dailyVol = sqrt(array_sum(array_map(fn (float $r): float => ($r - $mean) ** 2, $returns)) / max(1, count($returns) - 1));

        // Largest fall from a peak within the window, and how far the price is below its peak now.
        $peak = $closes[0];
        $maxDrawdown = 0.0;
        foreach ($closes as $close) {
            $peak = max($peak, $close);
            $maxDrawdown = min($maxDrawdown, $close / $peak - 1);
        }

        // Average true range over 14 sessions: the typical size of one day's move.
        $trueRanges = [];
        for ($i = max(1, $count - 14); $i < $count; $i++) {
            $bar = $bars[$i];
            $previousClose = $closes[$i - 1];
            $high = (float) ($bar->high ?: $bar->close);
            $low = (float) ($bar->low ?: $bar->close);
            $trueRanges[] = max($high - $low, abs($high - $previousClose), abs($low - $previousClose));
        }
        $atr = array_sum($trueRanges) / max(1, count($trueRanges));

        $range = function (int $sessions) use ($bars): array {
            $window = $bars->slice(-$sessions);

            return [
                'high' => (float) $window->max(fn (object $bar): float => (float) ($bar->high ?: $bar->close)),
                'low' => (float) $window->min(fn (object $bar): float => (float) ($bar->low ?: $bar->close)),
            ];
        };
        $recent = $bars->slice(-20);
        $avgVolume = (float) $recent->avg(fn (object $bar): float => (float) $bar->volume);
        $avgTurnoverCr = (float) $recent->avg(fn (object $bar): float => (float) $bar->volume * (float) $bar->close) / 10_000_000;
        $upDays = count(array_filter(array_slice($returns, -20), fn (float $r): bool => $r > 0));
        $range20 = $range(min(20, $count));
        $rangeAll = $range($count);

        $highList = DB::table('daily_52w_highs')->where('stock_id', $stock->id)->where('trade_date', '>=', now()->subDays(90)->toDateString());
        $volumeList = DB::table('daily_volume_gainers')->where('stock_id', $stock->id)->where('trade_date', '>=', now()->subDays(90)->toDateString());
        $latestHigh = (clone $highList)->orderByDesc('trade_date')->first(['trade_date', 'consecutive_days']);

        return [
            'available' => true,
            'sessions' => $count,
            'from' => substr((string) $bars->first()->bar_date, 0, 10),
            'last_close' => $last,
            'volatility_daily_pct' => round($dailyVol * 100, 2),
            'volatility_annual_pct' => round($dailyVol * sqrt(250) * 100, 1),
            'max_drawdown_pct' => round($maxDrawdown * 100, 1),
            'below_peak_pct' => round(($last / max($closes) - 1) * 100, 1),
            'atr' => round($atr, 2),
            'atr_pct' => $last > 0 ? round($atr / $last * 100, 2) : null,
            'range_20' => $range20,
            'range_all' => $rangeAll,
            'position_in_range_pct' => $rangeAll['high'] > $rangeAll['low'] ? round(($last - $rangeAll['low']) / ($rangeAll['high'] - $rangeAll['low']) * 100) : null,
            'up_days_20' => $upDays,
            'avg_volume' => (int) round($avgVolume),
            'avg_turnover_cr' => round($avgTurnoverCr, 2),
            'high_list_days_90' => (clone $highList)->count(),
            'high_list_latest' => $latestHigh ? ['date' => substr((string) $latestHigh->trade_date, 0, 10), 'streak' => (int) $latestHigh->consecutive_days] : null,
            'volume_spurts_90' => (clone $volumeList)->count(),
        ];
    }

    /**
     * Month-by-month fund activity in shares (active funds only), and the schemes behind the latest month.
     *
     * @return array<string, mixed>
     */
    private function flows(Stock $stock): array
    {
        $months = DB::table('mutual_fund_flows')
            ->where('stock_id', $stock->id)
            ->where('is_passive', false)
            ->where('action', '!=', 'launch')
            ->select('holding_month')
            ->selectRaw("SUM(CASE WHEN action IN ('new','add') THEN 1 ELSE 0 END) AS buyers")
            ->selectRaw("SUM(CASE WHEN action IN ('trim','exit') THEN 1 ELSE 0 END) AS sellers")
            ->selectRaw("SUM(CASE WHEN action = 'new' THEN 1 ELSE 0 END) AS opened")
            ->selectRaw("SUM(CASE WHEN action = 'exit' THEN 1 ELSE 0 END) AS exited")
            ->selectRaw('SUM(CASE WHEN shares > 0 THEN 1 ELSE 0 END) AS holders')
            ->selectRaw('SUM(previous_shares * split_factor) AS previous_shares, SUM(shares) AS shares, SUM(share_change) AS share_change')
            ->selectRaw('SUM(flow_value_cr) AS flow_value_cr, SUM(value_cr) AS value_cr')
            ->groupBy('holding_month')
            ->orderBy('holding_month')
            ->get();

        if ($months->isEmpty()) {
            return ['available' => false, 'reason' => 'No actively managed fund has held this stock in the imported months.'];
        }

        $latestMonth = $months->last()->holding_month;
        $schemes = fn (string $direction) => DB::table('mutual_fund_flows')
            ->where('stock_id', $stock->id)
            ->where('is_passive', false)
            ->where('holding_month', $latestMonth)
            ->whereIn('action', $direction === 'in' ? ['new', 'add'] : ['trim', 'exit'])
            ->orderBy('flow_value_cr', $direction === 'in' ? 'desc' : 'asc')
            ->limit(5)
            ->get(['scheme_name', 'amc', 'action', 'change_pct', 'flow_value_cr'])
            ->map(fn (object $row): array => [
                'scheme' => $row->scheme_name,
                'amc' => $row->amc,
                'action' => $row->action,
                'change_pct' => $row->change_pct !== null ? (float) $row->change_pct : null,
                'flow_value_cr' => round((float) $row->flow_value_cr, 2),
            ])
            ->all();

        $rows = $months->map(fn (object $row): array => [
            'month' => Carbon::parse(substr((string) $row->holding_month, 0, 10))->format('M-y'),
            'holders' => (int) $row->holders,
            'buyers' => (int) $row->buyers,
            'sellers' => (int) $row->sellers,
            'opened' => (int) $row->opened,
            'exited' => (int) $row->exited,
            'shares_change_pct' => (float) $row->previous_shares > 0 ? round((float) $row->share_change / (float) $row->previous_shares * 100, 1) : null,
            'flow_value_cr' => round((float) $row->flow_value_cr, 2),
            'held_value_cr' => round((float) $row->value_cr, 2),
        ])->values()->all();

        $netMonths = array_map(fn (array $row): int => $row['flow_value_cr'] > 0 ? 1 : ($row['flow_value_cr'] < 0 ? -1 : 0), $rows);
        $streak = 0;
        foreach (array_reverse($netMonths) as $sign) {
            if ($sign === 0 || ($streak !== 0 && $sign !== ($streak > 0 ? 1 : -1))) {
                break;
            }
            $streak += $sign;
        }

        return [
            'available' => true,
            'months' => $rows,
            'latest' => end($rows),
            'streak' => $streak,
            'top_buyers' => $schemes('in'),
            'top_sellers' => $schemes('out'),
        ];
    }

    /**
     * How the sector is doing with funds, how this stock moved against its sector peers, and the
     * peers funds bought most.
     *
     * @param  array<int, array<string, mixed>>  $positions
     * @return array<string, mixed>
     */
    private function sector(Stock $stock, array $positions): array
    {
        if (blank($stock->sector)) {
            return ['available' => false, 'reason' => 'This stock has no official sector classification yet.'];
        }

        $shifts = $this->signals->sectorShifts(3, null, false, [], 'in');
        $sectorRow = collect($shifts['rows'])->firstWhere('sector', $stock->sector);

        $peerIds = Stock::query()->where('sector', $stock->sector)->pluck('id')->all();
        $since = DB::table('ohlcv_bars')->max('bar_date');
        $returns = [];
        if ($since !== null) {
            $closes = DB::table('ohlcv_bars')
                ->whereIn('stock_id', $peerIds)
                ->where('bar_date', '>=', Carbon::parse($since)->subDays(45)->toDateString())
                ->whereNotNull('close')
                ->orderBy('bar_date')
                ->get(['stock_id', 'close'])
                ->groupBy('stock_id');
            foreach ($closes as $stockId => $series) {
                $values = $series->pluck('close')->map(fn ($close): float => (float) $close)->values()->all();
                if (count($values) > 20 && $values[count($values) - 21] > 0) {
                    $returns[(int) $stockId] = ($values[count($values) - 1] / $values[count($values) - 21] - 1) * 100;
                }
            }
        }
        $own = $returns[$stock->id] ?? null;
        $sorted = array_values($returns);
        sort($sorted);
        $median = $sorted === [] ? null : $sorted[intdiv(count($sorted), 2)];
        $rank = $own === null ? null : count(array_filter($sorted, fn (float $value): bool => $value > $own)) + 1;

        $latestMonth = DB::table('mutual_fund_flows')->max('holding_month');
        $peersBought = $latestMonth === null ? [] : DB::table('mutual_fund_flows')
            ->join('stocks', 'stocks.id', '=', 'mutual_fund_flows.stock_id')
            ->where('stocks.sector', $stock->sector)
            ->where('mutual_fund_flows.stock_id', '!=', $stock->id)
            ->where('mutual_fund_flows.holding_month', $latestMonth)
            ->where('mutual_fund_flows.is_passive', false)
            ->where('mutual_fund_flows.action', '!=', 'launch')
            ->groupBy('stocks.id', 'stocks.symbol', 'stocks.company_name')
            ->select('stocks.symbol', 'stocks.company_name')
            ->selectRaw('SUM(mutual_fund_flows.flow_value_cr) AS flow_value_cr')
            ->orderByDesc('flow_value_cr')
            ->limit(5)
            ->get()
            ->filter(fn (object $row): bool => (float) $row->flow_value_cr > 0)
            ->map(fn (object $row): array => ['symbol' => $row->symbol, 'name' => $row->company_name ?: $row->symbol, 'flow_value_cr' => round((float) $row->flow_value_cr, 2)])
            ->values()
            ->all();

        $yourSector = array_values(array_filter($positions, fn (array $row): bool => ($row['sector'] ?? null) === $stock->sector && ($row['stock_id'] ?? null) !== $stock->id));

        return [
            'available' => true,
            'name' => $stock->sector,
            'signal' => $sectorRow['signal'] ?? null,
            'net_flow_cr' => $sectorRow['net_flow_cr'] ?? null,
            'intensity_pct' => $sectorRow['intensity_pct'] ?? null,
            'months' => $shifts['months'],
            'peers' => count($returns),
            'return_20' => $own === null ? null : round($own, 1),
            'sector_median_20' => $median === null ? null : round($median, 1),
            'rank' => $rank,
            'peers_bought' => $peersBought,
            'your_other_holdings' => array_map(fn (array $row): string => (string) ($row['symbol'] ?: $row['instrument_name']), $yourSector),
        ];
    }

    /**
     * @param  array<string, mixed>  $position
     * @param  array<int, array<string, mixed>>  $positions
     * @param  array<string, mixed>  $risk
     * @return array<string, mixed>
     */
    private function position(Stock $stock, array $position, Portfolio $portfolio, array $positions, array $risk): array
    {
        $transactions = DB::table('portfolio_transactions')
            ->where('portfolio_id', $portfolio->id)
            ->where('stock_id', $stock->id)
            ->orderBy('transaction_date')
            ->get(['transaction_date', 'transaction_type', 'quantity']);
        $firstBuy = $transactions->first(fn (object $row): bool => strtoupper((string) $row->transaction_type) === 'BUY');

        $total = array_sum(array_map(fn (array $row): float => (float) ($row['market_value'] ?? 0), $positions));
        $sectorValue = array_sum(array_map(fn (array $row): float => ($row['sector'] ?? null) === $stock->sector ? (float) ($row['market_value'] ?? 0) : 0.0, $positions));
        $quantity = (float) $position['quantity'];
        $value = (float) ($position['market_value'] ?? 0);
        $cost = (float) ($position['average_cost'] ?? 0);
        $price = (float) ($position['current_price'] ?? 0);

        return [
            'first_buy' => $firstBuy ? substr((string) $firstBuy->transaction_date, 0, 10) : null,
            'days_held' => $firstBuy ? (int) Carbon::parse($firstBuy->transaction_date)->diffInDays(now()) : null,
            'transactions' => $transactions->count(),
            'return_pct' => $cost > 0 && $price > 0 ? round(($price / $cost - 1) * 100, 1) : null,
            'realized_pnl' => (float) ($position['realized_pnl'] ?? 0),
            'dividend_income' => (float) ($position['dividend_income'] ?? 0),
            'sector_weight_pct' => $total > 0 && filled($stock->sector) ? round($sectorValue / $total * 100, 1) : null,
            // A typical bad day: two daily standard deviations.
            'typical_bad_day' => ($risk['available'] ?? false) ? round($value * 2 * $risk['volatility_daily_pct'] / 100) : null,
            'days_to_exit' => ($risk['available'] ?? false) && $risk['avg_volume'] > 0 ? round($quantity / ($risk['avg_volume'] * self::PARTICIPATION), 2) : null,
            'cost_vs_range' => ($risk['available'] ?? false) && $cost > 0 ? [
                'above_low_pct' => round(($cost / $risk['range_all']['low'] - 1) * 100, 1),
                'below_high_pct' => round(($cost / $risk['range_all']['high'] - 1) * 100, 1),
            ] : null,
        ];
    }

    /**
     * Plain facts worth keeping an eye on. Descriptive only: never "buy" or "sell".
     *
     * @return array<int, array{tone: string, text: string}>
     */
    private function watchList(array $risk, array $flows, array $sector, ?array $position): array
    {
        $items = [];
        $add = function (string $tone, string $text, string $source = 'price') use (&$items): void {
            $items[] = ['tone' => $tone, 'text' => $text, 'source' => $source];
        };

        if ($risk['available'] ?? false) {
            if ($risk['below_peak_pct'] >= -3) {
                $add('positive', 'The price is within 3% of its highest close in the last '.$risk['sessions'].' sessions.');
            } elseif ($risk['below_peak_pct'] <= -20) {
                $add('negative', 'The price is '.abs($risk['below_peak_pct']).'% below its highest close in the last '.$risk['sessions'].' sessions.');
            }
            if ($risk['volatility_annual_pct'] >= 50) {
                $add('neutral', 'Swings are large: a typical day moves about '.$risk['atr_pct'].'% (yearly volatility about '.$risk['volatility_annual_pct'].'%).');
            }
            if ($risk['avg_turnover_cr'] < 1) {
                $add('negative', 'Thinly traded: about ₹'.number_format($risk['avg_turnover_cr'], 2).' crore changes hands a day, so large orders can move the price.');
            }
            if ($risk['high_list_days_90'] >= 5) {
                $add('positive', 'On the 52-week-high list on '.$risk['high_list_days_90'].' days in the last 90 days.');
            }
        }

        if ($flows['available'] ?? false) {
            $streak = $flows['streak'];
            if ($streak >= 2) {
                $add('positive', "Actively managed funds were net buyers for {$streak} months in a row.", 'funds');
            } elseif ($streak <= -2) {
                $add('negative', 'Actively managed funds were net sellers for '.abs($streak).' months in a row.', 'funds');
            }
            $latest = $flows['latest'];
            if ($latest['opened'] >= 3) {
                $add('positive', "{$latest['opened']} schemes bought it for the first time in {$latest['month']}.", 'funds');
            }
            if ($latest['exited'] >= 3) {
                $add('negative', "{$latest['exited']} schemes sold out completely in {$latest['month']}.", 'funds');
            }
        }

        if ($sector['available'] ?? false) {
            if (in_array($sector['signal'], ['Rotating in', 'Steady buying', 'Buying picking up'], true)) {
                $add('positive', "Funds are putting money into {$sector['name']} ({$sector['signal']}).", 'funds');
            } elseif (in_array($sector['signal'], ['Rotating out', 'Steady selling', 'Selling picking up'], true)) {
                $add('negative', "Funds are taking money out of {$sector['name']} ({$sector['signal']}).", 'funds');
            }
            if ($sector['return_20'] !== null && $sector['sector_median_20'] !== null) {
                $gap = $sector['return_20'] - $sector['sector_median_20'];
                if (abs($gap) >= 5) {
                    $add($gap > 0 ? 'positive' : 'negative', sprintf('Over 20 sessions it moved %+.1f%%, against %+.1f%% for a typical %s stock.', $sector['return_20'], $sector['sector_median_20'], $sector['name']));
                }
            }
        }

        if ($position !== null) {
            if (($position['return_pct'] ?? 0) <= -15) {
                $add('negative', 'The price is '.abs($position['return_pct']).'% below your average cost.');
            } elseif (($position['return_pct'] ?? 0) >= 50) {
                $add('positive', 'The price is '.$position['return_pct'].'% above your average cost.');
            }
            if (($position['sector_weight_pct'] ?? 0) >= 30) {
                $add('neutral', $position['sector_weight_pct'].'% of your portfolio is in this sector.');
            }
            if (($position['days_to_exit'] ?? 0) >= 3) {
                $add('neutral', 'Selling your whole position would take about '.$position['days_to_exit'].' trading days at 10% of normal volume.');
            }
        }

        return $items;
    }
}
