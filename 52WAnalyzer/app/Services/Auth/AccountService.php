<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates accounts and hands out the free trial. The trial is a once-per-person gift: it needs a
 * mobile number that was verified by SMS and is not already verified on another account.
 */
class AccountService
{
    public const TRIAL_DAYS = 7;

    /**
     * @param  array{name: string, email: string, phone?: ?string, password?: ?string, password_hash?: ?string, google_id?: ?string}  $details
     */
    public function register(array $details, bool $emailVerified, bool $phoneVerified): User
    {
        $phone = Phone::normalize($details['phone'] ?? null);

        $user = User::query()->create([
            'name' => trim($details['name']),
            'email' => strtolower(trim($details['email'])),
            'phone' => $phone,
            // Accounts that sign in with a code, Google or a passkey still get an unguessable password.
            'password' => $details['password_hash'] ?? Hash::make($details['password'] ?? Str::random(48)),
            'google_id' => $details['google_id'] ?? null,
            'role' => 'guest',
            'subscription_tier' => 'FREE',
            'subscription_status' => 'EXPIRED',
            'billing_cycle' => 'MONTHLY',
        ]);
        $user->forceFill(['email_verified_at' => $emailVerified ? now() : null])->save();

        if ($phone !== null && $phoneVerified) {
            $this->markPhoneVerified($user, $phone);
        }

        return $user->refresh();
    }

    /**
     * Record a verified mobile number and start the trial when this person is eligible.
     * Returns true when the trial was started.
     */
    public function markPhoneVerified(User $user, string $phone): bool
    {
        if ($this->phoneVerifiedElsewhere($phone, $user->id)) {
            return false;
        }

        $user->forceFill(['phone' => $phone, 'phone_verified_at' => now()])->save();

        $eligible = $user->role === 'guest' && $user->trial_ends_at === null && ! $user->isStarter() && ! $user->isAdmin();
        if (! $eligible) {
            return false;
        }

        $user->forceFill([
            'role' => 'free_trial',
            'subscription_status' => 'TRIALING',
            'trial_ends_at' => now()->addDays(self::TRIAL_DAYS),
        ])->save();

        return true;
    }

    public function phoneVerifiedElsewhere(string $phone, ?int $exceptUserId = null): bool
    {
        return User::query()
            ->where('phone', $phone)
            ->whereNotNull('phone_verified_at')
            ->when($exceptUserId, fn ($query) => $query->where('id', '!=', $exceptUserId))
            ->exists();
    }
}
