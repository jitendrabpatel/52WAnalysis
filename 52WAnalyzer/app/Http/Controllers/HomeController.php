<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The public front door. Visitors see what the product does and what it costs; signed-in users go
 * straight to their dashboard.
 */
class HomeController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('dashboard');
        }

        $billing = strtoupper((string) $request->query('billing', 'MONTHLY')) === 'ANNUAL' ? 'ANNUAL' : 'MONTHLY';

        return view('home', [
            'plans' => config('plans.plans'),
            'billing' => $billing,
            'trialDays' => (int) config('plans.trial_days', 7),
        ]);
    }
}
