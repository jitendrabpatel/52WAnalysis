<?php

namespace App\Http\Requests;

use App\Models\Stock;
use App\Services\SimulationEngine;
use App\Services\SimulationParameters;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SimulationParametersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Fill defaults for omitted fields and turn "3, 5, 10" sweep inputs into arrays.
     */
    protected function prepareForValidation(): void
    {
        $engine = app(SimulationEngine::class);
        $dataThrough = $engine->dataThrough();

        $defaults = [
            'universe' => '52WH',
            'market_category' => Stock::DEFAULT_MARKET_CATEGORY,
            'capital' => 10000,
            'entry_mode' => 'signal_close',
            'min_consecutive_days' => 0,
            'volume_avg_sessions' => 10,
            'reemergence_min_gap' => 0,
            'hold_sessions' => 5,
            'to_date' => $dataThrough,
            'from_date' => $dataThrough ? date('Y-m-d', strtotime($dataThrough.' -60 days')) : null,
        ];

        $merged = [];
        foreach ($defaults as $key => $value) {
            if (! $this->filled($key)) {
                $merged[$key] = $value;
            }
        }
        foreach (['exclude_sme', 'exclude_uc'] as $flag) {
            $merged[$flag] = $this->has($flag) ? $this->boolean($flag) : true;
        }
        foreach (['sweep_hold', 'sweep_stop_loss', 'sweep_target'] as $sweep) {
            $value = $this->input($sweep);
            $merged[$sweep] = is_string($value)
                ? array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $part): bool => $part !== ''))
                : ($value ?? []);
        }

        $this->merge($merged);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $axisLimit = (int) config('credits.limits.max_values_per_sweep_axis');

        return [
            'universe' => ['required', Rule::in(['52WH', 'VG', 'BOTH'])],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'market_category' => ['required', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
            'exclude_sme' => ['boolean'],
            'exclude_uc' => ['boolean'],
            'capital' => ['required', 'numeric', 'min:1000', 'max:1000000'],
            'entry_mode' => ['required', Rule::in(['signal_close', 'next_close'])],
            'min_consecutive_days' => ['nullable', 'integer', 'min:0', 'max:30'],
            'min_p_change' => ['nullable', 'numeric', 'min:-20', 'max:25'],
            'max_p_change' => ['nullable', 'numeric', 'min:-20', 'max:25', 'gte:min_p_change'],
            'volume_avg_sessions' => ['required', Rule::in([5, 10, 20])],
            'min_volume_ratio' => ['nullable', 'numeric', 'min:1', 'max:20'],
            'reemergence_min_gap' => ['required', Rule::in([0, 5, 10, 15])],
            'hold_sessions' => ['required', 'integer', 'min:1', 'max:60'],
            'stop_loss_pct' => ['nullable', 'numeric', 'min:0.5', 'max:50'],
            'target_pct' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'trailing_stop_pct' => ['nullable', 'numeric', 'min:0.5', 'max:50'],
            'sweep_hold' => ['array', "max:{$axisLimit}"],
            'sweep_hold.*' => ['integer', 'min:1', 'max:60'],
            'sweep_stop_loss' => ['array', "max:{$axisLimit}"],
            'sweep_stop_loss.*' => ['numeric', 'min:0.5', 'max:50'],
            'sweep_target' => ['array', "max:{$axisLimit}"],
            'sweep_target.*' => ['numeric', 'min:1', 'max:200'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $maxCombinations = (int) config('credits.limits.max_sweep_combinations');
                $combinations = 1;
                foreach (['sweep_hold', 'sweep_stop_loss', 'sweep_target'] as $axis) {
                    $combinations *= max(1, count(array_unique((array) $this->input($axis, []))));
                }
                if ($combinations > $maxCombinations) {
                    $validator->errors()->add('sweep_hold', "An optimizer sweep may test at most {$maxCombinations} combinations.");
                }
            },
        ];
    }

    public function simulationParameters(): SimulationParameters
    {
        return SimulationParameters::fromValidated($this->safe()->all());
    }
}
