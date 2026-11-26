@extends('layouts.app')

@section('title', 'Add your portfolio from your broker - InvestingIQ')

@section('content')
@php($isAdminUser = auth()->user()?->isAdmin())
<div class="mx-auto max-w-4xl space-y-6">
    <div>
        <a href="{{ route('portfolio.index') }}" class="text-xs font-semibold text-cyan-700 hover:underline dark:text-cyan-300">← Back to Portfolio</a>
        <h1 class="mt-1 font-heading text-2xl font-black tracking-tight text-slate-900 dark:text-white">Add your portfolio from your broker</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">
            Bring in your real holdings in a few minutes, without typing anything. We will walk you through it.
        </p>
    </div>

    <x-broker-steps :current="1" />

    <section class="glass-panel rounded-2xl p-5" aria-label="Choose your broker">
        <h2 class="text-sm font-bold text-slate-900 dark:text-white">Step 1 · Which broker do you use?</h2>
        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
            @foreach($providers as $key => $provider)
                @php($existing = $connections->where('provider', $key))
                <div class="flex flex-col justify-between rounded-xl border border-slate-200 p-4 dark:border-slate-800 {{ $provider->isConfigured() ? '' : 'opacity-70' }}">
                    <div>
                        <h3 class="text-base font-extrabold text-slate-900 dark:text-white">{{ $provider->label() }}</h3>
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                            {{ config("brokers.providers.{$key}.login_hint", 'You will log in on the broker\'s own website.') }}
                        </p>
                        @foreach($existing as $connection)
                            <p class="mt-2 text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                                ✓ {{ $connection->broker_user_name ?: 'Account' }} ({{ $connection->broker_user_id }}) is already connected.
                            </p>
                        @endforeach
                    </div>
                    <div class="mt-4">
                        @if($provider->isConfigured())
                            <a href="{{ route('brokers.start', $key) }}" class="inline-flex w-full items-center justify-center rounded-xl bg-cyan-600 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-cyan-500">
                                {{ $existing->isEmpty() ? 'Select '.\Illuminate\Support\Str::before($provider->label(), ' (') : 'Connect another account' }} →
                            </a>
                        @else
                            <span class="inline-flex w-full items-center justify-center rounded-xl bg-slate-100 px-4 py-2.5 text-sm font-bold text-slate-500 dark:bg-slate-800 dark:text-slate-400">Not available yet</span>
                            @if($isAdminUser)
                                <p class="mt-2 rounded-lg bg-amber-500/10 p-2 text-[11px] leading-relaxed text-amber-900 dark:text-amber-200">
                                    <strong>Admin:</strong> add this broker's API keys to <code class="font-mono">.env</code> and register
                                    <code class="break-all font-mono">{{ $redirectUris[$key] }}</code> as its redirect URL
                                    (<a href="{{ config("brokers.providers.{$key}.console_url") }}" target="_blank" rel="noopener noreferrer" class="underline">developer console</a>).
                                    @if(config("brokers.providers.{$key}.admin_note")) {{ config("brokers.providers.{$key}.admin_note") }} @endif
                                </p>
                            @endif
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        <div class="mt-5 rounded-xl bg-slate-50 p-4 text-xs text-slate-600 dark:bg-slate-800/50 dark:text-slate-300">
            <strong>Use a different broker, or prefer not to connect?</strong>
            You can still
            <a href="{{ route('portfolio.index') }}#portfolio-import" class="font-bold text-cyan-700 underline dark:text-cyan-300">upload a holdings file (CSV)</a>
            from your broker or add transactions by hand in the Portfolio page.
        </div>
    </section>

    <section class="glass-panel rounded-2xl p-5" aria-label="Common questions">
        <h2 class="text-sm font-bold text-slate-900 dark:text-white">Common questions</h2>
        <div class="mt-3 divide-y divide-slate-200 text-sm dark:divide-slate-800">
            <details class="py-3">
                <summary class="cursor-pointer font-semibold text-slate-900 dark:text-white">Is my broker password safe?</summary>
                <p class="mt-2 text-xs leading-relaxed text-slate-600 dark:text-slate-400">You type your password only on your broker's own website, never here. We cannot see it. The broker gives us a temporary access token, which we store encrypted.</p>
            </details>
            <details class="py-3">
                <summary class="cursor-pointer font-semibold text-slate-900 dark:text-white">Can you buy or sell on my behalf?</summary>
                <p class="mt-2 text-xs leading-relaxed text-slate-600 dark:text-slate-400">No. We only ask the broker for your list of holdings. This app never places, changes or cancels orders.</p>
            </details>
            <details class="py-3">
                <summary class="cursor-pointer font-semibold text-slate-900 dark:text-white">Why do I have to log in again every day?</summary>
                <p class="mt-2 text-xs leading-relaxed text-slate-600 dark:text-slate-400">Indian brokers switch off all API access every morning by regulation (around 6 AM for Zerodha, 3:30 AM for Upstox). Your portfolio and its history stay; just tap <em>Reconnect</em> to refresh it.</p>
            </details>
            <details class="py-3">
                <summary class="cursor-pointer font-semibold text-slate-900 dark:text-white">How do I remove access?</summary>
                <p class="mt-2 text-xs leading-relaxed text-slate-600 dark:text-slate-400">Open Portfolio and press <em>Disconnect</em> on the broker. We revoke the token and delete it. Your imported portfolio stays unless you delete it.</p>
            </details>
        </div>
    </section>
</div>
@endsection
