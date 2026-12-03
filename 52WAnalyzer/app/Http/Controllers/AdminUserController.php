<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin > Create users: demo, test or hand-made accounts with a temporary password. The email address is
 * marked verified, a plan can be given for a set number of days, and the person can be required to
 * choose their own password at first sign-in. The temporary password is shown once, here only.
 */
class AdminUserController extends Controller
{
    public const PLANS = ['FREE' => 'Free (no plan)', 'TRIAL' => '7-day free trial'];

    public function index(Request $request): View
    {
        return view('admin.users.index', [
            'plans' => self::PLANS + collect(config('plans.plans'))->mapWithKeys(fn (array $plan, string $tier): array => [$tier => $plan['name'].' (₹'.number_format($plan['monthly']).'/month)'])->all(),
            'users' => User::query()->whereNotNull('created_by_admin_id')->latest('id')->limit(100)->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => ['nullable', 'string', 'min:8', 'max:100'],
            'plan' => ['required', Rule::in([...array_keys(self::PLANS), ...array_keys(config('plans.plans'))])],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ], ['email.unique' => 'An account with this email already exists.']);

        $password = $validated['password'] ?? null ?: $this->temporaryPassword();
        $user = new User;
        $user->forceFill($this->planAttributes($validated['plan'], (int) ($validated['days'] ?? 30)) + [
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'billing_cycle' => 'MONTHLY',
            'created_by_admin_id' => $request->user()->id,
            'must_change_password' => $request->boolean('must_change_password'),
        ])->save();

        return back()->with('created_user', ['name' => $user->name, 'email' => $user->email, 'password' => $password, 'must_change' => $user->must_change_password]);
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $this->ensureManaged($user);
        $password = $this->temporaryPassword();
        $user->forceFill(['password' => Hash::make($password), 'must_change_password' => true])->save();

        return back()->with('created_user', ['name' => $user->name, 'email' => $user->email, 'password' => $password, 'must_change' => true, 'reset' => true]);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->ensureManaged($user);
        $user->delete();

        return back()->with('success', "Deleted {$user->email}.");
    }

    /**
     * Only accounts an admin created (and never admins) can be reset or deleted here.
     */
    private function ensureManaged(User $user): void
    {
        abort_unless($user->created_by_admin_id !== null && ! $user->isAdmin(), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function planAttributes(string $plan, int $days): array
    {
        return match ($plan) {
            'FREE' => ['role' => 'guest', 'subscription_tier' => 'FREE', 'subscription_status' => 'EXPIRED'],
            'TRIAL' => ['role' => 'free_trial', 'subscription_tier' => 'FREE', 'subscription_status' => 'TRIALING', 'trial_ends_at' => now()->addDays((int) config('plans.trial_days', 7))],
            default => ['role' => strtolower($plan), 'subscription_tier' => $plan, 'subscription_status' => 'ACTIVE', 'subscription_ends_at' => now()->addDays($days)],
        };
    }

    /**
     * Easy to read out and type: no look-alike characters.
     */
    private function temporaryPassword(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '23456789';
        $password = '';
        for ($index = 0; $index < 8; $index++) {
            $password .= $letters[random_int(0, strlen($letters) - 1)];
        }

        return Str::of($password)->append($digits[random_int(0, 7)], $digits[random_int(0, 7)], $digits[random_int(0, 7)])->toString();
    }
}
