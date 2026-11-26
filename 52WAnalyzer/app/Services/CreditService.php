<?php

namespace App\Services;

use App\Exceptions\InsufficientCreditsException;
use App\Models\CreditTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Credit wallet. Every change goes through a row-locked transaction and is
 * written to the append-only ledger, so the balance can always be audited.
 */
class CreditService
{
    /**
     * Admins test freely; their runs are never charged.
     */
    public function isExempt(User $user): bool
    {
        return $user->role === 'admin';
    }

    /**
     * Issue any allowance that is due (one-time trial credits, then the
     * monthly tier allowance). Safe to call on every request: the ledger's
     * unique reference makes each grant happen exactly once.
     */
    public function ensureAllowances(User $user): void
    {
        if ($this->isExempt($user)) {
            return;
        }

        if ($user->isTrialActive()) {
            $this->grant(
                $user,
                (int) config('credits.trial_grant'),
                CreditTransaction::TYPE_TRIAL_GRANT,
                'Free trial credits',
                'trial',
            );

            return;
        }

        $tier = match (true) {
            $user->isElite() => 'ELITE',
            $user->isPro() => 'PRO',
            $user->isStarter() => 'STARTER',
            default => null,
        };
        $allowance = $tier !== null ? (int) config("credits.monthly_allowance.{$tier}", 0) : 0;

        if ($allowance > 0) {
            $this->grant(
                $user,
                $allowance,
                CreditTransaction::TYPE_MONTHLY_GRANT,
                "Monthly {$tier} allowance",
                now()->format('Y-m'),
            );
        }
    }

    /**
     * Add credits. Returns null when a grant with the same reference already exists.
     *
     * @param  array<string, mixed>  $meta
     */
    public function grant(User $user, int $credits, string $type, string $description, ?string $reference = null, array $meta = []): ?CreditTransaction
    {
        if ($credits < 1) {
            return null;
        }

        return DB::transaction(function () use ($user, $credits, $type, $description, $reference, $meta): ?CreditTransaction {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($reference !== null && CreditTransaction::query()
                ->where('user_id', $locked->id)
                ->where('type', $type)
                ->where('reference', $reference)
                ->exists()) {
                return null;
            }

            return $this->record($locked, $user, $credits, $type, $description, $reference, $meta);
        });
    }

    /**
     * Deduct credits for a paid action.
     *
     * @param  array<string, mixed>  $meta
     *
     * @throws InsufficientCreditsException
     */
    public function spend(User $user, int $credits, string $description, array $meta = []): ?CreditTransaction
    {
        if ($credits < 1 || $this->isExempt($user)) {
            return null;
        }

        return DB::transaction(function () use ($user, $credits, $description, $meta): CreditTransaction {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($locked->credit_balance < $credits) {
                throw new InsufficientCreditsException($credits, (int) $locked->credit_balance);
            }

            return $this->record($locked, $user, -$credits, CreditTransaction::TYPE_SPEND, $description, null, $meta);
        });
    }

    /**
     * Return credits for a spend that did not deliver a result.
     */
    public function refund(User $user, CreditTransaction $spend, string $reason): ?CreditTransaction
    {
        if ($spend->type !== CreditTransaction::TYPE_SPEND) {
            return null;
        }

        return $this->grant(
            $user,
            abs($spend->amount),
            CreditTransaction::TYPE_REFUND,
            $reason,
            'spend-'.$spend->id,
            ['refunds' => $spend->id],
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function record(User $locked, User $original, int $delta, string $type, string $description, ?string $reference, array $meta): CreditTransaction
    {
        $balance = (int) $locked->credit_balance + $delta;
        $locked->forceFill(['credit_balance' => $balance])->save();
        $original->credit_balance = $balance;

        return CreditTransaction::query()->create([
            'user_id' => $locked->id,
            'type' => $type,
            'amount' => $delta,
            'balance_after' => $balance,
            'reference' => $reference,
            'description' => $description,
            'meta' => $meta === [] ? null : $meta,
        ]);
    }
}
