<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Auth\LoginCompleter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /**
     * Show the login form.
     */
    public function showLogin()
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        return view('auth.login');
    }

    /**
     * Process user login.
     */
    public function login(Request $request, LoginCompleter $completer)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        // Slow down password guessing: a handful of tries per address and network, then a short wait.
        $throttleKey = Str::lower($credentials['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()->withErrors(['email' => "Too many sign-in attempts. Please try again in {$seconds} seconds, or use a one-time code instead."])->onlyInput('email');
        }

        $user = User::query()->where('email', Str::lower($credentials['email']))->first();
        if ($user !== null && Hash::check($credentials['password'], $user->password)) {
            RateLimiter::clear($throttleKey);

            return $completer->complete($request, $user, 'password', $request->boolean('remember'));
        }

        RateLimiter::hit($throttleKey, 300);

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    /**
     * Log the user out of the application.
     */
    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('dashboard')->with('success', 'You have been signed out.');
    }

    /**
     * View user profile & active subscription management.
     */
    public function profile()
    {
        $user = Auth::user();
        if (! $user) {
            return redirect()->route('login');
        }

        $payments = $user->payments()->paginate(10);
        $tierBadge = $user->getTierBadge();
        $passkeys = $user->passkeys()->latest('id')->get();
        $loginEvents = $user->loginEvents()->limit(8)->get();

        return view('auth.profile', compact('user', 'payments', 'tierBadge', 'passkeys', 'loginEvents'));
    }

    /**
     * Developer / Demo Tier Switcher (for instantaneous live testing without payment friction).
     */
    public function switchTierDev(Request $request)
    {
        // Lets anyone become admin, so it only exists on a developer machine that opted in.
        abort_unless(config('app.demo_role_switcher'), 404);

        $user = Auth::user();
        if (! $user) {
            return redirect()->route('login');
        }

        $targetTier = strtoupper($request->get('tier', 'PRO'));

        match ($targetTier) {
            'ADMIN' => [
                $user->role = 'admin',
                $user->subscription_tier = 'ELITE',
                $user->subscription_status = 'ACTIVE',
                $user->subscription_ends_at = Carbon::now()->addYears(5),
            ],
            'ELITE' => [
                $user->role = 'elite',
                $user->subscription_tier = 'ELITE',
                $user->subscription_status = 'ACTIVE',
                $user->subscription_ends_at = Carbon::now()->addMonths(1),
            ],
            'PRO' => [
                $user->role = 'pro',
                $user->subscription_tier = 'PRO',
                $user->subscription_status = 'ACTIVE',
                $user->subscription_ends_at = Carbon::now()->addMonths(1),
            ],
            'STARTER' => [
                $user->role = 'starter',
                $user->subscription_tier = 'STARTER',
                $user->subscription_status = 'ACTIVE',
                $user->subscription_ends_at = Carbon::now()->addMonths(1),
            ],
            'TRIAL' => [
                $user->role = 'free_trial',
                $user->subscription_tier = 'FREE',
                $user->subscription_status = 'TRIALING',
                $user->trial_ends_at = Carbon::now()->addDays(7),
                $user->subscription_ends_at = null,
            ],
            default => [
                $user->role = 'guest',
                $user->subscription_tier = 'FREE',
                $user->subscription_status = 'EXPIRED',
                $user->trial_ends_at = Carbon::now()->subDay(),
                $user->subscription_ends_at = null,
            ],
        };

        $user->save();

        return back()->with('success', "Switched role to [{$targetTier}] successfully!");
    }
}
