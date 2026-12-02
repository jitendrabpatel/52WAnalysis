<?php

namespace App\Http\Middleware;

use App\Services\Auth\SingleDeviceSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a browser out when the same subscriber has since signed in on another device.
 */
class EnforceSingleDevice
{
    public const MESSAGE = 'You were signed out because your account was signed in on another device. Each plan can be used on one device at a time.';

    public function __construct(private readonly SingleDeviceSession $devices) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || $this->devices->isCurrentDevice($request, $user)) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'data' => null, 'meta' => (object) [], 'message' => self::MESSAGE], 401);
        }

        return redirect()->route('login')->with('error', self::MESSAGE);
    }
}
