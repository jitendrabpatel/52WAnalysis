@extends('layouts.app')

@section('title', 'Payments - InvestingIQ')

@php
    $input = 'w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white';
    $statusTone = ['SUCCESS' => 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300', 'FAILED' => 'bg-rose-500/10 text-rose-700 dark:text-rose-300', 'CREATED' => 'bg-slate-500/10 text-slate-600 dark:text-slate-300'];
@endphp

@section('content')
<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">Payments</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">Subscription payments through Razorpay. Razorpay settles the money to the bank account linked in your Razorpay dashboard on its normal settlement cycle.</p>
    </header>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="glass-card rounded-2xl p-4"><p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Collected this month</p><p class="mt-1 font-mono text-2xl font-black text-emerald-600 dark:text-emerald-400">{{ \App\Models\Payment::rupees($totals['month_paise']) }}</p><p class="text-[11px] text-slate-500">{{ $totals['month_count'] }} payments, including GST</p></div>
        <div class="glass-card rounded-2xl p-4"><p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Failed in the last 7 days</p><p class="mt-1 font-mono text-2xl font-black text-slate-800 dark:text-slate-100">{{ $totals['failed_week'] }}</p></div>
        <div class="glass-card rounded-2xl p-4"><p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Mode</p>
            <p class="mt-1 text-2xl font-black {{ $settings['live'] ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400' }}">{{ $settings['key_id'] ? ($settings['live'] ? 'Live' : 'Test') : 'Not set up' }}</p>
            <p class="text-[11px] text-slate-500">{{ $settings['enabled'] ? 'Checkout is on' : 'Checkout is paused' }}</p></div>
    </div>

    <section class="glass-card rounded-2xl p-5" aria-labelledby="razorpay-keys">
        <h2 id="razorpay-keys" class="font-extrabold text-slate-900 dark:text-white">Razorpay keys</h2>
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">From Razorpay Dashboard › Account &amp; Settings › API Keys. Use test keys (rzp_test_…) to try payments without real money, then switch to live keys. Secrets are stored encrypted and never shown again; leave a secret blank to keep the saved one.</p>
        @if($settings['from_env'])
            <p class="mt-2 text-xs font-semibold text-slate-600 dark:text-slate-300">Currently using the keys from the server's .env file. Saving here overrides them.</p>
        @endif
        <form method="POST" action="{{ route('admin.payments.settings') }}" class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
            @csrf
            @method('PUT')
            <label class="space-y-1 text-xs font-bold text-slate-700 dark:text-slate-300">
                <span class="block">Key ID</span>
                <input type="text" name="key_id" value="{{ old('key_id', $settings['key_id']) }}" required autocomplete="off" placeholder="rzp_test_…" class="{{ $input }} font-mono">
                @error('key_id')<span class="block text-rose-600">{{ $message }}</span>@enderror
            </label>
            <label class="space-y-1 text-xs font-bold text-slate-700 dark:text-slate-300">
                <span class="block">Key Secret {!! $settings['secret_set'] ? '<span class="font-normal text-emerald-700 dark:text-emerald-300">saved ('.e($settings['secret_hint']).')</span>' : '' !!}</span>
                <input type="password" name="key_secret" autocomplete="new-password" placeholder="{{ $settings['secret_set'] ? 'Leave blank to keep' : 'Paste the key secret' }}" class="{{ $input }} font-mono">
                @error('key_secret')<span class="block text-rose-600">{{ $message }}</span>@enderror
            </label>
            <label class="space-y-1 text-xs font-bold text-slate-700 dark:text-slate-300">
                <span class="block">Webhook secret {!! $settings['webhook_set'] ? '<span class="font-normal text-emerald-700 dark:text-emerald-300">saved</span>' : '' !!}</span>
                <input type="password" name="webhook_secret" autocomplete="new-password" placeholder="{{ $settings['webhook_set'] ? 'Leave blank to keep' : 'The secret you set on the webhook' }}" class="{{ $input }} font-mono">
            </label>
            <div class="space-y-1 text-xs font-bold text-slate-700 dark:text-slate-300">
                <span class="block">Webhook URL to add in Razorpay (events: payment.captured, payment.failed, order.paid)</span>
                <code class="block break-all rounded-xl bg-slate-100 px-3 py-2 font-mono text-[11px] font-normal text-slate-800 dark:bg-slate-800 dark:text-slate-200">{{ $webhookUrl }}</code>
            </div>
            <label class="inline-flex items-center gap-2 text-sm font-semibold text-slate-700 dark:text-slate-300">
                <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $settings['enabled'])) class="rounded border-slate-300"> Accept payments (untick to pause checkout without removing the keys)
            </label>
            <div class="flex flex-wrap items-center gap-2 md:justify-end">
                <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white hover:bg-indigo-500">Save keys</button>
            </div>
        </form>
        @if($settings['secret_set'])
            <form method="POST" action="{{ route('admin.payments.test') }}" class="mt-3">
                @csrf
                <button type="submit" data-loading-label="Testing…" class="rounded-xl border border-slate-300 px-4 py-2 text-xs font-bold text-slate-700 hover:border-indigo-400 dark:border-slate-700 dark:text-slate-200">Test connection</button>
            </form>
        @endif
    </section>

    <section class="glass-card rounded-2xl p-5" aria-labelledby="payments-list">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="payments-list" class="font-extrabold text-slate-900 dark:text-white">Payments</h2>
            <a href="{{ route('admin.export-transactions') }}" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-bold text-slate-700 hover:border-indigo-400 dark:border-slate-700 dark:text-slate-200">Download CSV</a>
        </div>
        <div class="mt-3 overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                    <tr><th class="py-2 pr-3">Date</th><th class="py-2 pr-3">Customer</th><th class="py-2 pr-3">Plan</th><th class="py-2 pr-3 text-right">Total</th><th class="py-2 pr-3">Status</th><th class="py-2 pr-3">Invoice</th><th class="py-2">Razorpay</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                    @forelse($payments as $payment)
                        <tr>
                            <td class="py-2 pr-3 whitespace-nowrap">{{ ($payment->paid_at ?? $payment->created_at)->timezone('Asia/Kolkata')->format('j M Y, g:i A') }}</td>
                            <td class="py-2 pr-3">{{ $payment->user?->name }}<span class="block text-[10px] text-slate-500">{{ $payment->user?->email }}</span></td>
                            <td class="py-2 pr-3">{{ config('plans.plans.'.$payment->plan_tier.'.name', $payment->plan_tier) }} · {{ strtolower($payment->billing_cycle) }}</td>
                            <td class="py-2 pr-3 text-right font-mono">{{ \App\Models\Payment::rupees($payment->total_paise) }}</td>
                            <td class="py-2 pr-3"><span class="rounded-full px-2 py-0.5 text-[10px] font-bold {{ $statusTone[$payment->status] ?? $statusTone['CREATED'] }}">{{ $payment->status === 'CREATED' ? 'NOT PAID' : $payment->status }}</span>
                                @if($payment->failure_reason)<span class="block text-[10px] text-rose-600">{{ \Illuminate\Support\Str::limit($payment->failure_reason, 60) }}</span>@endif</td>
                            <td class="py-2 pr-3 font-mono">
                                @if($payment->isPaid() && $payment->invoice_number)
                                    <a href="{{ route('payment.receipt', $payment) }}" class="text-indigo-700 hover:underline dark:text-indigo-300">{{ $payment->invoice_number }}</a>
                                @else — @endif
                            </td>
                            <td class="py-2 font-mono text-[10px] text-slate-500">{{ $payment->gateway_payment_id ?? $payment->gateway_order_id ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-6 text-center text-slate-500">No payments yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($payments->hasPages())<div class="mt-3">{{ $payments->links() }}</div>@endif
    </section>

    <section class="glass-card rounded-2xl p-5" aria-labelledby="webhook-events">
        <h2 id="webhook-events" class="font-extrabold text-slate-900 dark:text-white">Latest webhook events</h2>
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Razorpay's server-to-server notices. Each is processed once; failed ones are retried by Razorpay.</p>
        <ul class="mt-3 divide-y divide-slate-200 text-xs dark:divide-slate-800">
            @forelse($webhookEvents as $event)
                <li class="flex flex-wrap justify-between gap-2 py-1.5">
                    <span class="font-mono">{{ $event->event_type }}</span>
                    <span class="{{ $event->status === 'failed' ? 'text-rose-600' : 'text-slate-500' }}">{{ $event->status }}{{ $event->error ? ': '.$event->error : '' }} · {{ \Illuminate\Support\Carbon::parse($event->created_at)->timezone('Asia/Kolkata')->format('j M, g:i A') }}</span>
                </li>
            @empty
                <li class="py-2 text-slate-500">None received yet.</li>
            @endforelse
        </ul>
    </section>
</div>
@endsection
