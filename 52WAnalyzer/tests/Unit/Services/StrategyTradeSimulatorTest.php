<?php

namespace Tests\Unit\Services;

use App\Services\StrategyTradeSimulator;
use App\Services\TradingCalendarService;
use PHPUnit\Framework\TestCase;

class StrategyTradeSimulatorTest extends TestCase
{
    /**
     * @param  list<string>  $dataDates
     * @param  array<string, float>  $closes  date => close for stock 1
     * @param  array<string, array{high: float, low: float}>  $ranges
     */
    private function simulator(array $dataDates, array $closes, array $ranges = []): StrategyTradeSimulator
    {
        $prices = $highs = $lows = [];
        foreach ($closes as $date => $close) {
            $prices["1_{$date}"] = $close;
            $highs["1_{$date}"] = $ranges[$date]['high'] ?? $close;
            $lows["1_{$date}"] = $ranges[$date]['low'] ?? $close;
        }

        return new StrategyTradeSimulator(
            StrategyTradeSimulator::buildSessions($dataDates, new TradingCalendarService),
            $prices,
            $highs,
            $lows,
        );
    }

    public function test_sessions_include_missing_archive_weekdays_but_not_holidays_or_weekends(): void
    {
        // 2026-09-14 (Mon) is a normal session missing from the archive; 2026-09-15 is an NSE holiday.
        $sessions = StrategyTradeSimulator::buildSessions(['2026-09-11', '2026-09-16'], new TradingCalendarService);

        $this->assertSame(['2026-09-11', '2026-09-14', '2026-09-16'], $sessions);
    }

    public function test_five_session_hold_counts_sessions_that_have_no_archive_data(): void
    {
        $dataDates = ['2026-09-07', '2026-09-08', '2026-09-09', '2026-09-10', '2026-09-11', '2026-09-16', '2026-09-17'];
        $closes = ['2026-09-07' => 100.0, '2026-09-14' => 110.0, '2026-09-16' => 150.0];
        $simulator = $this->simulator($dataDates, $closes);

        $outcome = $simulator->simulate(1, '2026-09-07', 100.0, 'fixed', 5);

        // Sessions: 07, 08, 09, 10, 11, 14 -> the 5th session after entry is the 14th, not the 16th.
        $this->assertSame('CLOSED', $outcome['status']);
        $this->assertSame('2026-09-14', $outcome['exit_date']);
        $this->assertSame(110.0, $outcome['exit_price']);
        $this->assertSame('exact', $outcome['price_basis']);
    }

    public function test_missing_exit_quote_falls_back_to_last_known_price_and_is_flagged(): void
    {
        $dataDates = ['2026-09-07', '2026-09-08', '2026-09-09', '2026-09-10', '2026-09-11', '2026-09-14'];
        $simulator = $this->simulator($dataDates, ['2026-09-07' => 100.0, '2026-09-10' => 105.0]);

        $outcome = $simulator->simulate(1, '2026-09-07', 100.0, 'fixed', 5);

        $this->assertSame('CLOSED', $outcome['status']);
        $this->assertSame('2026-09-14', $outcome['exit_date']);
        $this->assertSame(105.0, $outcome['exit_price']);
        $this->assertSame('last_known', $outcome['price_basis']);
        $this->assertSame('2026-09-10', $outcome['price_date']);
    }

    public function test_elapsed_holding_period_without_any_price_is_no_data_not_open(): void
    {
        $dataDates = ['2026-09-07', '2026-09-08', '2026-09-09', '2026-09-10', '2026-09-11', '2026-09-14'];
        $simulator = $this->simulator($dataDates, ['2026-09-07' => 100.0]);

        $outcome = $simulator->simulate(1, '2026-09-07', 100.0, 'fixed', 5);

        $this->assertSame('NO_DATA', $outcome['status']);
        $this->assertSame('2026-09-14', $outcome['exit_date']);
        $this->assertNull($outcome['exit_price']);
    }

    public function test_trade_is_open_only_while_the_holding_period_has_not_elapsed(): void
    {
        $dataDates = ['2026-09-07', '2026-09-08', '2026-09-09'];
        $simulator = $this->simulator($dataDates, ['2026-09-07' => 100.0, '2026-09-09' => 120.0]);

        $this->assertSame('OPEN', $simulator->simulate(1, '2026-09-07', 100.0, 'fixed', 5)['status']);
        $this->assertSame('CLOSED', $simulator->simulate(1, '2026-09-07', 100.0, 'fixed', 2)['status']);
    }

    public function test_trailing_stop_exits_at_five_percent_below_the_previous_peak(): void
    {
        $simulator = $this->simulator(
            ['2026-09-07', '2026-09-08', '2026-09-09'],
            ['2026-09-07' => 100.0, '2026-09-08' => 110.0, '2026-09-09' => 104.0],
            ['2026-09-08' => ['high' => 112.0, 'low' => 109.0], '2026-09-09' => ['high' => 108.0, 'low' => 103.0]],
        );

        $outcome = $simulator->simulate(1, '2026-09-07', 100.0, 'smart', 20);

        $this->assertSame('CLOSED', $outcome['status']);
        $this->assertSame('2026-09-09', $outcome['exit_date']);
        $this->assertEqualsWithDelta(112.0 * 0.95, $outcome['exit_price'], 0.0001);
        $this->assertSame('Trailing SL (-5%)', $outcome['exit_reason']);
    }

    public function test_trailing_stop_gap_down_fills_at_the_bar_price_not_the_stop(): void
    {
        $simulator = $this->simulator(
            ['2026-09-07', '2026-09-08'],
            ['2026-09-07' => 100.0, '2026-09-08' => 80.0],
            ['2026-09-08' => ['high' => 82.0, 'low' => 78.0]],
        );

        $outcome = $simulator->simulate(1, '2026-09-07', 100.0, 'smart', 20);

        $this->assertSame(82.0, $outcome['exit_price']);
    }

    public function test_stop_wins_when_one_bar_touches_both_stop_and_target(): void
    {
        $simulator = $this->simulator(
            ['2026-09-07', '2026-09-08'],
            ['2026-09-07' => 100.0, '2026-09-08' => 100.0],
            ['2026-09-08' => ['high' => 120.0, 'low' => 90.0]],
        );

        $outcome = $simulator->simulate(1, '2026-09-07', 100.0, 'smart', 20);

        $this->assertSame('Trailing SL (-5%)', $outcome['exit_reason']);
        $this->assertEqualsWithDelta(95.0, $outcome['exit_price'], 0.0001);
    }

    public function test_trailing_target_exit_and_open_when_data_ends_before_max_hold(): void
    {
        $simulator = $this->simulator(
            ['2026-09-07', '2026-09-08', '2026-09-09'],
            ['2026-09-07' => 100.0, '2026-09-08' => 105.0, '2026-09-09' => 106.0],
        );
        $this->assertSame('OPEN', $simulator->simulate(1, '2026-09-07', 100.0, 'smart', 20)['status']);

        $withTarget = $this->simulator(
            ['2026-09-07', '2026-09-08'],
            ['2026-09-07' => 100.0, '2026-09-08' => 118.0],
            ['2026-09-08' => ['high' => 118.0, 'low' => 101.0]],
        );
        $outcome = $withTarget->simulate(1, '2026-09-07', 100.0, 'smart', 20);
        $this->assertEqualsWithDelta(115.0, $outcome['exit_price'], 0.0001);
        $this->assertSame('Target (+15%)', $outcome['exit_reason']);
    }
}
