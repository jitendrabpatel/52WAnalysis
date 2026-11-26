<?php

namespace Tests\Feature;

use App\Models\MarketIndex;
use App\Models\MutualFundHolding;
use App\Models\Stock;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class InstrumentSuggestionControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_stock_suggestions_include_market_category_and_index_memberships(): void
    {
        $stock = Stock::create([
            'symbol' => 'RELIANCE',
            'company_name' => 'Reliance Industries',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $index = MarketIndex::create([
            'name' => 'NIFTY 50',
            'slug' => 'nifty-50',
            'category' => 'Broad Based',
            'constituent_url' => 'https://www.niftyindices.com/IndexConstituent/nifty50.csv',
        ]);
        $stock->marketIndices()->attach($index);

        $this->getJson(route('api.instrument-suggestions', ['term' => 'Reli', 'type' => 'stock']))
            ->assertOk()
            ->assertJsonPath('suggestions.0.value', 'RELIANCE')
            ->assertJsonPath('suggestions.0.label', 'Reliance Industries')
            ->assertJsonPath('suggestions.0.detail', 'Main Board · NIFTY 50')
            ->assertJsonPath('suggestions.0.url', route('dashboard', ['search' => 'RELIANCE']));
    }

    public function test_fund_suggestions_deduplicate_scheme_holdings(): void
    {
        foreach (['AAA', 'BBB'] as $stockKey) {
            MutualFundHolding::create([
                'scheme_code' => 12345,
                'scheme_name' => 'Example Bluechip Fund',
                'category' => 'Large Cap',
                'amc' => 'Example Mutual Fund',
                'stock_key' => $stockKey,
                'stock_name' => 'Example Stock '.$stockKey,
                'month_label' => 'Oct-26',
                'holding_month' => '2026-10-01',
                'shares' => 100,
                'weight_pct' => 2.5,
                'value_cr' => 10,
            ]);
        }

        $this->getJson(route('api.instrument-suggestions', ['term' => 'bluechip', 'type' => 'fund']))
            ->assertOk()
            ->assertJsonCount(1, 'suggestions')
            ->assertJsonPath('suggestions.0.value', 'Example Bluechip Fund')
            ->assertJsonPath('suggestions.0.detail', 'Example Mutual Fund · Large Cap · Code 12345')
            ->assertJsonPath('suggestions.0.url', route('mutual-funds.index', ['scheme_code' => 12345]));
    }

    public function test_sector_suggestions_are_deduplicated_and_link_to_filtered_dashboard_results(): void
    {
        foreach (['SECTORONE', 'SECTORTWO'] as $symbol) {
            Stock::create([
                'symbol' => $symbol,
                'company_name' => $symbol.' Industries',
                'series' => 'EQ',
                'asset_class' => 'EQUITY',
                'sector' => 'Information Technology',
            ]);
        }

        $this->getJson(route('api.instrument-suggestions', ['term' => 'technology', 'type' => 'sector']))
            ->assertOk()
            ->assertJsonCount(1, 'suggestions')
            ->assertJsonPath('suggestions.0.type', 'sector')
            ->assertJsonPath('suggestions.0.value', 'Information Technology')
            ->assertJsonPath('suggestions.0.url', route('dashboard', ['search' => 'Information Technology']));
    }

    public function test_global_suggestions_include_stocks_funds_and_sectors(): void
    {
        Stock::create([
            'symbol' => 'ALPHA',
            'company_name' => 'Alpha Industries',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
            'sector' => 'Alpha Technology',
        ]);
        MutualFundHolding::create([
            'scheme_code' => 55555,
            'scheme_name' => 'Alpha Index Fund',
            'category' => 'Large Cap',
            'amc' => 'Example Mutual Fund',
            'stock_key' => 'ALPHA',
            'stock_name' => 'Alpha Industries',
            'month_label' => 'Oct-26',
            'holding_month' => '2026-10-01',
            'shares' => 100,
            'weight_pct' => 2.5,
            'value_cr' => 10,
        ]);

        $this->getJson(route('api.instrument-suggestions', ['term' => 'Alpha', 'type' => 'all']))
            ->assertOk()
            ->assertJsonCount(3, 'suggestions')
            ->assertJsonPath('suggestions.0.type', 'stock')
            ->assertJsonPath('suggestions.1.type', 'fund')
            ->assertJsonPath('suggestions.2.type', 'sector');
    }

    public function test_suggestions_validate_minimum_term_and_instrument_type(): void
    {
        $this->getJson(route('api.instrument-suggestions', ['term' => 'A']))
            ->assertUnprocessable();

        $this->getJson(route('api.instrument-suggestions', ['term' => 'ABC', 'type' => 'unknown']))
            ->assertUnprocessable();
    }
}
