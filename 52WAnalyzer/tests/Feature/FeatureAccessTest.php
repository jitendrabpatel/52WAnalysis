<?php

namespace Tests\Feature;

use App\Models\FeatureAccessSetting;
use App\Models\User;
use App\Services\FeatureAccess;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FeatureAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    private FeatureAccess $access;

    protected function setUp(): void
    {
        parent::setUp();

        $this->access = app(FeatureAccess::class);
    }

    public function test_users_are_sorted_into_the_expected_categories(): void
    {
        $this->assertSame('guest', $this->access->categoryFor(null));
        $this->assertSame('free', $this->access->categoryFor(User::factory()->create()));
        $this->assertSame('trial', $this->access->categoryFor(User::factory()->onTrial()->create()));
        $this->assertSame('starter', $this->access->categoryFor(User::factory()->subscribed('STARTER')->create()));
        $this->assertSame('pro', $this->access->categoryFor(User::factory()->subscribed('PRO')->create()));
        $this->assertSame('elite', $this->access->categoryFor(User::factory()->subscribed('ELITE')->create()));
    }

    public function test_defaults_reproduce_the_original_plan_rules(): void
    {
        $starter = User::factory()->subscribed('STARTER')->create();
        $pro = User::factory()->subscribed('PRO')->create();
        $trial = User::factory()->onTrial()->create();
        $free = User::factory()->create();

        $this->assertTrue($this->access->allows('volume_gainers', $starter));
        $this->assertFalse($this->access->allows('trading_engine', $starter));
        $this->assertTrue($this->access->allows('trading_engine', $pro));
        $this->assertTrue($this->access->allows('trading_engine', $trial), 'Trials get Pro features.');
        $this->assertFalse($this->access->allows('live_data_triggers', $pro));
        $this->assertTrue($this->access->allows('watchlists', $free));
        $this->assertFalse($this->access->allows('volume_gainers', $free));
        $this->assertTrue($this->access->allows('risk_calculator', null));
        $this->assertFalse($this->access->allows('watchlists', null));
        $this->assertFalse($this->access->allows('no_such_feature', $pro));
    }

    public function test_admins_always_have_access_even_when_a_feature_is_on_hold(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->assertTrue($this->access->isOnHold('simulation_lab'));
        $this->assertTrue($this->access->allows('simulation_lab', $admin));
        $this->assertFalse($this->access->allows('simulation_lab', User::factory()->subscribed('ELITE')->create()));
    }

    public function test_an_override_can_grant_a_lower_plan_or_revoke_a_higher_one(): void
    {
        $starter = User::factory()->subscribed('STARTER')->create();
        $elite = User::factory()->subscribed('ELITE')->create();

        $this->access->save('trading_engine', true, ['starter' => true, 'trial' => true, 'pro' => true, 'elite' => true, 'free' => false]);
        $this->access->save('volume_gainers', true, ['starter' => true, 'trial' => true, 'pro' => true, 'elite' => false, 'free' => false]);

        $this->assertTrue($this->access->allows('trading_engine', $starter));
        $this->assertFalse($this->access->allows('volume_gainers', $elite));
    }

    public function test_only_differences_from_the_default_are_stored_and_saving_defaults_clears_them(): void
    {
        $this->access->save('trading_engine', true, ['starter' => true, 'trial' => true, 'pro' => true, 'elite' => true, 'free' => false]);

        $this->assertSame(1, FeatureAccessSetting::query()->where('feature', 'trading_engine')->count());
        $this->assertTrue($this->access->isCustomised('trading_engine'));

        $this->access->save('trading_engine', true, ['starter' => false, 'trial' => true, 'pro' => true, 'elite' => true, 'free' => false]);

        $this->assertSame(0, FeatureAccessSetting::query()->where('feature', 'trading_engine')->count());
        $this->assertFalse($this->access->isCustomised('trading_engine'));
    }

    public function test_signed_out_access_cannot_be_granted_to_pages_that_need_a_login(): void
    {
        $this->access->save('watchlists', true, ['guest' => true, 'free' => true, 'trial' => true, 'starter' => true, 'pro' => true, 'elite' => true]);

        $this->assertFalse($this->access->allows('watchlists', null));
    }

    public function test_putting_a_feature_on_hold_blocks_everyone_but_admins_and_releasing_restores_it(): void
    {
        $pro = User::factory()->subscribed('PRO')->create();

        $this->access->save('trading_engine', false, ['trial' => true, 'pro' => true, 'elite' => true]);
        $this->actingAs($pro)->get(route('trading-engine.candidates'))->assertRedirect(route('dashboard'))->assertSessionHas('warning');

        $this->access->save('trading_engine', true, ['trial' => true, 'pro' => true, 'elite' => true]);
        $this->actingAs($pro)->get(route('trading-engine.candidates'))->assertOk();
    }

    public function test_a_category_switched_off_by_an_admin_gets_a_clear_message_not_an_upgrade_prompt(): void
    {
        $pro = User::factory()->subscribed('PRO')->create();
        $this->access->save('trading_engine', true, ['trial' => true, 'pro' => false, 'elite' => true]);

        $this->actingAs($pro)->get(route('trading-engine.candidates'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('warning', 'This feature is not available for your account type right now.');
    }

    public function test_navigation_hides_held_or_switched_off_modules_but_keeps_plan_locked_ones_visible(): void
    {
        $pro = User::factory()->subscribed('PRO')->create();
        $admin = User::factory()->create(['role' => 'admin']);

        // Strategy Simulator is on hold (seeded); Trading Engine is merely above a Starter plan.
        $starter = User::factory()->subscribed('STARTER')->create();
        $this->actingAs($starter)->get(route('risk-calculator.index'))
            ->assertOk()
            ->assertDontSee(route('strategy-simulation.index'), false)
            ->assertSee(route('trading-engine.candidates'), false);

        $this->access->save('watchlists', true, ['free' => true, 'trial' => true, 'starter' => true, 'pro' => false, 'elite' => true]);
        $this->actingAs($pro)->get(route('risk-calculator.index'))->assertDontSee(route('watchlists.index'), false);
        $this->actingAs($admin)->get(route('risk-calculator.index'))
            ->assertSee(route('strategy-simulation.index'), false)
            ->assertSee(route('admin.features.index'), false);
    }

    public function test_inline_plan_limits_follow_the_same_switches(): void
    {
        $pro = User::factory()->subscribed('PRO')->create();
        $this->assertTrue($this->access->allows('date_matrix_extended', $pro));

        $this->access->save('date_matrix_extended', true, ['trial' => true, 'pro' => false, 'elite' => true]);
        $this->assertFalse($this->access->allows('date_matrix_extended', $pro));
        $this->assertFalse($this->access->allows('re_emergence_extended', User::factory()->subscribed('STARTER')->create()));
    }

    public function test_pricing_advertises_the_simulation_lab_only_while_it_is_live_for_starter(): void
    {
        $starter = User::factory()->subscribed('STARTER')->create();

        $this->actingAs($starter)->get(route('pricing.index'))->assertDontSee('Simulation Lab: 150 test credits');

        $this->access->reset('simulation_lab');
        $this->actingAs($starter)->get(route('pricing.index'))->assertSee('Simulation Lab: 150 test credits');
    }

    public function test_only_admins_can_open_or_change_feature_access(): void
    {
        $elite = User::factory()->subscribed('ELITE')->create();

        $this->actingAs($elite)->get(route('admin.features.index'))->assertRedirect();
        $this->actingAs($elite)->put(route('admin.features.update'), ['access' => ['trading_engine' => ['starter' => '1']]])->assertRedirect();

        $this->assertFalse($this->access->categoryEnabled('trading_engine', 'starter'));
    }

    public function test_admin_page_lists_every_feature_and_saves_the_matrix(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $page = $this->actingAs($admin)->get(route('admin.features.index'));
        $page->assertOk();
        foreach (config('features.catalog') as $feature) {
            $page->assertSee($feature['label']);
        }

        $this->actingAs($admin)->put(route('admin.features.update'), [
            'live' => ['simulation_lab' => '1', 'trading_engine' => '1'],
            'access' => [
                'simulation_lab' => ['free' => '0', 'trial' => '1', 'starter' => '1', 'pro' => '1', 'elite' => '1'],
                'trading_engine' => ['free' => '0', 'trial' => '1', 'starter' => '1', 'pro' => '1', 'elite' => '1'],
            ],
        ])->assertRedirect(route('admin.features.index'))->assertSessionHas('success');

        $this->assertFalse($this->access->isOnHold('simulation_lab'), 'Releasing the hold takes effect immediately.');
        $this->assertTrue($this->access->categoryEnabled('trading_engine', 'starter'));
        $this->assertSame($admin->id, FeatureAccessSetting::query()->where('feature', 'trading_engine')->value('updated_by'));
    }

    public function test_admin_can_reset_a_feature_to_its_default_and_bad_input_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->access->save('trading_engine', true, ['starter' => true, 'trial' => true, 'pro' => true, 'elite' => true, 'free' => false]);

        $this->actingAs($admin)->delete(route('admin.features.reset', 'trading_engine'))->assertRedirect(route('admin.features.index'));
        $this->assertFalse($this->access->isCustomised('trading_engine'));

        $this->actingAs($admin)->delete(route('admin.features.reset', 'nonsense'))->assertNotFound();
        $this->actingAs($admin)->put(route('admin.features.update'), ['access' => ['trading_engine' => ['pro' => 'maybe']]])
            ->assertSessionHasErrors('access.trading_engine.pro');
    }
}
