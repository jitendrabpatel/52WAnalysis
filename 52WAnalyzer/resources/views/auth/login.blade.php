@extends('layouts.app')

@section('title', 'Sign In - InvestingIQ')

@php
    $inputClass = 'w-full px-3.5 py-2.5 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl text-sm text-slate-900 dark:text-white placeholder-slate-400 focus:ring-2 focus:ring-indigo-500 focus:outline-none shadow-sm';
    $googleReady = filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    $startTab = old('channel') === 'sms' ? 'sms' : (old('channel') === 'email' ? 'email' : 'password');
@endphp

@section('content')
<x-auth.card title="Welcome back" subtitle="Sign in to your intelligent algorithmic trading terminal">

    {{-- One-tap methods first: they are the quickest on a phone --}}
    <div class="space-y-2.5">
        <div data-passkey-wrap class="space-y-2">
            <button type="button" data-passkey-login class="flex w-full items-center justify-center gap-2 rounded-xl bg-slate-900 px-4 py-3 text-sm font-bold text-white shadow-lg transition hover:bg-slate-800 disabled:opacity-60 dark:bg-white dark:text-slate-900 dark:hover:bg-slate-200">
                <span aria-hidden="true">🔐</span> Sign in with fingerprint, face or screen lock
            </button>
            <p data-passkey-message class="hidden" role="alert"></p>
        </div>

        @if($googleReady)
            <a href="{{ route('auth.google') }}" class="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm font-bold text-slate-800 shadow-sm transition hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:hover:bg-slate-800">
                <svg class="h-4 w-4" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.5 5.4 2.6 13.2l7.9 6.1C12.4 13.6 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.5 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.7c-.6 3-2.3 5.5-4.8 7.2l7.5 5.8c4.4-4.1 7.1-10.1 7.1-17.5z"/><path fill="#FBBC05" d="M10.5 28.7c-.5-1.4-.8-3-.8-4.7s.3-3.2.8-4.7l-7.9-6.1C.9 16.4 0 20.1 0 24s.9 7.6 2.6 10.8l7.9-6.1z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.5-5.8c-2.1 1.4-4.9 2.3-8.4 2.3-6.3 0-11.6-4.1-13.5-9.8l-7.9 6.1C6.5 42.6 14.6 48 24 48z"/></svg>
                Continue with Google
            </a>
        @endif
    </div>

    <div class="flex items-center gap-3 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
        <span class="h-px flex-1 bg-slate-200 dark:bg-slate-800"></span> or <span class="h-px flex-1 bg-slate-200 dark:bg-slate-800"></span>
    </div>

    {{-- Method tabs --}}
    <div class="space-y-4" id="login-methods" data-start="{{ $startTab }}">
        <div class="grid grid-cols-3 gap-1 rounded-xl bg-slate-100 p-1 text-xs font-bold dark:bg-slate-800/70" role="tablist" aria-label="Sign-in method">
            @foreach(['password' => 'Password', 'email' => 'Email code', 'sms' => 'Mobile code'] as $key => $label)
                <button type="button" role="tab" data-tab="{{ $key }}" aria-selected="false"
                        class="rounded-lg px-2 py-2 text-slate-600 transition dark:text-slate-300">{{ $label }}</button>
            @endforeach
        </div>

        <form data-panel="password" method="POST" action="{{ route('login.post') }}" class="space-y-4">
            @csrf
            <div>
                <label for="login-email" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">Email address</label>
                <input type="email" id="login-email" name="email" value="{{ old('email') }}" required autocomplete="email webauthn" inputmode="email" placeholder="you@example.com" class="{{ $inputClass }}">
                @error('email')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
            </div>
            <div>
                <div class="mb-1.5 flex items-center justify-between">
                    <label for="login-password" class="text-xs font-bold text-slate-700 dark:text-slate-300">Password</label>
                    <a href="{{ route('password.request') }}" class="text-[11px] font-bold text-indigo-600 hover:underline dark:text-indigo-400">Forgot password?</a>
                </div>
                <input type="password" id="login-password" name="password" required autocomplete="current-password" placeholder="••••••••" class="{{ $inputClass }}">
                @error('password')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
            </div>
            <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-slate-600 dark:text-slate-400">
                <input type="checkbox" name="remember" checked class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 dark:border-slate-700">
                <span>Keep me signed in on this device</span>
            </label>
            <button type="submit" data-loading-label="Signing in…" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:bg-indigo-500">Sign in</button>
        </form>

        @foreach(['email' => ['Email address', 'email', 'you@example.com', 'email'], 'sms' => ['Mobile number', 'tel', '98765 43210', 'tel']] as $channel => [$label, $type, $placeholder, $autocomplete])
            <form data-panel="{{ $channel }}" method="POST" action="{{ route('login.code.send') }}" class="hidden space-y-4">
                @csrf
                <input type="hidden" name="channel" value="{{ $channel }}">
                <div>
                    <label for="code-{{ $channel }}" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">{{ $label }}</label>
                    <input type="{{ $type }}" id="code-{{ $channel }}" name="destination" value="{{ old('channel') === $channel ? old('destination') : '' }}" required autocomplete="{{ $autocomplete }}" placeholder="{{ $placeholder }}" class="{{ $inputClass }}">
                    @if(old('channel') === $channel)
                        @error('destination')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
                    @endif
                    <p class="mt-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                        {{ $channel === 'email' ? 'We will email you a 6-digit code. No password needed.' : 'We will text you a 6-digit code. Works for numbers you have verified on your account.' }}
                    </p>
                </div>
                <button type="submit" data-loading-label="Sending code…" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:bg-indigo-500">Send me a code</button>
            </form>
        @endforeach
    </div>

    <div class="space-y-3 border-t border-slate-100 pt-4 text-center dark:border-slate-800">
        <p class="text-xs text-slate-600 dark:text-slate-400">
            New here?
            <a href="{{ route('register') }}" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">Start your 7-day free trial →</a>
        </p>
    </div>

    @if(config('app.demo_logins'))
        <div class="space-y-2 rounded-2xl border border-amber-300 bg-amber-50 p-3.5 dark:border-amber-800/60 dark:bg-amber-950/30">
            <div class="text-[11px] font-bold text-amber-900 dark:text-amber-200">🧪 Developer demo accounts (local only)</div>
            <div class="grid grid-cols-3 gap-1.5 text-[10px] font-bold">
                @foreach(['admin' => '🛡️ Admin', 'elite' => '👑 Elite', 'pro' => '⭐ Pro', 'starter' => '🚀 Starter', 'trial' => '🎁 Trial', 'expired' => '🔒 Expired'] as $who => $label)
                    <button type="button" data-demo="{{ $who }}@algodhara.com" class="rounded-lg border border-amber-300 bg-white px-2 py-1.5 text-amber-800 shadow-xs hover:bg-amber-100 dark:border-amber-800/60 dark:bg-slate-800 dark:text-amber-200">{{ $label }}</button>
                @endforeach
            </div>
        </div>
    @endif
</x-auth.card>
@endsection

@push('scripts')
    @vite('resources/js/passkeys.js')
    <script>
    (() => {
        const root = document.getElementById('login-methods');
        if (!root) { return; }
        const tabs = root.querySelectorAll('[data-tab]');
        const panels = root.querySelectorAll('[data-panel]');
        const select = (key) => {
            tabs.forEach((tab) => {
                const active = tab.dataset.tab === key;
                tab.setAttribute('aria-selected', String(active));
                tab.className = `rounded-lg px-2 py-2 transition ${active ? 'bg-white text-indigo-700 shadow-sm dark:bg-slate-900 dark:text-indigo-300' : 'text-slate-600 dark:text-slate-300'}`;
            });
            panels.forEach((panel) => {
                const show = panel.dataset.panel === key;
                panel.classList.toggle('hidden', !show);
                if (show) { panel.querySelector('input:not([type=hidden])')?.focus({ preventScroll: true }); }
            });
        };
        tabs.forEach((tab) => tab.addEventListener('click', () => select(tab.dataset.tab)));
        select(root.dataset.start || 'password');

        document.querySelectorAll('[data-demo]').forEach((button) => button.addEventListener('click', () => {
            select('password');
            document.getElementById('login-email').value = button.dataset.demo;
            document.getElementById('login-password').focus();
        }));
    })();
    </script>
@endpush
