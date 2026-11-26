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
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-up in two steps: details, then a code sent to the email address and another sent by SMS to the
 * mobile number. The account is only created once both are confirmed, so nobody can register with an
 * address or number they do not own, and each mobile number can claim the free trial once.
 */
class RegistrationController extends Controller
{
    private const SESSION_KEY = 'registration';

    private const PENDING_MINUTES = 30;

    public function show(): View|RedirectResponse
    {
        return Auth::check() ? redirect()->route('dashboard') : view('auth.register');
    }

    public function store(Request $request, OtpService $otp, AccountService $accounts): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:25'],
            'password' => ['nullable', 'string', 'min:8', 'max:100', 'confirmed'],
        ], [
            'email.unique' => 'An account with this email already exists. Try signing in instead.',
        ]);

        $phone = Phone::normalize($validated['phone']);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => 'Please enter a valid mobile number, for example 98765 43210.']);
        }
        if ($accounts->phoneVerifiedElsewhere($phone)) {
            throw ValidationException::withMessages(['phone' => 'This mobile number is already registered. Please sign in instead.']);
        }

        $request->session()->put(self::SESSION_KEY, [
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'phone' => $phone,
            'password_hash' => filled($validated['password'] ?? null) ? Hash::make($validated['password']) : null,
            'expires_at' => now()->addMinutes(self::PENDING_MINUTES)->timestamp,
            'email_ok' => false,
            'phone_ok' => false,
        ]);

        return $this->sendCodes($request, $otp, true);
    }

    public function verifyForm(Request $request): View|RedirectResponse
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return redirect()->route('register')->with('error', 'Your sign-up session expired. Please start again.');
        }

        return view('auth.register-verify', [
            'email' => $pending['email'],
            'phone' => Phone::mask($pending['phone']),
            'emailOk' => $pending['email_ok'],
            'phoneOk' => $pending['phone_ok'],
        ]);
    }

    public function resend(Request $request, OtpService $otp): RedirectResponse
    {
        if ($this->pending($request) === null) {
            return redirect()->route('register')->with('error', 'Your sign-up session expired. Please start again.');
        }

        return $this->sendCodes($request, $otp, false);
    }

    public function verify(Request $request, OtpService $otp, AccountService $accounts, LoginCompleter $completer): Response
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return redirect()->route('register')->with('error', 'Your sign-up session expired. Please start again.');
        }

        $request->validate([
            'email_code' => [$pending['email_ok'] ? 'nullable' : 'required', 'string', 'max:12'],
            'phone_code' => [$pending['phone_ok'] ? 'nullable' : 'required', 'string', 'max:12'],
        ]);

        $errors = [];
        if (! $pending['email_ok']) {
            $pending['email_ok'] = $otp->verify(OtpService::CHANNEL_EMAIL, $pending['email'], 'register', (string) $request->input('email_code'));
            if (! $pending['email_ok']) {
                $errors['email_code'] = 'That email code is wrong or has expired.';
            }
        }
        if (! $pending['phone_ok']) {
            $pending['phone_ok'] = $otp->verify(OtpService::CHANNEL_SMS, $pending['phone'], 'register', (string) $request->input('phone_code'));
            if (! $pending['phone_ok']) {
                $errors['phone_code'] = 'That SMS code is wrong or has expired.';
            }
        }
        $request->session()->put(self::SESSION_KEY, $pending);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // Another person may have signed up with these details while this page was open.
        if (User::query()->where('email', $pending['email'])->exists() || $accounts->phoneVerifiedElsewhere($pending['phone'])) {
            $request->session()->forget(self::SESSION_KEY);

            return redirect()->route('login')->with('error', 'An account with these details already exists. Please sign in.');
        }

        $user = $accounts->register([
            'name' => $pending['name'],
            'email' => $pending['email'],
            'phone' => $pending['phone'],
            'password_hash' => $pending['password_hash'],
        ], emailVerified: true, phoneVerified: true);
        $request->session()->forget(self::SESSION_KEY);

        $response = $completer->complete($request, $user, 'register');
        $request->session()->flash('success', '🎉 Welcome to InvestingIQ! Your 7-Day Pro Free Trial has been activated with full platform access.');

        return $response;
    }

    private function sendCodes(Request $request, OtpService $otp, bool $first): RedirectResponse
    {
        $pending = $this->pending($request);

        try {
            $waitEmail = $otp->issue(OtpService::CHANNEL_EMAIL, $pending['email'], 'register');
            $waitSms = $otp->issue(OtpService::CHANNEL_SMS, $pending['phone'], 'register');
        } catch (RuntimeException) {
            return back()->withInput()->with('error', 'We could not send the codes just now. Please check the details and try again in a minute.');
        }

        $wait = max((int) $waitEmail, (int) $waitSms);
        if (! $first && $wait > 0) {
            return redirect()->route('register.verify')->with('warning', "Please wait {$wait} seconds before asking for new codes.");
        }

        return redirect()->route('register.verify')->with('success', 'We sent a code to your email and another by SMS.');
    }

    /**
     * @return array{name: string, email: string, phone: string, password_hash: ?string, expires_at: int, email_ok: bool, phone_ok: bool}|null
     */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get(self::SESSION_KEY);

        return is_array($pending) && ($pending['expires_at'] ?? 0) >= now()->timestamp ? $pending : null;
    }
}
