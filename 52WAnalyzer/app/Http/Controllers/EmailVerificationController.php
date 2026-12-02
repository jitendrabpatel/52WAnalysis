<?php

namespace App\Http\Controllers;

use App\Services\Auth\AccountService;
use App\Services\Auth\OtpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

/**
 * Confirms the signed-in user's email address with a 6-digit code. For people who signed up with a
 * password this is what starts the 7-day free trial; they can skip it and come back any time.
 */
class EmailVerificationController extends Controller
{
    /** Session key holding the page the person was heading to before signing up. */
    public const NEXT_KEY = 'email_verify.next';

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if ($user->email_verified_at !== null) {
            return redirect($this->next($request))->with('success', 'Your email is already confirmed.');
        }

        return view('auth.verify-email', ['email' => $user->email, 'next' => $this->next($request), 'trialPending' => $user->trial_ends_at === null && $user->role === 'guest']);
    }

    public function send(Request $request, OtpService $otp): RedirectResponse
    {
        try {
            $wait = $otp->issue(OtpService::CHANNEL_EMAIL, $request->user()->email, 'verify_email');
        } catch (RuntimeException) {
            return back()->with('error', 'We could not send the code just now. Please try again in a minute.');
        }

        return back()->with($wait === null ? 'success' : 'warning', $wait === null ? 'We emailed you a new code.' : "Please wait {$wait} seconds before asking for another code.");
    }

    public function confirm(Request $request, OtpService $otp, AccountService $accounts): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:12']]);
        $user = $request->user();

        if (! $otp->verify(OtpService::CHANNEL_EMAIL, $user->email, 'verify_email', (string) $request->input('code'))) {
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. You can ask for a new one below.']);
        }

        $trialStarted = $accounts->markEmailVerified($user);
        $next = $this->next($request);
        $request->session()->forget(self::NEXT_KEY);

        return redirect($next)->with('success', $trialStarted
            ? '🎉 Email confirmed. Your 7-Day Free Trial has started.'
            : 'Email confirmed.');
    }

    private function next(Request $request): string
    {
        $next = (string) $request->session()->get(self::NEXT_KEY, '');

        return $next !== '' && str_starts_with($next, url('/')) ? $next : route('dashboard');
    }
}
