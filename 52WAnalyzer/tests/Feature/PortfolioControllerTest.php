<?php

namespace Tests\Feature;

use App\Models\MutualFundHolding;
use App\Models\OhlcvBar;
use App\Models\Stock;
use App\Models\User;
use App\Services\PortfolioService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class PortfolioControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_equity_transactions_update_average_cost_and_realized_and_unrealized_returns(): void
    {
        $user = User::factory()->create();
        $stock = Stock::create([
            'symbol' => 'ACME',
            'company_name' => 'Acme Limited',
            'sector' => 'Technology',
        ]);
        $portfolio = $user->portfolios()->create([
            'name' => 'Core',
            'portfolio_type' => 'MIXED',
        ]);
        OhlcvBar::create([
            'stock_id' => $stock->id,
            'bar_date' => '2026-11-23',
            'close' => 125,
        ]);

        $this->actingAs($user)
            ->post(route('portfolio.transactions.store', $portfolio), [
                'asset_type' => 'EQUITY',
                'transaction_type' => 'BUY',
                'transaction_date' => '2026-11-20',
                'symbol' => 'ACME',
                'quantity' => 10,
                'unit_price' => 100,
                'fees' => 10,
            ])
            ->assertRedirect(route('portfolio.index', ['portfolio' => $portfolio->id]));

        $this->post(route('portfolio.transactions.store', $portfolio), [
            'asset_type' => 'EQUITY',
            'transaction_type' => 'SELL',
            'transaction_date' => '2026-11-21',
            'symbol' => 'ACME',
            'quantity' => 2,
            'unit_price' => 120,
            'fees' => 5,
        ])->assertRedirect(route('portfolio.index', ['portfolio' => $portfolio->id]));

        $report = app(PortfolioService::class)->analyze($portfolio, $user);

        $this->assertDatabaseCount('portfolio_transactions', 2);
        $this->assertSame(8.0, $report['positions'][0]['quantity']);
        $this->assertSame(101.0, $report['positions'][0]['average_cost']);
        $this->assertSame(1000.0, $report['summary']['market_value']);
        $this->assertSame(33.0, $report['summary']['realized_pnl']);
        $this->assertSame(192.0, $report['summary']['unrealized_pnl']);
        $this->assertSame(225.0, $report['summary']['total_return']);

        $this->get(route('portfolio.index', ['portfolio' => $portfolio->id]))
            ->assertOk()
            ->assertSee('Portfolio Intelligence')
            ->assertSee('ACME')
            ->assertSee('1,000.00');
    }

    public function test_user_cannot_sell_more_units_than_the_ledger_holds(): void
    {
        $user = User::factory()->create();
        $stock = Stock::create(['symbol' => 'ACME', 'company_name' => 'Acme Limited']);
        $portfolio = $user->portfolios()->create(['name' => 'Core', 'portfolio_type' => 'EQUITY']);
        $this->actingAs($user);

        $this->post(route('portfolio.transactions.store', $portfolio), [
            'asset_type' => 'EQUITY',
            'transaction_type' => 'BUY',
            'transaction_date' => '2026-11-20',
            'symbol' => $stock->symbol,
            'quantity' => 3,
            'unit_price' => 10,
        ])->assertRedirect();

        $response = $this->post(route('portfolio.transactions.store', $portfolio), [
            'asset_type' => 'EQUITY',
            'transaction_type' => 'SELL',
            'transaction_date' => '2026-11-21',
            'symbol' => $stock->symbol,
            'quantity' => 4,
            'unit_price' => 12,
        ]);

        $response->assertSessionHasErrors([
            'quantity' => 'A sale cannot exceed the units held at that date.',
        ]);
        $this->assertDatabaseCount('portfolio_transactions', 1);
    }

    public function test_portfolio_holdings_can_be_filtered_by_market_category(): void
    {
        $user = User::factory()->create();
        $portfolio = $user->portfolios()->create([
            'name' => 'ETF account',
            'portfolio_type' => 'EQUITY',
        ]);
        $etf = Stock::create([
            'symbol' => 'BANKETF',
            'company_name' => 'Mirae Asset Nifty Bank ETF',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $mainBoard = Stock::create([
            'symbol' => 'MAINBOARD',
            'company_name' => 'Main Board Ltd',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $this->actingAs($user);

        foreach ([$etf, $mainBoard] as $stock) {
            $this->post(route('portfolio.transactions.store', $portfolio), [
                'asset_type' => 'EQUITY',
                'transaction_type' => 'BUY',
                'transaction_date' => now()->toDateString(),
                'symbol' => $stock->symbol,
                'quantity' => 1,
                'unit_price' => 10,
            ])->assertRedirect();
        }

        $response = $this->get(route('portfolio.index', [
            'portfolio' => $portfolio->id,
            'market_category' => 'ETF',
        ]));

        $response->assertOk()
            ->assertSee('BANKETF')
            ->assertViewHas('report', fn (array $report): bool => count($report['positions']) === 1
                && $report['positions'][0]['symbol'] === 'BANKETF');
    }

    public function test_portfolio_uses_stock_prices_and_manual_fund_nav_for_overlap_analysis(): void
    {
        $user = User::factory()->create();
        $stock = Stock::create([
            'symbol' => 'ACME',
            'company_name' => 'Acme Limited',
            'sector' => 'Technology',
        ]);
        $portfolio = $user->portfolios()->create([
            'name' => 'Mixed account',
            'portfolio_type' => 'MIXED',
        ]);
        MutualFundHolding::create([
            'scheme_code' => 101,
            'scheme_name' => 'Example Index Fund',
            'category' => 'Index',
            'stock_id' => $stock->id,
            'stock_key' => 'FC:1001',
            'stock_name' => 'Acme Limited',
            'month_label' => 'Oct-26',
            'holding_month' => '2026-10-01',
            'shares' => 100,
            'weight_pct' => 25,
            'value_cr' => 10,
        ]);
        OhlcvBar::create([
            'stock_id' => $stock->id,
            'bar_date' => '2026-11-23',
            'close' => 20,
        ]);
        $this->actingAs($user);

        $this->post(route('portfolio.transactions.store', $portfolio), [
            'asset_type' => 'MUTUAL_FUND',
            'transaction_type' => 'BUY',
            'transaction_date' => '2026-11-20',
            'scheme_code' => 101,
            'scheme_name' => 'Example Index Fund',
            'quantity' => 10,
            'unit_price' => 10,
        ])->assertRedirect();

        $this->post(route('portfolio.transactions.store', $portfolio), [
            'asset_type' => 'EQUITY',
            'transaction_type' => 'BUY',
            'transaction_date' => '2026-11-20',
            'symbol' => 'ACME',
            'quantity' => 1,
            'unit_price' => 20,
        ])->assertRedirect();

        $this->post(route('portfolio.prices.store', $portfolio), [
            'asset_type' => 'MUTUAL_FUND',
            'instrument_key' => 'MF:CODE:101',
            'price' => 12,
            'price_date' => '2026-11-23',
        ])->assertRedirect();

        $report = app(PortfolioService::class)->analyze($portfolio, $user);

        $this->assertSame(140.0, $report['summary']['market_value']);
        $this->assertSame(120.0, $report['look_through']['matched_fund_value']);
        $this->assertSame(20.0, $report['look_through']['overlap_value']);
        $this->assertDatabaseHas('portfolio_asset_prices', [
            'user_id' => $user->id,
            'instrument_key' => 'MF:CODE:101',
            'price' => 12,
        ]);
    }

    public function test_csv_import_is_atomic_and_skips_a_repeated_file(): void
    {
        $user = User::factory()->create();
        Stock::create(['symbol' => 'ACME', 'company_name' => 'Acme Limited']);
        $portfolio = $user->portfolios()->create(['name' => 'CSV account', 'portfolio_type' => 'EQUITY']);
        $this->actingAs($user);
        $csv = "date,action,asset_type,symbol,scheme_code,scheme_name,quantity,unit_price,amount,fees,external_id,notes\n".
            "2026-11-20,BUY,EQUITY,ACME,,,2,50,,,broker-trade-1,initial purchase\n";

        $this->post(route('portfolio.imports.store', $portfolio), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ])->assertRedirect(route('portfolio.index', ['portfolio' => $portfolio->id]))
            ->assertSessionHas('success', 'Imported 1 transactions; skipped 0 duplicates.');

        $this->post(route('portfolio.imports.store', $portfolio), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ])->assertRedirect(route('portfolio.index', ['portfolio' => $portfolio->id]))
            ->assertSessionHas('success', 'Imported 0 transactions; skipped 1 duplicates.');

        $this->assertDatabaseCount('portfolio_transactions', 1);
        $this->assertDatabaseHas('portfolio_transactions', [
            'portfolio_id' => $portfolio->id,
            'external_id' => 'broker-trade-1',
            'fees' => 0,
        ]);
    }

    public function test_csv_import_rolls_back_all_rows_when_a_later_sale_is_invalid(): void
    {
        $user = User::factory()->create();
        Stock::create(['symbol' => 'ACME', 'company_name' => 'Acme Limited']);
        $portfolio = $user->portfolios()->create(['name' => 'CSV account', 'portfolio_type' => 'EQUITY']);
        $csv = "date,action,asset_type,symbol,scheme_code,scheme_name,quantity,unit_price,amount,fees,external_id,notes\n".
            "2026-11-20,BUY,EQUITY,ACME,,,2,50,,0,buy-1,\n".
            "2026-11-21,SELL,EQUITY,ACME,,,3,60,,0,sell-1,\n";

        $response = $this->actingAs($user)->post(route('portfolio.imports.store', $portfolio), [
            'file' => UploadedFile::fake()->createWithContent('invalid-ledger.csv', $csv),
        ]);

        $response->assertSessionHasErrors([
            'file' => 'A sale cannot exceed the units held at that date in CSV row 3.',
        ]);
        $this->assertDatabaseCount('portfolio_transactions', 0);
    }

    public function test_csv_import_reports_an_unknown_stock_symbol_without_persisting_rows(): void
    {
        $user = User::factory()->create();
        $portfolio = $user->portfolios()->create(['name' => 'CSV account', 'portfolio_type' => 'EQUITY']);
        $csv = "date,action,asset_type,symbol,quantity,unit_price\n".
            "2026-11-20,BUY,EQUITY,UNKNOWN,2,50\n";

        $response = $this->actingAs($user)->post(route('portfolio.imports.store', $portfolio), [
            'file' => UploadedFile::fake()->createWithContent('unknown-stock.csv', $csv),
        ]);

        $response->assertSessionHasErrors([
            'file' => 'CSV row 2: The stock symbol is not in the stock database.',
        ]);
        $this->assertDatabaseCount('portfolio_transactions', 0);
    }

    public function test_price_csv_updates_held_fund_nav_and_rejects_unheld_assets(): void
    {
        $user = User::factory()->create();
        $portfolio = $user->portfolios()->create(['name' => 'Fund account', 'portfolio_type' => 'MUTUAL_FUND']);
        $this->actingAs($user)
            ->post(route('portfolio.transactions.store', $portfolio), [
                'asset_type' => 'MUTUAL_FUND',
                'transaction_type' => 'BUY',
                'transaction_date' => '2026-11-20',
                'scheme_code' => 101,
                'scheme_name' => 'Example Index Fund',
                'quantity' => 10,
                'unit_price' => 10,
            ])
            ->assertRedirect();

        $this->post(route('portfolio.prices.imports.store', $portfolio), [
            'file' => UploadedFile::fake()->createWithContent(
                'fund-nav.csv',
                "asset_type,symbol,scheme_code,scheme_name,price,price_date\n".
                "MUTUAL_FUND,,101,Example Index Fund,12,2026-11-23\n"
            ),
        ])->assertRedirect(route('portfolio.index', ['portfolio' => $portfolio->id]))
            ->assertSessionHas('success', 'Imported 1 current price/NAV rows.');

        $this->post(route('portfolio.transactions.store', $portfolio), [
            'asset_type' => 'MUTUAL_FUND',
            'transaction_type' => 'BUY',
            'transaction_date' => '2026-11-20',
            'scheme_code' => 202,
            'scheme_name' => 'Second Fund',
            'quantity' => 1,
            'unit_price' => 10,
        ])->assertRedirect();

        $this->post(route('portfolio.prices.imports.store', $portfolio), [
            'file' => UploadedFile::fake()->createWithContent(
                'unheld-nav.csv',
                "asset_type,symbol,scheme_code,scheme_name,price,price_date\n".
                "MUTUAL_FUND,,202,Second Fund,21,2026-11-23\n".
                "MUTUAL_FUND,,999,Unheld Fund,12,2026-11-23\n"
            ),
        ])->assertSessionHasErrors([
            'file' => 'Price provided for an asset not currently held in this portfolio: Unheld Fund.',
        ]);

        $this->post(route('portfolio.prices.imports.store', $portfolio), [
            'file' => UploadedFile::fake()->createWithContent(
                'duplicate-nav.csv',
                "asset_type,symbol,scheme_code,scheme_name,price,price_date\n".
                "MUTUAL_FUND,,101,Example Index Fund,12,2026-11-23\n".
                "MUTUAL_FUND,,101,Example Index Fund,13,2026-11-23\n"
            ),
        ])->assertSessionHasErrors([
            'file' => 'Price CSV row 3 repeats an asset already listed in this file.',
        ]);

        $this->assertDatabaseCount('portfolio_asset_prices', 1);
        $this->assertSame(
            120.0,
            app(PortfolioService::class)->analyze($portfolio, $user)['summary']['market_value']
        );
    }

    public function test_user_cannot_delete_another_users_portfolio(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $portfolio = $owner->portfolios()->create(['name' => 'Private', 'portfolio_type' => 'MIXED']);

        $response = $this->actingAs($otherUser)
            ->delete(route('portfolio.destroy', $portfolio));

        $response->assertNotFound();
        $this->assertModelExists($portfolio);

        $this->get(route('portfolio.index', ['portfolio' => $portfolio->id]))
            ->assertNotFound();
    }
}
