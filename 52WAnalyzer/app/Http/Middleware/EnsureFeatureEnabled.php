<?php

namespace App\Http\Middleware;

use App\Services\FeatureAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route guard driven by Admin Panel > Feature Access: `feature:simulation_lab`.
 */
class EnsureFeatureEnabled
{
    public function __construct(private readonly FeatureAccess $features) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $user = $request->user();

        if ($this->features->allows($feature, $user)) {
            return $next($request);
        }

        $onHold = $this->features->isOnHold($feature);

        // Plan locks always redirect (as the old tier middleware did); only a feature
        // on hold answers API clients directly.
        if ($onHold && $request->expectsJson()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'meta' => (object) [],
                'message' => 'This feature is temporarily unavailable.',
            ], 503);
        }

        if ($user === null) {
            return redirect()->route('login')
                ->with('warning', 'Please sign in or start your 7-day Free Trial to access this premium facility.');
        }

        if ($onHold) {
            return redirect()->route('dashboard')
                ->with('warning', 'This feature is temporarily unavailable. We will let you know when it is back.');
        }

        // The user's plan normally includes this feature, so an admin turned it off for their category.
        if ($this->features->defaultFor($feature, $this->features->categoryFor($user))) {
            return redirect()->route('dashboard')
                ->with('warning', 'This feature is not available for your account type right now.');
        }

        // Admin-only features are not sold by any plan, so do not send people to pricing for them.
        if (config("features.catalog.{$feature}.default") === 'admin') {
            return redirect()->route('dashboard')
                ->with('warning', 'This feature is not available for your account yet.');
        }

        $tier = $this->features->requiredTier($feature);

        return redirect()->route('pricing.index', ['required_tier' => $tier])
            ->with('error', "⚡ Premium Feature Locked: Upgrade to the [{$tier}] tier or higher to access this facility.");
    }
}
