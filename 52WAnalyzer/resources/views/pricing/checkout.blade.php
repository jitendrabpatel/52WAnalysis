@extends('layouts.app')

@section('title', 'Checkout - InvestingIQ')

@section('content')
<div class="max-w-3xl mx-auto py-6 space-y-6">

    <div class="flex items-center justify-between border-b border-slate-200 dark:border-slate-800 pb-4">
        <div>
            <span class="text-xs font-bold text-emerald-600 dark:text-emerald-400">🔒 Secure payment by Razorpay</span>
            <h1 class="text-2xl font-black text-slate-900 dark:text-white tracking-tight mt-0.5">Complete your subscription</h1>
        </div>
        <a href="{{ route('pricing.index') }}" class="text-xs text-slate-500 hover:text-slate-800 dark:hover:text-white">← Change plan</a>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-5 gap-6">
        <div class="md:col-span-3 space-y-4">
            <div class="glass-panel p-6 rounded-2xl border border-slate-200 dark:border-slate-800 space-y-4">
                <h2 class="text-sm font-bold text-slate-900 dark:text-white uppercase tracking-wider">Pay securely</h2>
                <p class="text-sm text-slate-600 dark:text-slate-300">
                    Pay by UPI, card, net banking or wallet in Razorpay's secure window. Your
                    <strong>{{ $planData['name'] }}</strong> plan starts as soon as the payment is confirmed and runs until
                    <strong>{{ $periodEnd->timezone('Asia/Kolkata')->format('j M Y') }}</strong>.
                    @if($renewing)
                        <span class="block mt-1 text-xs text-emerald-700 dark:text-emerald-300">You are renewing early: the new period starts when your current one ends, so you lose no days.</span>
                    @elseif($switching)
                        <span class="block mt-1 text-xs text-amber-700 dark:text-amber-300">You are switching from {{ config('plans.plans.'.$user->subscription_tier.'.name') }}: the new plan starts straight away.</span>
                    @endif
                </p>

                @if($paymentsEnabled)
                    <button type="button" id="pay-button" data-tier="{{ $tier }}" data-cycle="{{ $billingCycle }}"
                            class="w-full py-3 px-4 bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-500 hover:to-teal-500 disabled:opacity-60 disabled:cursor-progress text-white font-bold text-sm rounded-xl shadow-lg transition flex items-center justify-center gap-2">
                        <span>🔒</span> <span id="pay-label">Pay ₹{{ number_format($totalAmount, 2) }}</span>
                    </button>
                    <p id="pay-message" role="status" aria-live="polite" class="hidden rounded-lg px-3 py-2 text-xs font-semibold"></p>
                    @unless($liveMode)
                        <p class="text-[11px] text-amber-700 dark:text-amber-300">Test mode: no real money is taken. Use Razorpay's test cards or test UPI ID.</p>
                    @endunless
                @else
                    <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm font-semibold text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">
                        Online payment is not available right now. Please <a href="{{ route('contact.create') }}" class="underline">contact us</a> to activate a plan.
                    </p>
                @endif
            </div>
        </div>

        <div class="md:col-span-2 space-y-4">
            <div class="glass-panel p-6 rounded-2xl border border-slate-200 dark:border-slate-800 space-y-4">
                <h2 class="text-sm font-bold text-slate-900 dark:text-white uppercase tracking-wider">Order summary</h2>
                <div class="space-y-3 text-xs">
                    <div class="flex items-center justify-between"><span class="text-slate-500">Plan</span><span class="font-bold text-slate-900 dark:text-white">{{ $planData['name'] }}</span></div>
                    <div class="flex items-center justify-between"><span class="text-slate-500">Billing</span><span class="font-bold text-indigo-600 dark:text-indigo-400">{{ $billingCycle === 'ANNUAL' ? 'Yearly' : 'Monthly' }}</span></div>
                    <div class="flex items-center justify-between pt-2 border-t border-slate-100 dark:border-slate-800"><span class="text-slate-500">Plan price</span><span class="font-semibold text-slate-800 dark:text-slate-200">₹{{ number_format($amount, 2) }}</span></div>
                    <div class="flex items-center justify-between"><span class="text-slate-500">GST ({{ (int) round(config('plans.gst_rate', 0.18) * 100) }}%)</span><span class="font-semibold text-slate-800 dark:text-slate-200">₹{{ number_format($gstAmount, 2) }}</span></div>
                    <div class="flex items-center justify-between pt-3 border-t-2 border-slate-200 dark:border-slate-800 text-sm"><span class="font-extrabold text-slate-900 dark:text-white">Total</span><span class="font-black text-emerald-600 dark:text-emerald-400">₹{{ number_format($totalAmount, 2) }}</span></div>
                </div>
                <ul class="pt-4 border-t border-slate-100 dark:border-slate-800 text-[11px] text-slate-500 space-y-1.5">
                    <li>✓ Plan active as soon as the payment is confirmed</li>
                    <li>✓ Receipt with invoice number emailed to you</li>
                    <li>✓ No auto-debit: you renew only when you choose, with a reminder before the plan ends</li>
                </ul>
            </div>
        </div>
    </div>
</div>

@if($paymentsEnabled)
    <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
    <script>
        (() => {
            const button = document.getElementById('pay-button');
            const label = document.getElementById('pay-label');
            const message = document.getElementById('pay-message');
            const csrf = document.querySelector('meta[name="csrf-token"]').content;
            const originalLabel = label.textContent;

            const show = (text, tone) => {
                message.textContent = text;
                message.className = 'rounded-lg px-3 py-2 text-xs font-semibold ' + (tone === 'error'
                    ? 'bg-rose-50 text-rose-800 dark:bg-rose-500/10 dark:text-rose-300'
                    : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200');
            };
            const busy = (on, text) => {
                button.disabled = on;
                label.textContent = on ? text : originalLabel;
            };
            const post = async (url, body) => {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(body),
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok) {
                    throw new Error(data.message || 'Something went wrong. Please try again.');
                }
                return data;
            };

            button.addEventListener('click', async () => {
                busy(true, 'Opening secure payment…');
                message.classList.add('hidden');
                let order;
                try {
                    order = await post(@json(route('payment.order')), { tier: button.dataset.tier, billing_cycle: button.dataset.cycle });
                } catch (error) {
                    busy(false);
                    show(error.message, 'error');
                    return;
                }

                const checkout = new Razorpay({
                    key: order.key_id,
                    amount: order.amount,
                    currency: order.currency,
                    order_id: order.order_id,
                    name: order.name,
                    description: order.description,
                    prefill: order.prefill,
                    theme: { color: '#4f46e5' },
                    handler: async (result) => {
                        busy(true, 'Confirming payment…');
                        show('Payment received. Confirming it with Razorpay…', 'info');
                        try {
                            const verified = await post(@json(route('payment.verify')), {
                                razorpay_order_id: result.razorpay_order_id,
                                razorpay_payment_id: result.razorpay_payment_id,
                                razorpay_signature: result.razorpay_signature,
                            });
                            window.location.assign(verified.redirect);
                        } catch (error) {
                            busy(false);
                            show(error.message, 'error');
                        }
                    },
                    modal: {
                        ondismiss: () => {
                            busy(false);
                            show('Payment cancelled. You have not been charged.', 'info');
                        },
                    },
                });
                checkout.on('payment.failed', (response) => {
                    busy(false);
                    show('Payment failed: ' + (response.error?.description || 'please try again or use another method.'), 'error');
                });
                checkout.open();
            });
        })();
    </script>
@endif
@endsection
