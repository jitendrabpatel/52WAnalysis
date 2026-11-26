<?php

namespace App\Services;

/**
 * Prices a simulation run in credits from the work it asks for. Pure and
 * deterministic so the UI can quote the exact charge before the user commits.
 */
class SimulationCostCalculator
{
    /**
     * @return array{total: int, lines: list<array{label: string, credits: int}>}
     */
    public function quote(SimulationParameters $parameters, int $sessionsInRange): array
    {
        $config = config('credits.cost');
        $lines = [['label' => 'Simulation run', 'credits' => (int) $config['base']]];

        $windowCredits = 0;
        foreach ($config['window'] as $tier) {
            if ($sessionsInRange > $tier['over_sessions']) {
                $windowCredits = max($windowCredits, (int) $tier['credits']);
            }
        }
        if ($windowCredits > 0) {
            $lines[] = ['label' => "Long date range ({$sessionsInRange} sessions)", 'credits' => $windowCredits];
        }

        if ($parameters->universe === 'BOTH') {
            $lines[] = ['label' => 'Confluence universe (52W high + volume gainer)', 'credits' => (int) $config['confluence_universe']];
        }
        if ($parameters->usesVolumeFilter()) {
            $lines[] = ['label' => 'Volume-averaging filter', 'credits' => (int) $config['volume_filter']];
        }
        if ($parameters->usesReemergenceFilter()) {
            $lines[] = ['label' => 'Re-emergence entry filter', 'credits' => (int) $config['reemergence_filter']];
        }
        if ($parameters->trailingStopPct !== null) {
            $lines[] = ['label' => 'Trailing stop', 'credits' => (int) $config['trailing_stop']];
        }

        if ($parameters->isSweep()) {
            $combinations = $parameters->combinationCount();
            $lines[] = [
                'label' => "Optimizer sweep ({$combinations} combinations)",
                'credits' => (int) ceil($combinations / (int) $config['sweep_combinations_per_credit']),
            ];
        }

        return [
            'total' => array_sum(array_column($lines, 'credits')),
            'lines' => $lines,
        ];
    }
}
