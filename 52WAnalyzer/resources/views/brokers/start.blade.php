@extends('layouts.app')

@section('title', 'Give permission - InvestingIQ')

@section('content')
@php($brand = \Illuminate\Support\Str::before($provider->label(), ' ('))
<div class="mx-auto max-w-3xl space-y-6">
    <div>
        <a href="{{ route('brokers.index') }}" class="text-xs font-semibold text-cyan-700 hover:underline dark:text-cyan-300">← Choose a different broker</a>
        <h1 class="mt-1 font-heading text-2xl font-black tracking-tight text-slate-900 dark:text-white">Connect {{ $brand }}</h1>
    </div>

    <x-broker-steps :current="2" />

    @if($errors->any())
        <div role="alert" class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-500/30 dark:bg-rose-950/40 dark:text-rose-300">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <section class="glass-panel space-y-5 rounded-2xl p-5">
        <div>
            <h2 class="text-sm font-bold text-slate-900 dark:text-white">Step 2 · What happens next</h2>
            <ol class="mt-3 space-y-3 text-sm text-slate-700 dark:text-slate-300">
                <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-cyan-600 text-xs font-bold text-white">1</span>
                    <span>You tick the permission box below and press <strong>Continue to {{ $brand }}</strong>.</span></li>
                <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-cyan-600 text-xs font-bold text-white">2</span>
                    <span>You are taken to <strong>{{ $brand }}'s own website</strong> to log in. Keep your login details and 2-factor code or OTP ready.</span></li>
                <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-cyan-600 text-xs font-bold text-white">3</span>
                    <span>{{ $brand }} brings you back here. You <strong>review your holdings</strong> and confirm before anything is added.</span></li>
            </ol>
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/5 p-4">
                <h3 class="text-xs font-extrabold uppercase tracking-wider text-emerald-700 dark:text-emerald-300">We will</h3>
                <ul class="mt-2 space-y-1.5 text-xs text-slate-700 dark:text-slate-300">
                    <li>✓ Read the list of shares you hold, with quantity and average price</li>
                    <li>✓ Keep a temporary access token, stored encrypted</li>
                    <li>✓ Refresh your portfolio each evening while the login is valid</li>
                </ul>
            </div>
            <div class="rounded-xl border border-rose-500/30 bg-rose-500/5 p-4">
                <h3 class="text-xs font-extrabold uppercase tracking-wider text-rose-700 dark:text-rose-300">We will never</h3>
                <ul class="mt-2 space-y-1.5 text-xs text-slate-700 dark:text-slate-300">
                    <li>✗ See or store your {{ $brand }} password or PIN</li>
                    <li>✗ Place, change or cancel any order</li>
                    <li>✗ Move money or touch your funds</li>
                </ul>
            </div>
        </div>

        <p class="text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
            {{ $brand }} switches off the access every morning, so you will need to reconnect once a day to refresh. You can remove access any time with <em>Disconnect</em> on the Portfolio page.
        </p>

        <form method="POST" action="{{ route('brokers.authorize', $key) }}" class="space-y-4 border-t border-slate-200 pt-5 dark:border-slate-800">
            @csrf
            <label class="flex cursor-pointer items-start gap-3 text-sm text-slate-800 dark:text-slate-200">
                <input type="checkbox" name="consent" value="1" required class="mt-0.5 h-5 w-5 rounded border-slate-300 text-cyan-600 focus:ring-cyan-500">
                <span>I allow InvestingIQ to read my holdings from my {{ $brand }} account to build my portfolio here. I understand this does not give permission to trade.</span>
            </label>
            <button type="submit" data-loading-label="Taking you to {{ $brand }}…"
                    class="w-full rounded-xl bg-cyan-600 px-5 py-3 text-sm font-bold text-white shadow-lg shadow-cyan-500/25 transition hover:bg-cyan-500 sm:w-auto">
                Continue to {{ $brand }} →
            </button>
        </form>
    </section>
</div>
@endsection
