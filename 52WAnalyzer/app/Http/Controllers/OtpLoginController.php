<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Auth\LoginCompleter;
use App\Services\Auth\OtpService;
use App\Services\Auth\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign in with a one-time code sent to the account's email address or verified mobile number.
 *
 * The answer to "send me a code" is always the same, whether or not an account exists, so the form
 * cannot be used to find out who is registered.
 */
class OtpLoginController extends Controller
{
    private const SESSION_KEY = 'login_code';

    public function send(Request $request, OtpService $otp): RedirectResponse
    {
        $validated = $request->validate([
            'channel' => ['required', 'in:email,sms'],
            'destination' => ['required', 'string', 'max:190'],
        ]);

        $channel = $validated['channel'];
        $destination = $channel === OtpService::CHANNEL_EMAIL ? strtolower(trim($validated['destination'])) : Phone::normalize($validated['destination']);
        if ($destination === null || ($channel === OtpService::CHANNEL_EMAIL && ! filter_var($destination, FILTER_VALIDATE_EMAIL))) {
            throw ValidationException::withMessages(['destination' => $channel === OtpService::CHANNEL_EMAIL ? 'Please enter a valid email address.' : 'Please enter a valid mobile number.']);
        }

        $account = $this->accountFor($channel, $destination);
        if ($account !== null) {
            try {
                $wait = $otp->issue($channel, $destination, 'login');
            } catch (RuntimeException) {
                return back()->withInput()->with('error', 'We could not send the code just now. Please try again in a minute.');
            }
            if ($wait !== null) {
                $request->session()->put(self::SESSION_KEY, ['channel' => $channel, 'destination' => $destination]);

                return redirect()->route('login.code')->with('warning', "Please wait {$wait} seconds before asking for another code.");
            }
        }

        $request->session()->put(self::SESSION_KEY, ['channel' => $channel, 'destination' => $destination]);

        return redirect()->route('login.code')->with('success', 'If an account matches, we have sent a code. It works for '.config('otp.expires_minutes').' minutes.');
    }

    public function form(Request $request): View|RedirectResponse
    {
        $pending = $request->session()->get(self::SESSION_KEY);
        if (! is_array($pending)) {
            return redirect()->route('login');
        }

        return view('auth.login-code', [
            'channel' => $pending['channel'],
            'shown' => $pending['channel'] === OtpService::CHANNEL_SMS ? Phone::mask($pending['destination']) : $pending['destination'],
        ]);
    }

    public function verify(Request $request, OtpService $otp, LoginCompleter $completer): Response
    {
        $request->validate(['code' => ['required', 'string', 'max:12']]);

        $pending = $request->session()->get(self::SESSION_KEY);
        if (! is_array($pending)) {
            return redirect()->route('login')->with('error', 'Please ask for a new code.');
        }

        $account = $this->accountFor($pending['channel'], $pending['destination']);
        $valid = $otp->verify($pending['channel'], $pending['destination'], 'login', (string) $request->input('code'));
        if (! $valid || $account === null) {
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired.']);
        }

        $request->session()->forget(self::SESSION_KEY);
        if ($pending['channel'] === OtpService::CHANNEL_EMAIL && $account->email_verified_at === null) {
            $account->forceFill(['email_verified_at' => now()])->save();
        }

        return $completer->complete($request, $account, $pending['channel'] === OtpService::CHANNEL_EMAIL ? 'email_code' : 'sms_code', $request->boolean('remember', true));
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);

        return redirect()->route('login');
    }

    private function accountFor(string $channel, string $destination): ?User
    {
        if (Auth::check()) {
            return null;
        }

        return $channel === OtpService::CHANNEL_EMAIL
            ? User::query()->where('email', $destination)->first()
            : User::query()->where('phone', $destination)->whereNotNull('phone_verified_at')->first();
    }
}
