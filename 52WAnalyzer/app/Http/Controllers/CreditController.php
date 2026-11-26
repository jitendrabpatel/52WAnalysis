<?php

namespace App\Http\Controllers;

use App\Models\CreditTransaction;
use App\Models\Payment;
use App\Services\CreditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CreditController extends Controller
{
    public function index(Request $request, CreditService $credits): View
    {
        $user = $request->user();
        $credits->ensureAllowances($user);
        $user->refresh();

        return view('credits.index', [
            'balance' => (int) $user->credit_balance,
            'isExempt' => $credits->isExempt($user),
            'packs' => config('credits.packs'),
            'canPurchase' => (bool) config('credits.sandbox_payments'),
            'ledger' => $user->creditTransactions()->limit(50)->get(),
            'allowances' => config('credits.monthly_allowance'),
        ]);
    }

    /**
     * Pack prices are read from config, never from the request. Until a real
     * gateway verifies payments, purchasing only works when sandbox payments
     * are explicitly enabled (local development and tests).
     */
    public function purchase(Request $request, CreditService $credits): RedirectResponse
    {
        $validated = $request->validate(['pack' => ['required', 'string']]);
        $pack = config("credits.packs.{$validated['pack']}");

        if ($pack === null) {
            return back()->with('error', 'That credit pack does not exist.');
        }
        if (! config('credits.sandbox_payments')) {
            return back()->with('error', 'Online credit purchases are not enabled yet. Please contact support to add credits.');
        }

        $user = $request->user();
        $payment = Payment::query()->create([
            'user_id' => $user->id,
            'gateway' => 'SANDBOX',
            'gateway_order_id' => 'order_'.Str::upper(Str::random(12)),
            'gateway_payment_id' => 'pay_'.Str::upper(Str::random(12)),
            'plan_tier' => 'CREDITS',
            'billing_cycle' => 'ONE_TIME',
            'amount' => $pack['price'],
            'currency' => 'INR',
            'payment_method' => 'SANDBOX',
            'status' => 'SUCCESS',
            'gateway_response' => ['sandbox' => true, 'pack' => $validated['pack']],
        ]);

        $credits->grant(
            $user,
            (int) $pack['credits'],
            CreditTransaction::TYPE_PURCHASE,
            "{$pack['label']} ({$pack['credits']} credits)",
            'payment-'.$payment->id,
            ['payment_id' => $payment->id],
        );

        return redirect()->route('credits.index')->with('success', "{$pack['credits']} credits added.");
    }
}
