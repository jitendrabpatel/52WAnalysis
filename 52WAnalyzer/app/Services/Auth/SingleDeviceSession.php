<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One device at a time per subscriber (admins excepted, config auth.single_device). Each sign-in gives
 * the browser a fresh device token in a long-lived encrypted cookie and stores its hash on the user;
 * a browser whose token no longer matches has been replaced by a newer sign-in and is signed out.
 * A cookie rather than the session id is used so "remember me" keeps working on the current device
 * after its session expires.
 */
class SingleDeviceSession
{
    public const COOKIE = 'iq_device';

    /** Cookie lifetime in minutes (about 400 days, the browser maximum). */
    private const COOKIE_MINUTES = 576000;

    public function appliesTo(?User $user): bool
    {
        if ($user === null || ! config('auth.single_device.enabled', true)) {
            return false;
        }

        return ! ($user->isAdmin() && config('auth.single_device.exempt_admins', true));
    }

    /**
     * Make this browser the user's only signed-in device.
     */
    public function claim(Request $request, User $user): void
    {
        if (! $this->appliesTo($user)) {
            return;
        }

        $token = Str::random(48);
        $user->forceFill(['current_device_token' => hash('sha256', $token)])->save();
        Cookie::queue(Cookie::make(self::COOKIE, $token, self::COOKIE_MINUTES, httpOnly: true, sameSite: 'lax'));

        // Sign other browsers out straight away where sessions are stored in the database; the check
        // on each request covers every other case.
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }
    }

    /**
     * Whether this browser is still the user's current device.
     */
    public function isCurrentDevice(Request $request, User $user): bool
    {
        if (! $this->appliesTo($user) || $user->current_device_token === null) {
            // Accounts that have not signed in since this rule started are left alone until they do.
            return true;
        }

        $token = (string) $request->cookie(self::COOKIE, '');

        return $token !== '' && hash_equals($user->current_device_token, hash('sha256', $token));
    }
}
