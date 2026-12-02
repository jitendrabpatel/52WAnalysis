<?php

namespace Tests\Feature;

use App\Models\OhlcvBar;
use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\User;
use App\Services\FundFlows\FundFlowBuilder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockDeepDiveTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_report_adds_position_risk_fund_flow_and_sector_detail_for_a_holding(): void
    {
        $user = User::factory()->subscribed('ELITE')->create();
        $stock = $this->stockWithPrices('DEEPCO', 'Deep Co Limited', 'Capital Goods', 100, 1.0);
        $peer = $this->stockWithPrices('PEERCO', 'Peer Co Limited', 'Capital Goods', 100, 0.2);
        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Main', 'portfolio_type' => 'EQUITY', 'currency' => 'INR']);
        PortfolioTransaction::create([
            'portfolio_id' => $portfolio->id, 'stock_id' => $stock->id, 'asset_type' => 'EQUITY', 'transaction_type' => 'BUY', 'instrument_key' => 'STOCK:'.$stock->id,
            'instrument_name' => 'Deep Co Limited', 'symbol' => 'DEEPCO', 'transaction_date' => now()->subDays(40)->toDateString(), 'quantity' => 50, 'unit_price' => 100, 'amount' => 5000,
        ]);

        // Funds add to Deep Co in both September and October; one fund buys the peer in October.
        foreach (['Alpha' => [1000, 1300, 1700], 'Beta' => [500, 610, 800], 'Gamma' => [800, 950, 1210]] as $house => $shares) {
            foreach (['2026-08-01', '2026-09-01', '2026-10-01'] as $index => $month) {
                $this->hold("{$house} Flexi Fund", "{$house} MF", $stock, $month, $shares[$index]);
            }
        }
        $this->hold('Alpha Flexi Fund', 'Alpha MF', $peer, '2026-10-01', 400);
        app(FundFlowBuilder::class)->rebuild();

        $this->actingAs($user)->get(route('insights.stock', ['stock' => 'DEEPCO', 'portfolio' => $portfolio->id]))
            ->assertOk()
            ->assertSee('What to watch')
            ->assertSee('Actively managed funds were net buyers for 2 months in a row.')
            ->assertSee('Held since')
            ->assertSee('Time to sell it all')
            ->assertSee('Risk &amp; price levels', false)
            ->assertSee('Typical daily move')
            ->assertSee('Fund buying &amp; selling, month by month', false)
            ->assertSeeInOrder(['Oct-26', '3', 'Sep-26'])
            ->assertSee('Biggest buyers in Oct-26')
            ->assertSee('Alpha Flexi Fund')
            ->assertSee('Sector context')
            ->assertSee('Rank in sector')
            ->assertSeeInOrder(['Peers funds bought most this month', 'Peer Co Limited'])
            ->assertSee('None. This is your only Capital Goods holding.');

        // Fund flows are an Elite feature: other plans get the price, risk and sector detail without them.
        $this->actingAs(User::factory()->subscribed('PRO')->create())->get(route('insights.stock', 'DEEPCO'))
            ->assertOk()
            ->assertSee('Typical daily move')
            ->assertSee('Rank in sector')
            ->assertSee('Comes with the Elite plan')
            ->assertDontSee('Actively managed funds were net buyers')
            ->assertDontSee('Biggest buyers in Oct-26')
            ->assertDontSee('Alpha Flexi Fund')
            ->assertDontSee('Peers funds bought most this month')
            ->assertDontSee('Fund houses: ');
    }

    public function test_the_detail_explains_missing_data_instead_of_failing(): void
    {
        $stock = Stock::create(['symbol' => 'BARECO', 'company_name' => 'Bare Co Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);

        $this->actingAs(User::factory()->subscribed('ELITE')->create())->get(route('insights.stock', $stock->symbol))
            ->assertOk()
            ->assertSee('Not enough price history yet')
            ->assertSee('No actively managed fund has held this stock')
            ->assertSee('no official sector classification yet')
            ->assertDontSee('Held since');
    }

    private function stockWithPrices(string $symbol, string $name, string $sector, float $start, float $dailyStep): Stock
    {
        $stock = Stock::create(['symbol' => $symbol, 'company_name' => $name, 'series' => 'EQ', 'asset_class' => 'EQUITY', 'sector' => $sector]);
        foreach (range(0, 39) as $day) {
            $close = $start + $day * $dailyStep + ($day % 3) * 0.5;
            OhlcvBar::create(['stock_id' => $stock->id, 'bar_date' => now()->subDays(39 - $day)->toDateString(), 'open' => $close, 'high' => $close + 1, 'low' => $close - 1, 'close' => $close, 'volume' => 10_000, 'source' => 'T']);
        }

        return $stock;
    }

    private function hold(string $scheme, string $amc, Stock $stock, string $month, int $shares): void
    {
        DB::table('mutual_fund_holdings')->insert([
            'scheme_code' => crc32($scheme) % 100000, 'scheme_name' => $scheme, 'category' => 'Flexi Cap', 'amc' => $amc, 'stock_id' => $stock->id,
            'stock_key' => 'FC:'.$stock->id, 'stock_name' => $stock->company_name, 'month_label' => date('M-y', strtotime($month)), 'holding_month' => $month,
            'shares' => $shares * 1000, 'weight_pct' => 1, 'value_cr' => $shares / 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
