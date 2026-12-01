<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\User;
use App\Services\FundFlows\FundFlowBuilder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FundFlowSignalsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const AUG = '2026-08-01';

    private const SEP = '2026-09-01';

    private const OCT = '2026-10-01';

    public function test_flows_measure_shares_not_weights_and_classify_each_move(): void
    {
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:1', self::SEP, 1000, weight: 2.0);
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:1', self::OCT, 1000, weight: 3.5);
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:2', self::SEP, 1000);
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:2', self::OCT, 1300);
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:3', self::SEP, 1000);
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:3', self::OCT, 600);
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:4', self::SEP, 1000);
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:5', self::OCT, 500);

        app(FundFlowBuilder::class)->rebuild();

        $this->assertSame(
            ['FC:1' => 'hold', 'FC:2' => 'add', 'FC:3' => 'trim', 'FC:4' => 'exit', 'FC:5' => 'new'],
            DB::table('mutual_fund_flows')->orderBy('stock_key')->pluck('action', 'stock_key')->all()
        );
        $this->assertSame(300, (int) DB::table('mutual_fund_flows')->where('stock_key', 'FC:2')->value('share_change'));
    }

    public function test_a_bonus_issue_is_not_mistaken_for_buying(): void
    {
        foreach (['One', 'Two', 'Three', 'Four'] as $index => $name) {
            $this->hold("{$name} Fund", "{$name} MF", 'FC:10', self::SEP, 1000 * ($index + 1));
            $this->hold("{$name} Fund", "{$name} MF", 'FC:10', self::OCT, 2000 * ($index + 1));
        }

        app(FundFlowBuilder::class)->rebuild();

        $this->assertSame(['hold'], DB::table('mutual_fund_flows')->distinct()->pluck('action')->all());
        $this->assertEquals(2.0, (float) DB::table('mutual_fund_flows')->value('split_factor'));
    }

    public function test_rupee_values_use_the_market_close_not_each_funds_reported_value(): void
    {
        $stock = Stock::create(['symbol' => 'PRICED', 'company_name' => 'Priced Ltd', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        DB::table('ohlcv_bars')->insert([
            ['stock_id' => $stock->id, 'bar_date' => '2026-10-15', 'open' => 90, 'high' => 92, 'low' => 89, 'close' => 90, 'volume' => 1000, 'source' => 'test'],
            ['stock_id' => $stock->id, 'bar_date' => '2026-10-30', 'open' => 99, 'high' => 101, 'low' => 98, 'close' => 100, 'volume' => 1000, 'source' => 'test'],
        ]);
        // Funds report values worked out from an out-of-date fund size: 2x and 0.5x the real price.
        $this->hold('Stale Fund', 'Stale MF', 'FC:1', self::SEP, 1_000_000, stockId: $stock->id, name: 'Priced Ltd');
        DB::table('mutual_fund_holdings')->where('scheme_name', 'Stale Fund')->update(['value_cr' => 20]);
        $this->hold('Stale Fund', 'Stale MF', 'FC:1', self::OCT, 2_000_000, stockId: $stock->id, name: 'Priced Ltd');
        DB::table('mutual_fund_holdings')->where('scheme_name', 'Stale Fund')->where('holding_month', self::OCT)->update(['value_cr' => 40]);
        $this->hold('Unlinked One', 'One MF', 'FC:2', self::SEP, 100);
        $this->hold('Unlinked One', 'One MF', 'FC:2', self::OCT, 300);

        app(FundFlowBuilder::class)->rebuild();

        // 1,000,000 shares bought at the 30 Oct close of ₹100 = ₹10 crore; holding 2,000,000 = ₹20 crore.
        $priced = DB::table('mutual_fund_flows')->where('stock_key', 'FC:1')->first();
        $this->assertEquals([10.0, 20.0], [(float) $priced->flow_value_cr, (float) $priced->value_cr]);
        // Without a market price the fund-reported value is the fallback: ₹3 crore for 300 shares, so 200 more = ₹2 crore.
        $this->assertEquals(2.0, (float) DB::table('mutual_fund_flows')->where('stock_key', 'FC:2')->value('flow_value_cr'));
    }

    public function test_missing_and_newly_launched_schemes_do_not_create_false_signals(): void
    {
        $this->hold('Steady Fund', 'Steady MF', 'FC:1', self::SEP, 100);
        $this->hold('Steady Fund', 'Steady MF', 'FC:1', self::OCT, 100);
        $this->hold('Not Exported Fund', 'Gone MF', 'FC:1', self::SEP, 100);
        $this->hold('Brand New Fund', 'Fresh MF', 'FC:1', self::OCT, 100);

        app(FundFlowBuilder::class)->rebuild();

        $this->assertSame(
            ['Brand New Fund' => 'launch', 'Steady Fund' => 'hold'],
            DB::table('mutual_fund_flows')->orderBy('scheme_name')->pluck('action', 'scheme_name')->all()
        );
    }

    public function test_index_funds_and_etfs_are_treated_as_passive(): void
    {
        $this->assertTrue(FundFlowBuilder::isPassive('HDFC NIFTY Midcap 150 ETF', 'Mid Cap'));
        $this->assertTrue(FundFlowBuilder::isPassive('Navi ELSS Tax Saver Nifty 50 Index Fund-Reg(G)', 'ELSS (Tax Saver)'));
        $this->assertTrue(FundFlowBuilder::isPassive('Anything', 'Index Funds / ETFs'));
        $this->assertFalse(FundFlowBuilder::isPassive('Helios Small Cap Fund-Reg(G)', 'Small Cap'));
    }

    public function test_the_basket_shows_what_each_chosen_house_did_and_flags_going_against_the_crowd(): void
    {
        $stock = Stock::create(['symbol' => 'BASKETCO', 'company_name' => 'Basket Co Ltd', 'series' => 'EQ', 'asset_class' => 'EQUITY', 'sector' => 'Chemicals']);
        $this->hold('Helios Small Cap Fund', 'Helios Mutual Fund', 'FC:1', self::OCT, 500, stockId: $stock->id, name: 'Basket Co Ltd');
        $this->hold('Helios Small Cap Fund', 'Helios Mutual Fund', 'FC:9', self::SEP, 100);
        $this->hold('Helios Small Cap Fund', 'Helios Mutual Fund', 'FC:9', self::OCT, 100);
        $this->hold('HDFC Small Cap Fund', 'HDFC Mutual Fund', 'FC:1', self::SEP, 1000, stockId: $stock->id, name: 'Basket Co Ltd');
        $this->hold('HDFC Small Cap Fund', 'HDFC Mutual Fund', 'FC:1', self::OCT, 1500, stockId: $stock->id, name: 'Basket Co Ltd');
        foreach (['Other One', 'Other Two'] as $other) {
            $this->hold("{$other} Small Cap Fund", "{$other} MF", 'FC:1', self::SEP, 1000, stockId: $stock->id, name: 'Basket Co Ltd');
            $this->hold("{$other} Small Cap Fund", "{$other} MF", 'FC:1', self::OCT, 400, stockId: $stock->id, name: 'Basket Co Ltd');
        }
        app(FundFlowBuilder::class)->rebuild();

        $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.signals', ['view' => 'basket', 'amcs' => ['Helios Mutual Fund', 'HDFC Mutual Fund'], 'category' => 'Small Cap', 'periods' => 1]))
            ->assertOk()
            ->assertSeeInOrder(['Basket Co Ltd', '2 of 2', 'New', 'Buying', '+50.0%'])
            ->assertSee('0 buying')
            ->assertSee('2 selling')
            ->assertSee('Against the crowd');
    }

    public function test_unusual_buying_flags_a_stock_most_holders_bought_and_hides_ipo_allotments(): void
    {
        for ($stock = 1; $stock <= 15; $stock++) {
            for ($scheme = 1; $scheme <= 5; $scheme++) {
                $this->hold("Scheme {$scheme}", "House {$scheme}", "FC:{$stock}", self::SEP, 1000, name: "Quiet Stock {$stock}");
                $this->hold("Scheme {$scheme}", "House {$scheme}", "FC:{$stock}", self::OCT, 1000, name: "Quiet Stock {$stock}");
            }
        }
        for ($scheme = 1; $scheme <= 6; $scheme++) {
            $this->hold("Scheme {$scheme}", "House {$scheme}", 'FC:99', self::SEP, 1000, name: 'Crowded Buy Ltd');
            $this->hold("Scheme {$scheme}", "House {$scheme}", 'FC:99', self::OCT, 1300 + $scheme * 70, name: 'Crowded Buy Ltd');
            $this->hold("Scheme {$scheme}", "House {$scheme}", 'FC:77', self::OCT, 800, name: 'Fresh Listing Ltd');
        }
        app(FundFlowBuilder::class)->rebuild();
        $user = User::factory()->subscribed('ELITE')->create();

        $this->actingAs($user)->get(route('mutual-funds.signals', ['view' => 'unusual']))
            ->assertOk()
            ->assertSee('Crowded Buy Ltd')
            ->assertSee('100% of its holders were net buyers')
            ->assertDontSee('Quiet Stock 3')
            ->assertDontSee('Fresh Listing Ltd');

        $this->actingAs($user)->get(route('mutual-funds.signals', ['view' => 'entries']))->assertOk()->assertDontSee('Fresh Listing Ltd');
        $this->actingAs($user)->get(route('mutual-funds.signals', ['view' => 'entries', 'listings' => 1]))
            ->assertOk()
            ->assertSee('Fresh Listing Ltd')
            ->assertSee('IPO / new listing');
    }

    public function test_entries_streaks_and_breadth_find_conviction_buying(): void
    {
        // Each fund adds a different amount, as real funds do (identical ratios would look like a bonus issue).
        foreach (['First' => 10, 'Second' => 25, 'Third' => 40] as $house => $extra) {
            $this->hold("{$house} Flexi Fund", "{$house} MF", 'FC:5', self::AUG, 100, name: 'Steady Climber Ltd');
            $this->hold("{$house} Flexi Fund", "{$house} MF", 'FC:5', self::SEP, 100 + $extra, name: 'Steady Climber Ltd');
            $this->hold("{$house} Flexi Fund", "{$house} MF", 'FC:5', self::OCT, 100 + $extra * 2 + 7, name: 'Steady Climber Ltd');
        }
        foreach (['Fourth', 'Fifth'] as $house) {
            $this->hold("{$house} Flexi Fund", "{$house} MF", 'FC:9', self::AUG, 100);
            $this->hold("{$house} Flexi Fund", "{$house} MF", 'FC:9', self::SEP, 100);
            $this->hold("{$house} Flexi Fund", "{$house} MF", 'FC:9', self::OCT, 100);
            $this->hold("{$house} Flexi Fund", "{$house} MF", 'FC:5', self::OCT, 50, name: 'Steady Climber Ltd');
        }
        app(FundFlowBuilder::class)->rebuild();
        $user = User::factory()->subscribed('ELITE')->create();

        $this->actingAs($user)->get(route('mutual-funds.signals', ['view' => 'entries']))
            ->assertOk()
            ->assertSeeInOrder(['Steady Climber Ltd', '2', 'Fourth MF, Fifth MF']);

        $this->actingAs($user)->get(route('mutual-funds.signals', ['view' => 'streaks']))
            ->assertOk()
            ->assertSeeInOrder(['Steady Climber Ltd', '2 of 2']);

        $this->actingAs($user)->get(route('mutual-funds.signals', ['view' => 'breadth', 'periods' => 2]))
            ->assertOk()
            ->assertSeeInOrder(['Steady Climber Ltd', '3', '5', '+2']);
    }

    public function test_clicking_a_count_lists_the_schemes_behind_it(): void
    {
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:1', self::SEP, 1000, weight: 2.0, name: 'Clicked Co Ltd');
        $this->hold('Alpha Small Cap Fund', 'Alpha MF', 'FC:1', self::OCT, 1400, weight: 2.6, name: 'Clicked Co Ltd');
        $this->hold('Beta Small Cap Fund', 'Beta MF', 'FC:1', self::OCT, 300, name: 'Clicked Co Ltd');
        $this->hold('Beta Small Cap Fund', 'Beta MF', 'FC:2', self::SEP, 300);
        $this->hold('Gamma Small Cap Fund', 'Gamma MF', 'FC:1', self::SEP, 900, name: 'Clicked Co Ltd');
        $this->hold('Gamma Small Cap Fund', 'Gamma MF', 'FC:2', self::OCT, 500);
        app(FundFlowBuilder::class)->rebuild();
        $user = User::factory()->subscribed('ELITE')->create();

        $this->actingAs($user)->get(route('mutual-funds.signals', ['view' => 'entries']))
            ->assertOk()
            ->assertSee('data-schemes', false)
            ->assertSee('data-stock-key="FC:1"', false);

        $schemes = $this->actingAs($user)->getJson(route('mutual-funds.signals.schemes', ['stock_key' => 'FC:1', 'from' => self::OCT, 'to' => self::OCT]))
            ->assertOk()
            ->assertJsonPath('data.stock.name', 'Clicked Co Ltd')
            ->assertJsonPath('data.period.from', 'Sep-26')
            ->assertJsonPath('data.period.to', 'Oct-26')
            ->json('data.schemes');
        $this->assertEqualsCanonicalizing(
            ['Alpha Small Cap Fund' => 'Buying', 'Beta Small Cap Fund' => 'New', 'Gamma Small Cap Fund' => 'Exited'],
            collect($schemes)->pluck('stance', 'scheme')->all()
        );
        $alpha = collect($schemes)->firstWhere('scheme', 'Alpha Small Cap Fund');
        $this->assertEquals([1000, 1400, 40, 2, 2.6], [$alpha['start_shares'], $alpha['end_shares'], $alpha['change_pct'], $alpha['start_weight'], $alpha['end_weight']]);

        $this->actingAs($user)->getJson(route('mutual-funds.signals.schemes', ['stock_key' => 'FC:1', 'from' => self::OCT, 'to' => self::OCT, 'amcs' => ['Alpha MF']]))
            ->assertOk()->assertJsonCount(1, 'data.schemes')->assertJsonPath('data.schemes.0.scheme', 'Alpha Small Cap Fund');
        $this->actingAs($user)->getJson(route('mutual-funds.signals.schemes', ['stock_key' => 'FC:1', 'from' => self::OCT, 'to' => self::OCT, 'amcs' => ['Alpha MF'], 'exclude_amcs' => 1]))
            ->assertOk()->assertJsonCount(2, 'data.schemes');
        $this->actingAs($user)->getJson(route('mutual-funds.signals.schemes', ['stock_key' => 'FC:1', 'from' => '2026-01-01', 'to' => self::OCT]))
            ->assertUnprocessable();
        auth()->forgetGuards();
        $this->getJson(route('mutual-funds.signals.schemes', ['stock_key' => 'FC:1', 'from' => self::OCT, 'to' => self::OCT]))->assertUnauthorized();
    }

    public function test_sector_shifts_show_where_fund_money_is_rotating(): void
    {
        $health = Stock::create(['symbol' => 'HEALCO', 'company_name' => 'Heal Co Ltd', 'series' => 'EQ', 'asset_class' => 'EQUITY', 'sector' => 'Healthcare']);
        $tech = Stock::create(['symbol' => 'TECHCO', 'company_name' => 'Tech Co Ltd', 'series' => 'EQ', 'asset_class' => 'EQUITY', 'sector' => 'Information Technology']);
        // Healthcare: sold in September, bought back harder in October.
        foreach (['Alpha' => [1000, 800, 1200], 'Beta' => [2000, 1700, 2500]] as $house => $shares) {
            foreach ([self::AUG, self::SEP, self::OCT] as $index => $month) {
                $this->hold("{$house} Small Cap Fund", "{$house} MF", 'FC:1', $month, $shares[$index], stockId: $health->id, name: 'Heal Co Ltd');
            }
        }
        // IT: bought every month.
        foreach (['Gamma' => [1000, 1100, 1300], 'Delta' => [500, 560, 700]] as $house => $shares) {
            foreach ([self::AUG, self::SEP, self::OCT] as $index => $month) {
                $this->hold("{$house} Small Cap Fund", "{$house} MF", 'FC:2', $month, $shares[$index], stockId: $tech->id, name: 'Tech Co Ltd');
            }
        }
        $this->hold('Gamma Small Cap Fund', 'Gamma MF', 'FC:3', self::SEP, 100, name: 'Mystery Ltd');
        $this->hold('Gamma Small Cap Fund', 'Gamma MF', 'FC:3', self::OCT, 300, name: 'Mystery Ltd');
        app(FundFlowBuilder::class)->rebuild();
        $user = User::factory()->subscribed('ELITE')->create();

        // Net buying over Sep–Oct at ₹1 lakh a share: Healthcare −₹5 cr then +₹12 cr; IT +₹1.6 cr then +₹3.4 cr.
        $this->actingAs($user)->get(route('mutual-funds.signals', ['view' => 'sectors', 'periods' => 2]))
            ->assertOk()
            ->assertSeeInOrder(['Healthcare', 'Rotating in', '+₹7.0 cr', 'Information Technology', 'Steady buying', '+₹5.0 cr', 'Unclassified'])
            ->assertSee('data-sector="Healthcare"', false);

        $this->actingAs($user)->getJson(route('mutual-funds.signals.sector', ['sector' => 'Healthcare', 'periods' => 2]))
            ->assertOk()
            ->assertJsonPath('data.period.from', 'Aug-26')
            ->assertJsonPath('data.stocks.0.symbol', 'HEALCO')
            ->assertJsonPath('data.stocks.0.buyers', 2)
            ->assertJsonPath('data.stocks.0.sellers', 2)
            ->assertJsonPath('data.stocks.0.flow_value_cr', 7);

        // Only the chosen fund houses: Gamma alone bought IT and the unclassified stock.
        $this->actingAs($user)->get(route('mutual-funds.signals', ['view' => 'sectors', 'periods' => 2, 'amcs' => ['Gamma MF']]))
            ->assertOk()
            ->assertSee('Information Technology')
            ->assertDontSee('data-sector="Healthcare"', false);
    }

    public function test_the_page_validates_choices_and_needs_a_sign_in(): void
    {
        $this->hold('Only Fund', 'Only MF', 'FC:1', self::SEP, 100);
        $this->hold('Only Fund', 'Only MF', 'FC:1', self::OCT, 100);
        app(FundFlowBuilder::class)->rebuild();

        $this->get(route('mutual-funds.signals'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.signals', ['view' => 'basket', 'amcs' => ['Only MF', 'Only MF', 'Only MF', 'Only MF', 'Only MF', 'Only MF']]))
            ->assertSessionHasErrors('amcs');

        $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('mutual-funds.signals', ['view' => 'basket']))
            ->assertOk()
            ->assertSee('Choose fund houses above');
    }

    public function test_the_import_command_rebuilds_the_flows(): void
    {
        $this->hold('Steady Fund', 'Steady MF', 'FC:1', self::SEP, 100);
        $this->hold('Steady Fund', 'Steady MF', 'FC:1', self::OCT, 120);

        $this->artisan('mutual-funds:build-flows')->assertSuccessful();

        $this->assertSame('add', DB::table('mutual_fund_flows')->value('action'));
    }

    private function hold(string $scheme, string $amc, string $stockKey, string $month, int $shares, float $weight = 1.0, ?int $stockId = null, ?string $name = null): void
    {
        DB::table('mutual_fund_holdings')->insert([
            'scheme_code' => crc32($scheme) % 100000,
            'scheme_name' => $scheme,
            'category' => str_contains($scheme, 'Flexi') ? 'Flexi Cap' : 'Small Cap',
            'amc' => $amc,
            'stock_id' => $stockId,
            'stock_key' => $stockKey,
            'stock_name' => $name ?? "Stock {$stockKey}",
            'month_label' => date('M-y', strtotime($month)),
            'holding_month' => $month,
            'shares' => $shares,
            'weight_pct' => $weight,
            'value_cr' => $shares / 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
