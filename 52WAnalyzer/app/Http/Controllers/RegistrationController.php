<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Auth\AccountService;
use App\Services\Auth\LoginCompleter;
use App\Services\Auth\OtpService;
use App\Services\Auth\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-up on one page, in one of three ways (the person picks):
 * - email code: a 6-digit code is emailed; the account is created when it is entered (no password);
 * - password:   the account is created at once and the email is confirmed afterwards, which starts the trial;
 * - SMS code:   a code is texted to the mobile number (offered once an SMS service is set up).
 * The mobile number is optional and is never verified unless the SMS method is used; a number can
 * start only one free trial.
 */
class RegistrationController extends Controller
{
    public const METHODS = ['email', 'password', 'sms'];

    private const SESSION_KEY = 'registration';

    private const PENDING_MINUTES = 30;

    public function show(): View|RedirectResponse
    {
        return Auth::check() ? redirect()->route('dashboard') : view('auth.register', ['smsAvailable' => (bool) config('sms.available')]);
    }

    public function store(Request $request, OtpService $otp, AccountService $accounts, LoginCompleter $completer): Response
    {
        $smsAvailable = (bool) config('sms.available');
        $validated = $request->validate([
            'method' => ['required', Rule::in($smsAvailable ? self::METHODS : ['email', 'password'])],
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'unique:users,email'],
            'phone' => [$request->input('method') === 'sms' ? 'required' : 'nullable', 'string', 'max:25'],
            'password' => [$request->input('method') === 'password' ? 'required' : 'nullable', 'string', 'min:8', 'max:100', 'confirmed'],
        ], [
            'email.unique' => 'An account with this email already exists. Try signing in instead.',
            'method.in' => 'Choose how you want to sign in.',
        ]);

        $phone = filled($validated['phone'] ?? null) ? Phone::normalize($validated['phone']) : null;
        if (filled($validated['phone'] ?? null) && $phone === null) {
            throw ValidationException::withMessages(['phone' => 'Please enter a valid mobile number, for example 98765 43210.']);
        }
        if ($phone !== null && $accounts->phoneInUse($phone)) {
            throw ValidationException::withMessages(['phone' => 'This mobile number already belongs to an account. Please sign in instead, or leave the number out.']);
        }

        $details = ['name' => trim($validated['name']), 'email' => strtolower(trim($validated['email'])), 'phone' => $phone];

        if ($validated['method'] === 'password') {
            $user = $accounts->register($details + ['password' => $validated['password']]);

            return $this->afterPasswordSignUp($request, $user, $completer, $otp);
        }

        $request->session()->put(self::SESSION_KEY, $details + [
            'method' => $validated['method'],
            'expires_at' => now()->addMinutes(self::PENDING_MINUTES)->timestamp,
        ]);

        return $this->sendCode($request, $otp, true);
    }

    public function verifyForm(Request $request): View|RedirectResponse
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return redirect()->route('register')->with('error', 'Your sign-up session expired. Please start again.');
        }

        return view('auth.register-verify', [
            'method' => $pending['method'],
            'destination' => $pending['method'] === 'sms' ? Phone::mask($pending['phone']) : $pending['email'],
        ]);
    }

    public function resend(Request $request, OtpService $otp): RedirectResponse
    {
        if ($this->pending($request) === null) {
            return redirect()->route('register')->with('error', 'Your sign-up session expired. Please start again.');
        }

        return $this->sendCode($request, $otp, false);
    }

    public function verify(Request $request, OtpService $otp, AccountService $accounts, LoginCompleter $completer): Response
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return redirect()->route('register')->with('error', 'Your sign-up session expired. Please start again.');
        }
        $request->validate(['code' => ['required', 'string', 'max:12']]);

        $bySms = $pending['method'] === 'sms';
        $destination = $bySms ? $pending['phone'] : $pending['email'];
        if (! $otp->verify($bySms ? OtpService::CHANNEL_SMS : OtpService::CHANNEL_EMAIL, $destination, 'register', (string) $request->input('code'))) {
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. You can ask for a new one below.']);
        }

        // Another person may have signed up with these details while this page was open.
        if (User::query()->where('email', $pending['email'])->exists() || ($pending['phone'] !== null && $accounts->phoneInUse($pending['phone']))) {
            $request->session()->forget(self::SESSION_KEY);

            return redirect()->route('login')->with('error', 'An account with these details already exists. Please sign in.');
        }

        $user = $accounts->register(
            ['name' => $pending['name'], 'email' => $pending['email'], 'phone' => $pending['phone']],
            emailVerified: ! $bySms,
            phoneVerified: $bySms,
        );
        $request->session()->forget(self::SESSION_KEY);

        $response = $completer->complete($request, $user, 'register');
        $request->session()->flash('success', $user->isTrialActive()
            ? '🎉 Welcome to InvestingIQ! Your 7-Day Free Trial has started.'
            : 'Welcome to InvestingIQ! Your account is ready. This mobile number has already had a free trial, so choose a plan to unlock the tools.');

        return $response;
    }

    /**
     * Password sign-up: signed in at once; a code to the email address confirms it and starts the trial.
     */
    private function afterPasswordSignUp(Request $request, User $user, LoginCompleter $completer, OtpService $otp): Response
    {
        // Signed in now; remember where they were heading (e.g. checkout from a plan) for after the email check.
        $signedIn = $completer->complete($request, $user, 'register');
        $request->session()->put(EmailVerificationController::NEXT_KEY, $signedIn instanceof RedirectResponse ? $signedIn->getTargetUrl() : route('dashboard'));

        $sent = true;
        try {
            $sent = $otp->issue(OtpService::CHANNEL_EMAIL, $user->email, 'verify_email') === null;
        } catch (RuntimeException) {
            $sent = false;
        }

        return redirect()->route('email.verify')->with($sent ? 'success' : 'error', $sent
            ? 'Account created. We emailed you a code: enter it to confirm your email and start your free trial.'
            : 'Account created, but we could not send the code just now. Use "Send a new code" below.');
    }

    private function sendCode(Request $request, OtpService $otp, bool $first): RedirectResponse
    {
        $pending = $this->pending($request);
        $bySms = $pending['method'] === 'sms';

        try {
            $wait = $otp->issue($bySms ? OtpService::CHANNEL_SMS : OtpService::CHANNEL_EMAIL, $bySms ? $pending['phone'] : $pending['email'], 'register');
        } catch (RuntimeException) {
            return back()->withInput()->with('error', 'We could not send the code just now. Please check the details and try again in a minute.');
        }

        if (! $first && $wait !== null) {
            return redirect()->route('register.verify')->with('warning', "Please wait {$wait} seconds before asking for a new code.");
        }

        return redirect()->route('register.verify')->with('success', $bySms ? 'We sent a code by SMS.' : 'We sent a code to your email.');
    }

    /**
     * @return array{name: string, email: string, phone: ?string, method: string, expires_at: int}|null
     */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get(self::SESSION_KEY);

        return is_array($pending) && ($pending['expires_at'] ?? 0) >= now()->timestamp ? $pending : null;
    }
}
