<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_nobody_can_make_themselves_admin_through_the_demo_role_switcher(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('profile.switch-tier', ['tier' => 'ADMIN']))->assertNotFound();

        $this->assertNotSame('admin', $user->fresh()->role);
    }

    public function test_the_role_switcher_is_hidden_from_the_profile_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('profile'))
            ->assertOk()
            ->assertDontSee('Instant Demo Role Switcher');
    }

    public function test_a_plan_cannot_be_activated_without_a_real_payment(): void
    {
        config(['billing.sandbox_payments' => false]);
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('payment.verify'), ['tier' => 'ELITE', 'billing_cycle' => 'ANNUAL', 'amount' => 1])
            ->assertRedirect(route('pricing.index'));

        $this->assertNotSame('ELITE', $user->fresh()->subscription_tier);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_sandbox_payments_still_work_when_switched_on_for_local_testing(): void
    {
        config(['billing.sandbox_payments' => true]);
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('payment.verify'), ['tier' => 'PRO', 'billing_cycle' => 'MONTHLY', 'amount' => 499])
            ->assertRedirect(route('profile'));

        $this->assertSame('PRO', $user->fresh()->subscription_tier);
    }
}
