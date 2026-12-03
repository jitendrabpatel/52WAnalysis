<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUserCreationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'subscription_tier' => 'ELITE', 'subscription_status' => 'ACTIVE', 'subscription_ends_at' => now()->addYear()]);
    }

    public function test_only_admins_reach_the_page(): void
    {
        $this->get(route('admin.created-users.index'))->assertRedirect();
        $this->actingAs(User::factory()->subscribed('ELITE')->create())->get(route('admin.created-users.index'))->assertRedirect();
        $this->actingAs($this->admin())->get(route('admin.created-users.index'))->assertOk()->assertSeeText('Create users');
    }

    public function test_an_admin_creates_a_paid_user_with_a_temporary_password(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.created-users.store'), [
            'name' => 'Demo Investor', 'email' => 'Demo@Example.test', 'password' => 'Temp-pass-1', 'plan' => 'PRO', 'days' => 10, 'must_change_password' => '1',
        ])->assertRedirect()->assertSessionHas('created_user.password', 'Temp-pass-1');

        $user = User::query()->where('email', 'demo@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('Temp-pass-1', $user->password));
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame([$admin->id, true, 'pro', 'PRO', 'ACTIVE'], [$user->created_by_admin_id, $user->must_change_password, $user->role, $user->subscription_tier, $user->subscription_status]);
        $this->assertTrue($user->subscription_ends_at->between(now()->addDays(9), now()->addDays(11)));
    }

    public function test_a_password_is_generated_when_none_is_given_and_trial_and_free_plans_work(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->post(route('admin.created-users.store'), ['name' => 'Trial Person', 'email' => 'trial@example.test', 'plan' => 'TRIAL']);
        $password = session('created_user.password');
        $this->assertSame(11, strlen($password));
        $this->assertTrue(Hash::check($password, User::query()->where('email', 'trial@example.test')->value('password')));
        $this->assertTrue(User::query()->where('email', 'trial@example.test')->firstOrFail()->isTrialActive());

        $this->actingAs($admin)->post(route('admin.created-users.store'), ['name' => 'Free Person', 'email' => 'free@example.test', 'plan' => 'FREE']);
        $this->assertSame('guest', User::query()->where('email', 'free@example.test')->value('role'));
    }

    public function test_admin_plans_and_duplicate_emails_are_refused(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.created-users.store'), ['name' => 'Sneaky', 'email' => 'sneaky@example.test', 'plan' => 'admin'])->assertSessionHasErrors('plan');
        $this->actingAs($admin)->post(route('admin.created-users.store'), ['name' => 'Dup', 'email' => $admin->email, 'plan' => 'FREE'])->assertSessionHasErrors('email');
        $this->actingAs($admin)->post(route('admin.created-users.store'), ['name' => 'Short', 'email' => 'short@example.test', 'plan' => 'FREE', 'password' => 'abc'])->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['email' => 'sneaky@example.test']);
    }

    public function test_the_new_user_must_change_the_temporary_password_before_anything_else(): void
    {
        $this->actingAs($this->admin())->post(route('admin.created-users.store'), ['name' => 'Demo', 'email' => 'demo@example.test', 'password' => 'Temp-pass-1', 'plan' => 'ELITE', 'must_change_password' => '1']);
        auth()->logout();
        $user = User::query()->where('email', 'demo@example.test')->firstOrFail();

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('password.change'));
        $this->actingAs($user)->get(route('password.change'))->assertOk()->assertSeeText('Temporary password');

        $this->actingAs($user)->put(route('password.change.update'), ['current_password' => 'wrong', 'password' => 'New-pass-123', 'password_confirmation' => 'New-pass-123'])->assertSessionHasErrors('current_password');
        $this->actingAs($user)->put(route('password.change.update'), ['current_password' => 'Temp-pass-1', 'password' => 'Temp-pass-1', 'password_confirmation' => 'Temp-pass-1'])->assertSessionHasErrors('password');
        $this->actingAs($user)->put(route('password.change.update'), ['current_password' => 'Temp-pass-1', 'password' => 'New-pass-123', 'password_confirmation' => 'New-pass-123'])->assertRedirect(route('dashboard'));

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertTrue(Hash::check('New-pass-123', $user->password));
        $this->actingAs($user)->get(route('password.change'))->assertOk()->assertSeeText('Current password');
    }

    public function test_reset_and_delete_only_apply_to_accounts_created_here(): void
    {
        $admin = $this->admin();
        $made = User::factory()->create(['created_by_admin_id' => $admin->id]);
        $ordinary = User::factory()->create();

        $this->actingAs($admin)->post(route('admin.created-users.reset', $ordinary))->assertNotFound();
        $this->actingAs($admin)->delete(route('admin.created-users.destroy', $ordinary))->assertNotFound();

        $this->actingAs($admin)->post(route('admin.created-users.reset', $made))->assertRedirect();
        $this->assertTrue(Hash::check(session('created_user.password'), $made->fresh()->password));
        $this->assertTrue($made->fresh()->must_change_password);

        $this->actingAs($admin)->delete(route('admin.created-users.destroy', $made))->assertRedirect();
        $this->assertModelMissing($made);
        $this->assertModelExists($ordinary);
    }
}
