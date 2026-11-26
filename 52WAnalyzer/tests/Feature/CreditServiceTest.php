<?php

namespace Tests\Feature;

use App\Exceptions\InsufficientCreditsException;
use App\Models\CreditTransaction;
use App\Models\User;
use App\Services\CreditService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class CreditServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_monthly_allowance_is_granted_once_per_month_by_tier(): void
    {
        $service = app(CreditService::class);
        $pro = User::factory()->subscribed('PRO')->create(['subscription_ends_at' => now()->addYear()]);

        $service->ensureAllowances($pro);
        $service->ensureAllowances($pro);

        $this->assertSame(40, $pro->fresh()->credit_balance);
        $this->assertSame(1, CreditTransaction::query()->where('user_id', $pro->id)->count());

        $this->travel(32)->days();
        $service->ensureAllowances($pro->fresh());

        $this->assertSame(80, $pro->fresh()->credit_balance);
    }

    public function test_trial_users_get_a_one_time_grant_and_free_users_get_nothing(): void
    {
        $service = app(CreditService::class);
        $trial = User::factory()->onTrial()->create();
        $free = User::factory()->create();

        $service->ensureAllowances($trial);
        $service->ensureAllowances($trial);
        $service->ensureAllowances($free);

        $this->assertSame(3, $trial->fresh()->credit_balance);
        $this->assertSame(0, $free->fresh()->credit_balance);
    }

    public function test_spend_deducts_and_records_the_balance_after(): void
    {
        $service = app(CreditService::class);
        $user = User::factory()->subscribed()->create(['credit_balance' => 10]);

        $transaction = $service->spend($user, 4, 'Test run');

        $this->assertSame(6, $user->fresh()->credit_balance);
        $this->assertSame(-4, $transaction->amount);
        $this->assertSame(6, $transaction->balance_after);
    }

    public function test_spend_refuses_when_the_balance_is_too_low_and_changes_nothing(): void
    {
        $service = app(CreditService::class);
        $user = User::factory()->subscribed()->create(['credit_balance' => 3]);

        try {
            $service->spend($user, 5, 'Too expensive');
            $this->fail('Expected an InsufficientCreditsException.');
        } catch (InsufficientCreditsException $exception) {
            $this->assertSame(5, $exception->required);
            $this->assertSame(3, $exception->available);
        }

        $this->assertSame(3, $user->fresh()->credit_balance);
        $this->assertSame(0, CreditTransaction::query()->count());
    }

    public function test_refund_returns_credits_once(): void
    {
        $service = app(CreditService::class);
        $user = User::factory()->subscribed()->create(['credit_balance' => 10]);
        $spend = $service->spend($user, 4, 'Failed run');

        $service->refund($user, $spend, 'Run failed');
        $service->refund($user, $spend, 'Run failed');

        $this->assertSame(10, $user->fresh()->credit_balance);
    }

    public function test_admins_are_never_charged(): void
    {
        $service = app(CreditService::class);
        $admin = User::factory()->create(['role' => 'admin', 'credit_balance' => 0]);

        $this->assertNull($service->spend($admin, 9, 'Admin run'));
        $this->assertSame(0, $admin->fresh()->credit_balance);
    }

    public function test_grant_credits_command_adds_to_the_balance(): void
    {
        $user = User::factory()->subscribed()->create(['credit_balance' => 1]);

        $this->artisan('credits:grant', ['email' => $user->email, 'credits' => 25, '--note' => 'Support gesture'])
            ->expectsOutputToContain('New balance: 26')
            ->assertSuccessful();

        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'type' => CreditTransaction::TYPE_ADMIN_GRANT,
            'description' => 'Support gesture',
        ]);
    }
}
