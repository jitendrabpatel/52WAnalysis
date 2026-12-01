<?php

namespace App\Http\Controllers;

use App\Services\Compliance;
use App\Services\FeatureAccess;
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

        $tier = strtoupper($request->get('tier', 'PRO'));
        $billingCycle = strtoupper($request->get('billing', 'MONTHLY'));

        $priceMatrix = collect(config('plans.plans'))
            ->map(fn (array $plan): array => ['MONTHLY' => $plan['monthly'], 'ANNUAL' => $plan['annual'], 'name' => $plan['name']])
            ->all();

        $planData = $priceMatrix[$tier] ?? $priceMatrix['PRO'];
        $amount = $planData[$billingCycle] ?? $planData['MONTHLY'];
        $gstAmount = round($amount * (float) config('plans.gst_rate', 0.18), 2); // GST in India
        $totalAmount = round($amount + $gstAmount, 2);

        return view('pricing.checkout', compact('user', 'tier', 'billingCycle', 'planData', 'amount', 'gstAmount', 'totalAmount'));
    }
}
