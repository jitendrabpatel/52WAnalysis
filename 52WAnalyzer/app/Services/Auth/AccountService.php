<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates accounts and hands out the free trial. The trial starts as soon as the person has proved one
 * contact: a code sent to their email, a code sent by SMS, or Google (which has verified the email).
 * It is a once-per-person gift: a mobile number given at sign-up (never verified) or verified later
 * cannot start a second trial.
 */
class AccountService
{
    public const TRIAL_DAYS = 7;

    /**
     * @param  array{name: string, email: string, phone?: ?string, password?: ?string, google_id?: ?string}  $details
     */
    public function register(array $details, bool $emailVerified = false, bool $phoneVerified = false): User
    {
        $phone = Phone::normalize($details['phone'] ?? null);

        $user = User::query()->create([
            'name' => trim($details['name']),
            'email' => strtolower(trim($details['email'])),
            'phone' => $phone,
            // Accounts that sign in with a code, Google or a passkey still get an unguessable password.
            'password' => Hash::make($details['password'] ?? Str::random(48)),
            'google_id' => $details['google_id'] ?? null,
            'role' => 'guest',
            'subscription_tier' => 'FREE',
            'subscription_status' => 'EXPIRED',
            'billing_cycle' => 'MONTHLY',
        ]);
        $user->forceFill([
            'email_verified_at' => $emailVerified ? now() : null,
            'phone_verified_at' => $phone !== null && $phoneVerified ? now() : null,
        ])->save();

        $this->startTrialIfEligible($user);

        return $user->refresh();
    }

    /**
     * The person proved their email address (by a code). Starts the trial when they are eligible.
     * Returns true when the trial was started.
     */
    public function markEmailVerified(User $user): bool
    {
        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $this->startTrialIfEligible($user);
    }

    /**
     * Record a mobile number verified by SMS and start the trial when this person is eligible.
     * Returns true when the trial was started.
     */
    public function markPhoneVerified(User $user, string $phone): bool
    {
        if ($this->phoneVerifiedElsewhere($phone, $user->id)) {
            return false;
        }

        $user->forceFill(['phone' => $phone, 'phone_verified_at' => now()])->save();

        return $this->startTrialIfEligible($user);
    }

    /**
     * Start the free trial when this person has proved a contact and has not had one: the account is
     * new, and no other account has this mobile number verified or used it for a trial.
     */
    public function startTrialIfEligible(User $user): bool
    {
        $provedContact = $user->email_verified_at !== null || $user->phone_verified_at !== null;
        $eligible = $provedContact && $user->role === 'guest' && $user->trial_ends_at === null && ! $user->isStarter() && ! $user->isAdmin()
            && ! ($user->phone !== null && $this->phoneInUse($user->phone, $user->id));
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

    /**
     * The number is verified on another account, or another account already had a trial with it.
     */
    public function phoneInUse(string $phone, ?int $exceptUserId = null): bool
    {
        return User::query()
            ->where('phone', $phone)
            ->where(fn ($query) => $query->whereNotNull('phone_verified_at')->orWhereNotNull('trial_ends_at'))
            ->when($exceptUserId, fn ($query) => $query->where('id', '!=', $exceptUserId))
            ->exists();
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
