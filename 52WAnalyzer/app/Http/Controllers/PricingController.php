<?php

namespace App\Http\Controllers;

use App\Services\Billing\SubscriptionBilling;
use App\Services\Compliance;
use App\Services\FeatureAccess;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\RazorpaySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PricingController extends Controller
{
    /**
     * Display the Subscription Plans & Interactive Comparison Landing Page.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $billingCycle = $request->get('billing', 'MONTHLY'); // MONTHLY or ANNUAL
        $requiredTier = strtoupper($request->get('required_tier', ''));

        $badges = ['STARTER' => '🚀 Get started', 'PRO' => '⭐ MOST POPULAR', 'ELITE' => '👑 EVERYTHING'];
        $colours = ['STARTER' => 'blue', 'PRO' => 'indigo', 'ELITE' => 'purple'];
        $plans = [];
        foreach (array_values(array_keys(config('plans.plans'))) as $column => $tier) {
            $plan = config("plans.plans.{$tier}");
            $plans[$tier] = [
                'name' => $plan['name'],
                'tagline' => $plan['tagline'],
                'monthly_price' => $plan['monthly'],
                'annual_price' => $plan['annual'],
                'annual_monthly_equiv' => $plan['annual_monthly_equivalent'],
                'color' => $colours[$tier] ?? 'indigo',
                'badge' => $badges[$tier] ?? '',
                'popular' => $plan['popular'],
                'features' => $this->featureList($column + 1),
            ];
        }

        $features = app(FeatureAccess::class);
        if (! $features->isOnHold('simulation_lab') && $features->categoryEnabled('simulation_lab', 'starter')) {
            foreach (config('credits.monthly_allowance') as $tier => $credits) {
                $plans[$tier]['features']["Simulation Lab: {$credits} test credits every month"] = true;
            }
        }

        return view('pricing.index', compact('plans', 'billingCycle', 'user', 'requiredTier'));
    }

    /**
     * One plan's column of the comparison in config/plans.php, as "label" => included. A text value is
     * shown after the label; a SEBI-registered operator may describe the scanner as trade candidates.
     *
     * @return array<string, bool>
     */
    private function featureList(int $column): array
    {
        $registered = app(Compliance::class)->isRegistered();
        $list = [];
        foreach (config('plans.features') as $row) {
            $label = $registered && str_starts_with($row[0], 'Breakout Scanner') ? 'Breakout Scanner with rule-based trade plans' : $row[0];
            $value = $row[$column] ?? false;
            $list[is_string($value) ? "{$label}: {$value}" : $label] = $value !== false;
        }

        return $list;
    }

    /**
     * Show Checkout page for a selected plan.
     */
    public function checkout(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            // guest() remembers this page, so signing up or in brings them straight back to checkout.
            return redirect()->guest(route('register'))->with('info', 'Please create your free account before completing checkout.');
        }

        $tier = strtoupper((string) $request->get('tier', 'PRO'));
        $tier = array_key_exists($tier, config('plans.plans')) ? $tier : 'PRO';
        $billingCycle = strtoupper((string) $request->get('billing', 'MONTHLY')) === 'ANNUAL' ? 'ANNUAL' : 'MONTHLY';

        // The same figures the server charges (in paise), so the page and the payment always agree.
        $billing = app(SubscriptionBilling::class);
        $quote = $billing->quote($tier, $billingCycle);
        $planData = ['name' => config("plans.plans.{$tier}.name")];
        $amount = $quote['base_paise'] / 100;
        $gstAmount = $quote['gst_paise'] / 100;
        $totalAmount = $quote['total_paise'] / 100;
        $periodEnd = $billing->periodEndFor($user, $tier, $billingCycle);
        $renewing = $user->subscription_tier === $tier && $user->subscription_ends_at?->isFuture();
        $switching = ! $renewing && $user->subscription_tier && $user->subscription_ends_at?->isFuture() && $user->hasActiveSubscription();
        $paymentsEnabled = app(PaymentGateway::class)->isEnabled();
        $liveMode = app(RazorpaySettings::class)->isLiveMode();

        return view('pricing.checkout', compact('user', 'tier', 'billingCycle', 'planData', 'amount', 'gstAmount', 'totalAmount', 'periodEnd', 'renewing', 'switching', 'paymentsEnabled', 'liveMode'));
    }
}
