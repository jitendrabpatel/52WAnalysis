<?php

namespace Tests\Unit\Services;

use App\Services\SimulationCostCalculator;
use App\Services\SimulationParameters;
use Tests\TestCase;

class SimulationCostCalculatorTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    private function parameters(array $overrides = []): SimulationParameters
    {
        return SimulationParameters::fromValidated(array_merge([
            'universe' => '52WH',
            'from_date' => '2026-10-01',
            'to_date' => '2026-11-20',
            'market_category' => 'MAIN',
            'capital' => 10000,
            'entry_mode' => 'signal_close',
            'hold_sessions' => 5,
        ], $overrides));
    }

    public function test_a_simple_run_costs_the_base_price(): void
    {
        $quote = (new SimulationCostCalculator)->quote($this->parameters(), 20);

        $this->assertSame(2, $quote['total']);
        $this->assertCount(1, $quote['lines']);
    }

    public function test_each_advanced_option_adds_its_own_line(): void
    {
        $quote = (new SimulationCostCalculator)->quote($this->parameters([
            'universe' => 'BOTH',
            'min_volume_ratio' => 2,
            'reemergence_min_gap' => 10,
            'trailing_stop_pct' => 5,
        ]), 20);

        // base 2 + confluence 1 + volume 1 + re-emergence 1 + trailing 1
        $this->assertSame(6, $quote['total']);
    }

    public function test_long_ranges_cost_more_in_steps(): void
    {
        $calculator = new SimulationCostCalculator;

        $this->assertSame(2, $calculator->quote($this->parameters(), 30)['total']);
        $this->assertSame(3, $calculator->quote($this->parameters(), 31)['total']);
        $this->assertSame(4, $calculator->quote($this->parameters(), 61)['total']);
    }

    public function test_sweeps_are_priced_per_combination(): void
    {
        $quote = (new SimulationCostCalculator)->quote($this->parameters([
            'sweep_hold' => [3, 5, 10],
            'sweep_stop_loss' => [3, 5],
        ]), 20);

        // 6 combinations at 2 per credit = 3 extra, plus the base 2.
        $this->assertSame(5, $quote['total']);
    }

    public function test_identical_parameters_share_a_hash_and_data_changes_it(): void
    {
        $first = $this->parameters();
        $second = $this->parameters();

        $this->assertSame($first->hash('2026-11-20'), $second->hash('2026-11-20'));
        $this->assertNotSame($first->hash('2026-11-20'), $first->hash('2026-11-23'));
        $this->assertNotSame($first->hash('2026-11-20'), $this->parameters(['hold_sessions' => 6])->hash('2026-11-20'));
    }
}
