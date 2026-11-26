<?php

namespace App\Http\Controllers;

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

        $plans = [
            'STARTER' => [
                'name' => 'Starter Trader',
                'tagline' => 'Market signals, fund insights, and portfolio essentials',
                'monthly_price' => 999,
                'annual_price' => 7999,
                'annual_monthly_equiv' => 666,
                'color' => 'blue',
                'badge' => '🚀 Novice Momentum',
                'popular' => false,
                'features' => [
                    'Daily 52-Week High Stocks List' => true,
                    'Volume Gainers Spurt Hub' => true,
                    '7-Day Date Matrix Lookback' => true,
                    '5-Session Re-Emergence Breakouts' => true,
                    'Risk & Position Size Calculator' => true,
                    'Standard Trade Journal (Up to 50 logs)' => true,
                    'Mutual Fund Holdings & Trend Analyzer' => true,
                    'Stock & Mutual Fund Portfolio Manager (manual/CSV)' => true,
                    'Personal Watchlists (10 lists, up to 100 stocks each)' => true,
                    'Historical 52W & Volume JSON Downloads' => false,
                    'Cumulative Intraday 52W & Volume Updates' => false,
                    '10+ & 15+ Session Re-Emergence' => false,
                    'All 23 Pattern Scanners & Candidates' => false,
                    'Avoid List Capital Preservation' => false,
                    'Multi-Strategy Forward Simulator' => false,
                    '1-Click Batch Journal Ingestion' => false,
                ],
            ],
            'PRO' => [
                'name' => 'Pro Swing Trader',
                'tagline' => 'Historical market research, fund analysis, and active investing tools',
                'monthly_price' => 2499,
                'annual_price' => 19999,
                'annual_monthly_equiv' => 1666,
                'color' => 'indigo',
                'badge' => '⭐ MOST POPULAR',
                'popular' => true,
                'features' => [
                    'Daily 52-Week High Stocks List' => true,
                    'Volume Gainers Spurt Hub' => true,
                    'Full Date Matrix (52WH, VG & Confluence)' => true,
                    'Re-Emergence Breakouts (>5, >10, >15 Sessions)' => true,
                    'Risk & Position Size Calculator' => true,
                    'Full Trade Journal with CSV Exports' => true,
                    'Mutual Fund Holdings & Trend Analyzer' => true,
                    'Stock & Mutual Fund Portfolio Manager (manual/CSV)' => true,
                    'Personal Watchlists (10 lists, up to 100 stocks each)' => true,
                    'Historical 52W & Volume JSON Downloads' => true,
                    'Cumulative Intraday 52W & Volume Updates' => false,
                    'All 23 Technical Pattern Scanners' => true,
                    'Trade Candidates Engine (High R:R setups)' => true,
                    'Avoid List Capital Diagnostics' => true,
                    'Basic Strategy Backtest (15 Sessions)' => true,
                    'Full Multi-Strategy Forward Simulator' => false,
                    '1-Click Batch Journal Ingestion' => false,
                ],
            ],
            'ELITE' => [
                'name' => 'Elite Algo Trader',
                'tagline' => 'Pro research plus cumulative intraday data capture and simulations',
                'monthly_price' => 4999,
                'annual_price' => 39999,
                'annual_monthly_equiv' => 3333,
                'color' => 'purple',
                'badge' => '👑 QUANTITATIVE VIP',
                'popular' => false,
                'features' => [
                    'Daily 52-Week High Stocks List' => true,
                    'Volume Gainers Spurt Hub' => true,
                    'Full Date Matrix (52WH, VG & Confluence)' => true,
                    'Re-Emergence Breakouts (>5, >10, >15 Sessions)' => true,
                    'Risk & Position Size Calculator' => true,
                    'Full Trade Journal with CSV Exports' => true,
                    'Mutual Fund Holdings & Trend Analyzer' => true,
                    'Stock & Mutual Fund Portfolio Manager (manual/CSV)' => true,
                    'Personal Watchlists (10 lists, up to 100 stocks each)' => true,
                    'Historical 52W & Volume JSON Downloads' => true,
                    'Cumulative Intraday 52W & Volume Updates' => true,
                    'All 23 Technical Pattern Scanners' => true,
                    'Trade Candidates Engine (High R:R setups)' => true,
                    'Avoid List Capital Diagnostics' => true,
                    'Full Multi-Strategy Forward Simulator (All 6 Models)' => true,
                    '1-Click Batch Journal Ingestion (500+ trades)' => true,
                    'Dual Confluence Overlap Engine' => true,
                    'Priority WhatsApp Alerts & VIP Support' => true,
                ],
            ],
        ];

        foreach ($plans as $tier => &$plan) {
            $plan['monthly_price'] = config("plans.plans.{$tier}.monthly");
            $plan['annual_price'] = config("plans.plans.{$tier}.annual");
            $plan['annual_monthly_equiv'] = config("plans.plans.{$tier}.annual_monthly_equivalent");
        }
        unset($plan);

        $features = app(FeatureAccess::class);
        if (! $features->isOnHold('simulation_lab') && $features->categoryEnabled('simulation_lab', 'starter')) {
            foreach (config('credits.monthly_allowance') as $tier => $credits) {
                $plans[$tier]['features']["Simulation Lab: {$credits} test credits every month"] = true;
            }
        }

        return view('pricing.index', compact('plans', 'billingCycle', 'user', 'requiredTier'));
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
