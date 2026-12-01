<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\Stock;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RiskCalculatorControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_risk_calculator_prefills_latest_json_price_and_reference_levels_for_a_symbol(): void
    {
        $stock = Stock::create(['symbol' => 'JSONRISK', 'company_name' => 'JSON Risk Ltd', 'series' => 'EQ']);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-20',
            'ltp' => 100,
            'p_change' => 1,
        ]);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 120,
            'p_change' => 2,
        ]);

        $response = $this->get(route('risk-calculator.index', ['symbol' => 'jsonrisk']));

        $response->assertOk()
            ->assertSee('JSONRISK')
            ->assertViewHas('archiveDate', '2026-11-23')
            ->assertViewHas('entry', 120.0)
            ->assertViewHas('sl', 114.0)
            ->assertViewHas('target', 132.0)
            // Ready-made stops are recommendations: not offered to visitors in analytics mode (see Compliance).
            ->assertViewHas('topCandidates', fn ($candidates): bool => $candidates->isEmpty());
    }

    public function test_risk_calculator_query_parameters_override_archived_defaults(): void
    {
        $stock = Stock::create(['symbol' => 'JSONRISK', 'company_name' => 'JSON Risk Ltd', 'series' => 'EQ']);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 120,
            'p_change' => 2,
        ]);

        $response = $this->get(route('risk-calculator.index', [
            'symbol' => 'JSONRISK',
            'entry' => 125,
            'sl' => 121,
            'target' => 137,
        ]));

        $response->assertViewHas('entry', 125.0)
            ->assertViewHas('sl', 121.0)
            ->assertViewHas('target', 137.0);
    }

    public function test_risk_calculator_uses_the_latest_quote_even_if_the_stock_is_not_a_candidate(): void
    {
        $stock = Stock::create(['symbol' => 'JSONLOCK', 'company_name' => 'JSON Locked Ltd', 'series' => 'EQ']);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 80,
            'p_change' => 20,
        ]);

        $response = $this->get(route('risk-calculator.index', ['symbol' => 'JSONLOCK']));

        $response->assertOk()
            ->assertViewHas('entry', 80.0)
            ->assertViewHas('sl', 76.0)
            ->assertViewHas('target', 88.0)
            ->assertViewHas('topCandidates', fn ($candidates): bool => $candidates->isEmpty());
    }

    public function test_legacy_price_parameter_recalculates_reference_levels_for_the_supplied_entry(): void
    {
        $stock = Stock::create(['symbol' => 'JSONPRICE', 'company_name' => 'JSON Price Ltd', 'series' => 'EQ']);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 120,
            'p_change' => 2,
        ]);

        $response = $this->get(route('risk-calculator.index', [
            'symbol' => 'JSONPRICE',
            'price' => 100,
        ]));

        $response->assertViewHas('entry', 100.0)
            ->assertViewHas('sl', 95.0)
            ->assertViewHas('target', 110.0);
    }
}
