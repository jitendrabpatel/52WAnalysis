@extends('layouts.app')

@section('title', 'Receipt '.$payment->invoice_number.' - InvestingIQ')

@section('content')
<div class="mx-auto max-w-2xl space-y-4">
    <div class="flex items-center justify-between print:hidden">
        <a href="{{ route('profile') }}" class="text-xs font-bold text-indigo-700 hover:underline dark:text-indigo-300">← My account</a>
        <button type="button" onclick="window.print()" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-indigo-500">Print / save as PDF</button>
    </div>

    <article class="rounded-2xl border border-slate-200 bg-white p-8 text-slate-900 shadow-sm print:border-0 print:shadow-none">
        <header class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 pb-4">
            <div>
                <h1 class="text-xl font-black">{{ $seller['gstin'] ? 'Tax invoice' : 'Payment receipt' }}</h1>
                <p class="text-sm text-slate-500">No. <strong class="font-mono text-slate-800">{{ $payment->invoice_number }}</strong> · {{ $payment->paid_at->timezone('Asia/Kolkata')->format('j M Y') }}</p>
            </div>
            <div class="text-right text-sm">
                <p class="font-bold">{{ $seller['name'] }}</p>
                @if($seller['address'])<p class="text-slate-600">{{ $seller['address'] }}</p>@endif
                @if($seller['gstin'])<p class="text-slate-600">GSTIN {{ $seller['gstin'] }}</p>@endif
                @if($seller['email'])<p class="text-slate-600">{{ $seller['email'] }}</p>@endif
            </div>
        </header>

        <section class="grid grid-cols-2 gap-4 border-b border-slate-200 py-4 text-sm">
            <div>
                <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Billed to</p>
                <p class="font-semibold">{{ $payment->user->name }}</p>
                <p class="text-slate-600">{{ $payment->user->email }}</p>
            </div>
            <div class="text-right">
                <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Payment</p>
                <p class="text-slate-600">{{ ucfirst(strtolower($payment->payment_method)) }} via Razorpay</p>
                <p class="font-mono text-xs text-slate-500">{{ $payment->gateway_payment_id }}</p>
            </div>
        </section>

        <table class="mt-4 w-full text-sm">
            <thead class="text-xs uppercase tracking-wider text-slate-500">
                <tr><th class="py-2 text-left">Description</th><th class="py-2 text-right">Amount</th></tr>
            </thead>
            <tbody>
                <tr class="border-t border-slate-100">
                    <td class="py-2">
                        {{ config('plans.plans.'.$payment->plan_tier.'.name') }} plan, {{ $payment->billing_cycle === 'ANNUAL' ? 'yearly' : 'monthly' }} subscription
                        <span class="block text-xs text-slate-500">{{ $payment->period_starts_at->timezone('Asia/Kolkata')->format('j M Y') }} to {{ $payment->period_ends_at->timezone('Asia/Kolkata')->format('j M Y') }} @if($seller['sac_code']) · SAC {{ $seller['sac_code'] }} @endif</span>
                    </td>
                    <td class="py-2 text-right font-mono">{{ \App\Models\Payment::rupees($payment->base_paise) }}</td>
                </tr>
                <tr><td class="py-1 text-slate-600">GST @ {{ (int) round(config('plans.gst_rate', 0.18) * 100) }}%</td><td class="py-1 text-right font-mono">{{ \App\Models\Payment::rupees($payment->gst_paise) }}</td></tr>
                <tr class="border-t-2 border-slate-300 text-base font-black"><td class="py-2">Total paid</td><td class="py-2 text-right font-mono">{{ \App\Models\Payment::rupees($payment->total_paise) }}</td></tr>
            </tbody>
        </table>

        <p class="mt-6 text-[11px] leading-relaxed text-slate-500">
            @unless($seller['gstin'])
                This is a payment receipt. A GST tax invoice will show the supplier's GSTIN.
            @endunless
            Subscription to data, analytics and education tools; not investment advice.
        </p>
    </article>
</div>
@endsection
