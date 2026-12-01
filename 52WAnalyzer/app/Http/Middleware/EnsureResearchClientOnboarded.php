<?php

namespace App\Http\Middleware;

use App\Services\Compliance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Registered (SEBI Research Analyst) mode: a client completes KYC and accepts the client terms before
 * seeing recommendations. Does nothing in analytics mode, where users see no recommendations anyway.
 */
class EnsureResearchClientOnboarded
{
    public function __construct(private readonly Compliance $compliance) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->compliance->needsOnboarding($request->user())) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'data' => null, 'meta' => (object) [], 'message' => 'Please complete client onboarding first.'], 403);
            }

            return redirect()->route('client-onboarding.show', ['return' => $request->getRequestUri()]);
        }

        return $next($request);
    }
}
