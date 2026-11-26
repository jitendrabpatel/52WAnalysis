<?php

namespace App\Services\Insights;

use App\Models\StockInsight;

/**
 * Turns per-stock readings into a view of the whole portfolio: which holdings
 * look stronger or weaker, how much of the portfolio sits in each group, and
 * a few neutral "worth a look" flags.
 *
 * The flags describe the data ("a large position that currently reads as
 * Weakening"). They never tell the user to buy or sell.
 */
class PortfolioInsightOverview
{
    private const LARGE_POSITION_PCT = 10.0;

    private const WEAK_CLUSTER_PCT = 30.0;

    /**
     * @param  list<array<string, mixed>>  $positions  Positions from PortfolioService::analyze()
     * @param  list<int>  $trackedIds  Stocks kept up to date for this user (null = all)
     * @return array{rows: list<array<string, mixed>>, pulse: array<string, float>, flags: list<array{level: string, text: string}>, analysed: int, pending: int, oldest: ?string}
     */
    public function for(array $positions, ?array $trackedIds = null): array
    {
        $equity = array_values(array_filter($positions, static fn (array $position): bool => $position['asset_type'] === 'EQUITY' && $position['stock_id'] !== null));
        $insights = StockInsight::query()
            ->whereIn('stock_id', array_column($equity, 'stock_id'))
            ->get()
            ->keyBy('stock_id');

        $totalValue = array_sum(array_map(static fn (array $position): float => (float) ($position['market_value'] ?? 0), $equity));
        $rows = [];
        $pulse = ['Strengthening' => 0.0, 'Neutral' => 0.0, 'Weakening' => 0.0, 'Not analysed' => 0.0];
        $oldest = null;
        $untrackedPending = 0.0;

        foreach ($equity as $position) {
            $insight = $insights->get($position['stock_id']);
            $weight = $totalValue > 0 ? ((float) ($position['market_value'] ?? 0) / $totalValue) * 100 : 0.0;
            $label = $insight?->label ?? 'Not analysed';
            $isTracked = $trackedIds === null || in_array($position['stock_id'], $trackedIds, true);
            if (! $isTracked && $insight === null) {
                $untrackedPending += $weight;
            }
            $pulse[in_array($label, ['Strengthening', 'Neutral', 'Weakening'], true) ? $label : 'Not analysed'] += $weight;

            if ($insight !== null && ($oldest === null || $insight->generated_at->lt($oldest))) {
                $oldest = $insight->generated_at;
            }

            $highlights = $insight?->report['highlights'] ?? [];
            $rows[] = [
                'stock_id' => $position['stock_id'],
                'symbol' => $position['symbol'],
                'name' => $position['instrument_name'],
                'weight_pct' => round($weight, 1),
                'tracked' => $isTracked,
                'pnl_pct' => ($position['cost_basis'] ?? 0) > 0 && $position['unrealized_pnl'] !== null ? round($position['unrealized_pnl'] / $position['cost_basis'] * 100, 1) : null,
                'label' => $label,
                'score' => $insight?->score,
                'confidence' => $insight?->report['confidence_label'] ?? null,
                'headline' => $insight?->report['summary'] ?? null,
                'top_highlight' => $highlights[0]['text'] ?? null,
                'top_highlight_tone' => $highlights[0]['tone'] ?? 'neutral',
                'week_count' => $insight?->report['week']['total'] ?? null,
                'generated_at' => $insight?->generated_at,
            ];
        }

        usort($rows, static fn (array $left, array $right): int => [$left['score'] ?? 99, -$left['weight_pct']] <=> [$right['score'] ?? 99, -$right['weight_pct']]);

        return [
            'rows' => $rows,
            'pulse' => array_map(static fn (float $value): float => round($value, 1), $pulse),
            'flags' => $this->flags($rows, $pulse, $untrackedPending),
            'analysed' => $insights->count(),
            'pending' => count($equity) - $insights->count(),
            'oldest' => $oldest?->diffForHumans(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, float>  $pulse
     * @return list<array{level: string, text: string}>
     */
    private function flags(array $rows, array $pulse, float $untrackedPending): array
    {
        $flags = [];

        foreach ($rows as $row) {
            if ($row['label'] === 'Weakening' && $row['weight_pct'] >= self::LARGE_POSITION_PCT) {
                $flags[] = ['level' => 'review', 'text' => "{$row['name']} is {$row['weight_pct']}% of your portfolio and currently reads as Weakening. It may be worth reviewing the size of this position."];
            }
        }
        if ($pulse['Weakening'] >= self::WEAK_CLUSTER_PCT) {
            $flags[] = ['level' => 'review', 'text' => round($pulse['Weakening'], 1).'% of your portfolio is in stocks that currently read as Weakening.'];
        }
        foreach ($rows as $row) {
            if ($row['label'] === 'Strengthening' && $row['weight_pct'] >= 25.0) {
                $flags[] = ['level' => 'info', 'text' => "{$row['name']} is {$row['weight_pct']}% of your portfolio. It reads as Strengthening, but one stock this large concentrates your risk."];
            }
        }
        $waiting = $pulse['Not analysed'] - $untrackedPending;
        if ($waiting > 0.05) {
            $flags[] = ['level' => 'info', 'text' => round($waiting, 1).'% of your portfolio has not been analysed yet. Press Refresh 360° to include it.'];
        }

        return $flags;
    }
}
