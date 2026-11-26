<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Auth\AccountService;
use App\Services\Auth\LoginCompleter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * "Continue with Google". Google confirms the email address, so a matching account is simply signed in
 * and a new one is created without asking for a password. New Google accounts still verify a mobile
 * number before the free trial starts.
 */
class GoogleAuthController extends Controller
{
    public function redirect(): RedirectResponse
    {
        if (! $this->configured()) {
            return redirect()->route('login')->with('error', 'Google sign-in is not set up yet.');
        }

        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request, AccountService $accounts, LoginCompleter $completer): Response
    {
        if (! $this->configured() || $request->query->has('error')) {
            return redirect()->route('login')->with('error', 'Google sign-in was cancelled or is not available.');
        }

        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable) {
            return redirect()->route('login')->with('error', 'We could not complete the Google sign-in. Please try again.');
        }

        $email = strtolower((string) $google->getEmail());
        $verified = filter_var($google->user['email_verified'] ?? $google->user['verified_email'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($email === '' || ! $verified) {
            return redirect()->route('login')->with('error', 'Google did not confirm your email address, so we cannot sign you in with it.');
        }

        $user = User::query()->where('google_id', $google->getId())->first()
            ?? User::query()->where('email', $email)->first();

        if ($user === null) {
            $user = $accounts->register([
                'name' => $google->getName() ?: Str($email)->before('@')->toString(),
                'email' => $email,
                'google_id' => $google->getId(),
            ], emailVerified: true, phoneVerified: false);
        } else {
            $user->forceFill([
                'google_id' => $user->google_id ?: $google->getId(),
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();
        }

        return $completer->complete($request, $user, 'google', true);
    }

    private function configured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }
}
