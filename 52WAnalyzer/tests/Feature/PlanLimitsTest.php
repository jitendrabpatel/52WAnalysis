<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Research\ReportAllowance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlanLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_plan_opens_its_monthly_number_of_company_reports(): void
    {
        $symbols = ['AAA', 'BBB', 'CCC', 'DDD', 'EEE', 'FFF'];
        foreach ($symbols as $symbol) {
            DB::table('stocks')->insert(['symbol' => $symbol, 'company_name' => "{$symbol} Limited", 'series' => 'EQ', 'is_active' => true]);
        }
        $starter = User::factory()->subscribed('STARTER')->create();

        $this->actingAs($starter)->get(route('research.show', 'AAA'))
            ->assertOk()
            ->assertSeeText('Opening it uses 1 of your 5 company reports');

        foreach (array_slice($symbols, 0, 5) as $symbol) {
            $this->actingAs($starter)->post(route('research.open', $symbol))->assertRedirect(route('research.show', $symbol));
        }
        // Re-opening a report already opened this month is free.
        $this->actingAs($starter)->post(route('research.open', 'AAA'))->assertRedirect(route('research.show', 'AAA'));
        $this->assertSame(5, DB::table('report_unlocks')->where('user_id', $starter->id)->count());

        // The sixth stock is refused until next month or an upgrade.
        $this->actingAs($starter)->post(route('research.open', 'FFF'))->assertSessionHas('error');
        $this->actingAs($starter)->get(route('research.show', 'FFF'))->assertSeeText('You have used all 5 company reports');
        $this->actingAs($starter)->get(route('research.download', 'FFF'))->assertRedirect(route('research.show', 'FFF'));

        $this->assertSame(10, app(ReportAllowance::class)->monthlyLimit(User::factory()->subscribed('PRO')->create()));
        $this->assertSame(30, app(ReportAllowance::class)->monthlyLimit(User::factory()->subscribed('ELITE')->create()));
        $this->assertNull(app(ReportAllowance::class)->monthlyLimit(User::factory()->create(['role' => 'admin'])));
    }

    public function test_mf_trends_and_the_fund_flow_tracker_are_split_across_plans(): void
    {
        $starter = User::factory()->subscribed('STARTER')->create();
        $investor = User::factory()->subscribed('PRO')->create();

        // Starter: MF Trends without the advanced filters, and no Fund Flow Tracker.
        $this->actingAs($starter)->get(route('mutual-funds.index', ['smart_filter' => 'positive', 'holding_change_min' => 5]))
            ->assertOk()
            ->assertViewHas('fullAccess', false)
            ->assertViewHas('holdingChangeMin', null)
            ->assertViewHas('smartFilter', '')
            ->assertDontSee('name="holding_change_min"', false);
        $this->actingAs($starter)->get(route('mutual-funds.signals'))->assertRedirect();

        // Investor: full MF Trends and the core tracker views; advanced views lead to the plans page.
        $this->actingAs($investor)->get(route('mutual-funds.index'))->assertOk()->assertViewHas('fullAccess', true);
        $this->actingAs($investor)->get(route('mutual-funds.signals', ['view' => 'unusual']))
            ->assertOk()
            ->assertViewHas('advanced', false);
        $this->actingAs($investor)->get(route('mutual-funds.signals', ['view' => 'basket']))
            ->assertRedirect(route('pricing.index', ['required_tier' => 'ELITE']));
        $this->actingAs($investor)->getJson(route('mutual-funds.signals.sector', ['sector' => 'Banks']))->assertStatus(302);
    }

    public function test_no_plan_downloads_raw_market_data(): void
    {
        $elite = User::factory()->subscribed('ELITE')->create();

        $this->actingAs($elite)->get(route('date-matrix.export'))->assertRedirect(route('dashboard'));
        $this->actingAs($elite)->get(route('re-emergence.export'))->assertRedirect(route('dashboard'));
        $this->actingAs($elite)->get(route('volume-gainers.index'))->assertOk()->assertDontSee('data-table-export="csv"', false);

        $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('volume-gainers.index'))->assertOk();
    }

    public function test_the_pricing_page_sells_the_three_plans_without_advice_or_downloads(): void
    {
        $this->get(route('pricing.index'))
            ->assertOk()
            ->assertSee('₹500')
            ->assertSee('₹1,000')
            ->assertSee('₹2,000')
            ->assertSeeText('Company analysis reports (financials, forensic checks, annual reports and calls): 5 a month')
            ->assertSeeText('Company analysis reports (financials, forensic checks, annual reports and calls): 30 a month')
            ->assertSeeText('Breakout Scanner (trend, volume & liquidity data)')
            ->assertDontSeeText('JSON Downloads')
            ->assertDontSeeText('Trade Candidates');
    }
}
