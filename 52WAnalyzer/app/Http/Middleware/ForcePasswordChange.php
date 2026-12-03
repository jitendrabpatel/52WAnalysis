<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a user whose password an admin set on the change-password page until they choose their own.
 */
class ForcePasswordChange
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! $user->must_change_password || $request->routeIs('password.change', 'password.change.update', 'logout')) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'data' => null, 'meta' => (object) [], 'message' => 'Please change your temporary password first.'], 403);
        }

        return redirect()->route('password.change');
    }
}
