<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class HomeAndPlansTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_visitors_see_the_plans_and_prices_on_the_home_page(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Start my free trial')
            ->assertSee('Starter Trader')
            ->assertSee('Pro Swing Trader')
            ->assertSee('Elite Algo Trader')
            ->assertSee('₹999')
            ->assertSee('₹2,499')
            ->assertSee('₹4,999')
            ->assertSee('for information only');
    }

    public function test_the_home_page_can_show_yearly_prices(): void
    {
        $this->get('/?billing=ANNUAL')->assertOk()->assertSee('₹7,999')->assertSee('₹39,999')->assertSee('/ year');
    }

    public function test_signed_in_users_go_straight_to_their_dashboard(): void
    {
        $this->actingAs(User::factory()->subscribed('PRO')->create())->get('/')->assertRedirect(route('dashboard'));
    }

    public function test_plan_prices_come_from_one_place_for_the_pricing_page_and_checkout(): void
    {
        config(['plans.plans.PRO.monthly' => 1234]);

        $this->get(route('pricing.index'))->assertOk()->assertSee('1,234');

        $user = User::factory()->create();
        $this->actingAs($user)->get(route('pricing.checkout', ['tier' => 'PRO', 'billing' => 'MONTHLY']))
            ->assertOk()
            ->assertSee('1,234');
    }

    public function test_choosing_a_plan_as_a_guest_returns_to_checkout_after_signing_in(): void
    {
        $user = User::factory()->subscribed('STARTER')->create(['password' => 'secret-pass']);
        $checkout = route('pricing.checkout', ['tier' => 'PRO', 'billing' => 'ANNUAL']);

        $this->get($checkout)->assertRedirect(route('register'));
        $location = (string) $this->post(route('login.post'), ['email' => $user->email, 'password' => 'secret-pass'])->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(route('pricing.checkout'), strtok($location, '?'));
        $this->assertSame(['PRO', 'ANNUAL'], [$query['tier'], $query['billing']]);
    }

    public function test_a_trial_user_is_told_how_long_is_left_and_where_to_choose_a_plan(): void
    {
        $user = User::factory()->onTrial()->create();
        $user->forceFill(['trial_ends_at' => now()->addDays(2)->addHour()])->save();

        $this->actingAs($user)->get(route('profile'))
            ->assertOk()
            ->assertSee('Your free trial ends in 3 days', false)
            ->assertSee('Choose a plan');
    }

    public function test_a_plan_that_is_about_to_end_shows_a_renewal_reminder(): void
    {
        $user = User::factory()->subscribed('PRO')->create();
        $user->forceFill(['subscription_ends_at' => now()->addDays(3)->addHour()])->save();

        $this->actingAs($user)->get(route('profile'))->assertOk()->assertSee('Your PRO plan ends in 4 days')->assertSee('Renew now');
    }

    public function test_an_ended_plan_or_trial_asks_the_user_to_choose_a_plan(): void
    {
        $lapsed = User::factory()->subscribed('PRO')->create();
        $lapsed->forceFill(['subscription_ends_at' => now()->subDay()])->save();
        $this->actingAs($lapsed)->get(route('profile'))->assertOk()->assertSee('Your plan has ended');

        $trialOver = User::factory()->create();
        $trialOver->forceFill(['trial_ends_at' => now()->subDay(), 'role' => 'guest'])->save();
        $this->actingAs($trialOver)->get(route('profile'))->assertOk()->assertSee('Your free trial has ended');
    }

    public function test_healthy_plans_and_admins_see_no_banner_and_elite_has_no_upgrade_button(): void
    {
        $this->actingAs(User::factory()->subscribed('ELITE')->create())->get(route('profile'))
            ->assertOk()
            ->assertDontSee('⏳')
            ->assertDontSee('⚡ Upgrade');

        $this->actingAs(User::factory()->create(['role' => 'admin', 'subscription_tier' => 'ELITE', 'subscription_status' => 'ACTIVE', 'subscription_ends_at' => now()->addDays(2)]))
            ->get(route('profile'))->assertOk()->assertDontSee('⏳');
    }

    public function test_the_upgrade_button_shows_for_everyone_who_is_not_on_elite(): void
    {
        $this->actingAs(User::factory()->subscribed('STARTER')->create())->get(route('profile'))->assertOk()->assertSee('⚡ Upgrade');
    }
}
