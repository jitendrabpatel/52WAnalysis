<?php

namespace App\Services;

/**
 * Validated, immutable inputs of one Simulation Lab run. Percentage fields are
 * stored the way users type them (5 = 5%); the engine converts to fractions.
 */
final class SimulationParameters
{
    /**
     * @param  list<int>  $sweepHold
     * @param  list<float>  $sweepStopLoss
     * @param  list<float>  $sweepTarget
     */
    public function __construct(
        public readonly string $universe,
        public readonly string $fromDate,
        public readonly string $toDate,
        public readonly string $marketCategory,
        public readonly bool $excludeSme,
        public readonly bool $excludeUc,
        public readonly float $capital,
        public readonly string $entryMode,
        public readonly int $minConsecutiveDays,
        public readonly ?float $minPChange,
        public readonly ?float $maxPChange,
        public readonly int $volumeAvgSessions,
        public readonly ?float $minVolumeRatio,
        public readonly int $reemergenceMinGap,
        public readonly int $holdSessions,
        public readonly ?float $stopLossPct,
        public readonly ?float $targetPct,
        public readonly ?float $trailingStopPct,
        public readonly array $sweepHold = [],
        public readonly array $sweepStopLoss = [],
        public readonly array $sweepTarget = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data  Output of SimulationParametersRequest::validated().
     */
    public static function fromValidated(array $data): self
    {
        $nullableFloat = static fn (mixed $value): ?float => ($value === null || $value === '') ? null : (float) $value;

        return new self(
            universe: strtoupper((string) $data['universe']),
            fromDate: (string) $data['from_date'],
            toDate: (string) $data['to_date'],
            marketCategory: (string) $data['market_category'],
            excludeSme: (bool) ($data['exclude_sme'] ?? true),
            excludeUc: (bool) ($data['exclude_uc'] ?? true),
            capital: (float) $data['capital'],
            entryMode: (string) $data['entry_mode'],
            minConsecutiveDays: (int) ($data['min_consecutive_days'] ?? 0),
            minPChange: $nullableFloat($data['min_p_change'] ?? null),
            maxPChange: $nullableFloat($data['max_p_change'] ?? null),
            volumeAvgSessions: (int) ($data['volume_avg_sessions'] ?? 10),
            minVolumeRatio: $nullableFloat($data['min_volume_ratio'] ?? null),
            reemergenceMinGap: (int) ($data['reemergence_min_gap'] ?? 0),
            holdSessions: (int) $data['hold_sessions'],
            stopLossPct: $nullableFloat($data['stop_loss_pct'] ?? null),
            targetPct: $nullableFloat($data['target_pct'] ?? null),
            trailingStopPct: $nullableFloat($data['trailing_stop_pct'] ?? null),
            sweepHold: array_values(array_unique(array_map('intval', $data['sweep_hold'] ?? []))),
            sweepStopLoss: array_values(array_unique(array_map('floatval', $data['sweep_stop_loss'] ?? []))),
            sweepTarget: array_values(array_unique(array_map('floatval', $data['sweep_target'] ?? []))),
        );
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    public static function fromArray(array $stored): self
    {
        return self::fromValidated($stored);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'universe' => $this->universe,
            'from_date' => $this->fromDate,
            'to_date' => $this->toDate,
            'market_category' => $this->marketCategory,
            'exclude_sme' => $this->excludeSme,
            'exclude_uc' => $this->excludeUc,
            'capital' => $this->capital,
            'entry_mode' => $this->entryMode,
            'min_consecutive_days' => $this->minConsecutiveDays,
            'min_p_change' => $this->minPChange,
            'max_p_change' => $this->maxPChange,
            'volume_avg_sessions' => $this->volumeAvgSessions,
            'min_volume_ratio' => $this->minVolumeRatio,
            'reemergence_min_gap' => $this->reemergenceMinGap,
            'hold_sessions' => $this->holdSessions,
            'stop_loss_pct' => $this->stopLossPct,
            'target_pct' => $this->targetPct,
            'trailing_stop_pct' => $this->trailingStopPct,
            'sweep_hold' => $this->sweepHold,
            'sweep_stop_loss' => $this->sweepStopLoss,
            'sweep_target' => $this->sweepTarget,
        ];
    }

    /**
     * Identifies a run: identical parameters on identical data give identical results.
     */
    public function hash(?string $dataThrough): string
    {
        $payload = $this->toArray();
        ksort($payload);

        return hash('sha256', json_encode([$payload, $dataThrough]));
    }

    public function usesVolumeFilter(): bool
    {
        return $this->minVolumeRatio !== null;
    }

    public function usesReemergenceFilter(): bool
    {
        return $this->reemergenceMinGap > 0;
    }

    public function isSweep(): bool
    {
        return $this->combinationCount() > 1;
    }

    /**
     * Number of exit-rule combinations this run evaluates.
     */
    public function combinationCount(): int
    {
        return max(1, count($this->sweepHold)) * max(1, count($this->sweepStopLoss)) * max(1, count($this->sweepTarget));
    }

    /**
     * @return list<array{hold: int, stop_loss: ?float, target: ?float}>
     */
    public function combinations(): array
    {
        $holds = $this->sweepHold !== [] ? $this->sweepHold : [$this->holdSessions];
        $stops = $this->sweepStopLoss !== [] ? $this->sweepStopLoss : [$this->stopLossPct];
        $targets = $this->sweepTarget !== [] ? $this->sweepTarget : [$this->targetPct];

        $combinations = [];
        foreach ($holds as $hold) {
            foreach ($stops as $stop) {
                foreach ($targets as $target) {
                    $combinations[] = ['hold' => $hold, 'stop_loss' => $stop, 'target' => $target];
                }
            }
        }

        return $combinations;
    }
}
