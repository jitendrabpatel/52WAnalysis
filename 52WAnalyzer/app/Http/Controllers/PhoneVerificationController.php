<?php

namespace App\Http\Controllers;

use App\Services\Auth\AccountService;
use App\Services\Auth\OtpService;
use App\Services\Auth\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

/**
 * Verify the signed-in user's mobile number. Verifying it is also what starts the free trial for
 * accounts that signed up with Google, and it enables sign-in with an SMS code.
 */
class PhoneVerificationController extends Controller
{
    private const SESSION_KEY = 'phone_verification';

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if ($user->phone_verified_at !== null) {
            return redirect()->route('profile')->with('success', 'Your mobile number is already verified.');
        }

        $pending = $request->session()->get(self::SESSION_KEY);

        return view('auth.verify-phone', [
            'user' => $user,
            'sentTo' => is_string($pending) ? Phone::mask($pending) : null,
        ]);
    }

    public function send(Request $request, OtpService $otp, AccountService $accounts): RedirectResponse
    {
        $validated = $request->validate(['phone' => ['required', 'string', 'max:25']]);

        $phone = Phone::normalize($validated['phone']);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => 'Please enter a valid mobile number, for example 98765 43210.']);
        }
        if ($accounts->phoneVerifiedElsewhere($phone, $request->user()->id)) {
            throw ValidationException::withMessages(['phone' => 'This mobile number is already verified on another account.']);
        }

        try {
            $wait = $otp->issue(OtpService::CHANNEL_SMS, $phone, 'verify_phone');
        } catch (RuntimeException) {
            return back()->withInput()->with('error', 'We could not send the SMS just now. Please try again in a minute.');
        }

        $request->session()->put(self::SESSION_KEY, $phone);

        return back()->with($wait === null ? 'success' : 'warning', $wait === null ? 'We sent a code by SMS.' : "Please wait {$wait} seconds before asking for another code.");
    }

    public function confirm(Request $request, OtpService $otp, AccountService $accounts): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:12']]);

        $phone = $request->session()->get(self::SESSION_KEY);
        if (! is_string($phone)) {
            return back()->with('error', 'Enter your mobile number first so we can send a code.');
        }
        if (! $otp->verify(OtpService::CHANNEL_SMS, $phone, 'verify_phone', (string) $request->input('code'))) {
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired.']);
        }

        $request->session()->forget(self::SESSION_KEY);
        $trialStarted = $accounts->markPhoneVerified($request->user(), $phone);

        return redirect()->route('dashboard')->with('success', $trialStarted
            ? '🎉 Mobile number verified. Your 7-Day Pro Free Trial has started.'
            : 'Mobile number verified.');
    }
}
