<?php

namespace App\Services;

/**
 * Performance statistics for a set of simulated trades. Used by both the
 * preset leaderboard and the Simulation Lab so the two can never disagree.
 */
class SimulationStatistics
{
    /**
     * @param  list<array{exit_date: string, pnl: float, pnl_pct: float, invested: float, estimated: bool}>  $closedOutcomes
     * @param  list<array{status: string}>  $trades  Every simulated trade, any status.
     * @return array<string, int|float>
     */
    public function summarize(array $closedOutcomes, array $trades): array
    {
        // Replay in exit-date order so drawdown follows the real equity curve.
        usort($closedOutcomes, static fn (array $left, array $right): int => strcmp($left['exit_date'], $right['exit_date']));

        $totalPnl = $totalInvested = 0.0;
        $wins = $losses = $flats = $estimatedExits = 0;
        $grossProfit = $grossLoss = $maxWinPct = $maxLossPct = $totalGainPct = $totalLossPct = 0.0;
        $runningPnl = $peakPnl = $maxDrawdown = 0.0;

        foreach ($closedOutcomes as $outcome) {
            $totalPnl += $outcome['pnl'];
            $totalInvested += $outcome['invested'];
            $estimatedExits += $outcome['estimated'] ? 1 : 0;

            if ($outcome['pnl'] > 0) {
                $wins++;
                $grossProfit += $outcome['pnl'];
                $totalGainPct += $outcome['pnl_pct'];
                $maxWinPct = max($maxWinPct, $outcome['pnl_pct']);
            } elseif ($outcome['pnl'] < 0) {
                $losses++;
                $grossLoss += abs($outcome['pnl']);
                $totalLossPct += abs($outcome['pnl_pct']);
                $maxLossPct = max($maxLossPct, abs($outcome['pnl_pct']));
            } else {
                $flats++;
            }

            $runningPnl += $outcome['pnl'];
            $peakPnl = max($peakPnl, $runningPnl);
            $maxDrawdown = max($maxDrawdown, $peakPnl - $runningPnl);
        }

        $closedTrades = $wins + $losses + $flats;
        $winRate = $closedTrades > 0 ? round(($wins / $closedTrades) * 100, 1) : 0;
        $profitFactor = $grossLoss > 0 ? round($grossProfit / $grossLoss, 2) : ($grossProfit > 0 ? 99.9 : 0);
        $roiPct = $totalInvested > 0 ? round(($totalPnl / $totalInvested) * 100, 2) : 0;
        $avgGainPct = $wins > 0 ? round($totalGainPct / $wins, 2) : 0;
        $avgLossPct = $losses > 0 ? round($totalLossPct / $losses, 2) : 0;

        return [
            'total_trades' => count($trades),
            'closed_trades' => $closedTrades,
            'open_trades' => count(array_filter($trades, static fn (array $trade): bool => $trade['status'] === 'OPEN')),
            'no_data_trades' => count(array_filter($trades, static fn (array $trade): bool => $trade['status'] === 'NO_DATA')),
            'estimated_exits' => $estimatedExits,
            'exact_exit_pct' => $closedTrades > 0 ? round((($closedTrades - $estimatedExits) / $closedTrades) * 100, 1) : 0,
            'wins' => $wins,
            'losses' => $losses,
            'flats' => $flats,
            'win_rate' => $winRate,
            'total_pnl' => round($totalPnl, 2),
            'total_invested' => round($totalInvested, 2),
            'gross_profit' => round($grossProfit, 2),
            'gross_loss' => round($grossLoss, 2),
            'profit_factor' => $profitFactor,
            'roi_pct' => $roiPct,
            'avg_trade_pnl' => $closedTrades > 0 ? round($totalPnl / $closedTrades, 2) : 0,
            'avg_gain_pct' => $avgGainPct,
            'avg_loss_pct' => $avgLossPct,
            'rr_ratio' => $avgLossPct > 0 ? round($avgGainPct / $avgLossPct, 2) : 0,
            'max_win_pct' => round($maxWinPct, 2),
            'max_loss_pct' => round($maxLossPct, 2),
            'max_drawdown_amount' => round($maxDrawdown, 2),
            // Composite reward = ROI% x profit factor x (win rate / 50).
            'reward_score' => round($roiPct * max(0.1, $profitFactor) * ($winRate / 50), 2),
        ];
    }

    /**
     * Cumulative realised P&L by exit date, thinned to at most $maxPoints points.
     *
     * @param  list<array{exit_date: string, pnl: float}>  $closedOutcomes
     * @return list<array{0: string, 1: float}>
     */
    public function equityCurve(array $closedOutcomes, int $maxPoints = 120): array
    {
        usort($closedOutcomes, static fn (array $left, array $right): int => strcmp($left['exit_date'], $right['exit_date']));

        $byDate = [];
        $running = 0.0;
        foreach ($closedOutcomes as $outcome) {
            $running += $outcome['pnl'];
            $byDate[$outcome['exit_date']] = round($running, 2);
        }

        $points = [];
        foreach ($byDate as $date => $value) {
            $points[] = [$date, $value];
        }

        if (count($points) <= $maxPoints) {
            return $points;
        }

        $step = (int) ceil(count($points) / $maxPoints);
        $thinned = array_values(array_filter($points, static fn (array $point, int $index): bool => $index % $step === 0, ARRAY_FILTER_USE_BOTH));
        $thinned[] = end($points);

        return $thinned;
    }
}
