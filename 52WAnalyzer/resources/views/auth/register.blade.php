@extends('layouts.app')

@section('title', 'Create your account - InvestingIQ')

@php
    $inputClass = 'w-full px-3.5 py-2.5 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl text-sm text-slate-900 dark:text-white placeholder-slate-400 focus:ring-2 focus:ring-indigo-500 focus:outline-none shadow-sm';
    $googleReady = filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    $methods = ['email' => 'Email code', 'password' => 'Password', 'sms' => 'SMS code'];
    $startMethod = old('method', $errors->has('password') ? 'password' : 'email');
    if ($startMethod === 'sms' && ! $smsAvailable) { $startMethod = 'email'; }
@endphp

@section('content')
<x-auth.card title="Create your account" badge="🎁 7-DAY FREE TRIAL"
             subtitle="Full access to 52-week-high breakouts, Volume Gainers and analytics for 7 days. No card needed.">

    @if($googleReady)
        <a href="{{ route('auth.google') }}" class="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm font-bold text-slate-800 shadow-sm transition hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:hover:bg-slate-800">
            <svg class="h-4 w-4" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.5 5.4 2.6 13.2l7.9 6.1C12.4 13.6 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.1 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.4c-.5 2.9-2.2 5.3-4.6 6.9l7.1 5.5c4.2-3.9 7.2-9.6 7.2-16.9z"/><path fill="#FBBC05" d="M10.5 28.7c-.5-1.4-.8-2.9-.8-4.7s.3-3.3.8-4.7l-7.9-6.1C.9 16.4 0 20.1 0 24s.9 7.6 2.6 10.8l7.9-6.1z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.1-5.5c-2 1.4-4.6 2.3-8.8 2.3-6.3 0-11.6-4.1-13.5-9.8l-7.9 6.1C6.5 42.6 14.6 48 24 48z"/></svg>
            Continue with Google
        </a>
        <div class="flex items-center gap-3 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
            <span class="h-px flex-1 bg-slate-200 dark:bg-slate-800"></span> or <span class="h-px flex-1 bg-slate-200 dark:bg-slate-800"></span>
        </div>
    @endif

    <form method="POST" action="{{ route('register.post') }}" id="signup-form" class="space-y-4" data-start="{{ $startMethod }}">
        @csrf
        <div>
            <label for="reg-name" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">Full name</label>
            <input type="text" id="reg-name" name="name" value="{{ old('name') }}" required autofocus autocomplete="name" placeholder="Your full name" class="{{ $inputClass }}">
            @error('name')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>
        <div>
            <label for="reg-email" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">Email address</label>
            <input type="email" id="reg-email" name="email" value="{{ old('email') }}" required autocomplete="email" inputmode="email" placeholder="you@example.com" class="{{ $inputClass }}">
            @error('email')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>

        <fieldset class="space-y-3">
            <legend class="mb-1.5 text-xs font-bold text-slate-700 dark:text-slate-300">How do you want to sign in?</legend>
            <div class="grid grid-cols-3 gap-1 rounded-xl bg-slate-100 p-1 text-xs font-bold dark:bg-slate-800/70" role="radiogroup">
                @foreach($methods as $key => $label)
                    @php($disabled = $key === 'sms' && ! $smsAvailable)
                    <label data-method-tab="{{ $key }}" @if($disabled) title="SMS codes are coming soon" @endif
                           class="cursor-pointer rounded-lg px-2 py-2 text-center transition {{ $disabled ? 'cursor-not-allowed opacity-50' : '' }}">
                        <input type="radio" name="method" value="{{ $key }}" class="sr-only" @checked($startMethod === $key) @disabled($disabled)>
                        {{ $label }}@if($disabled)<span class="block text-[9px] font-semibold uppercase tracking-wide text-slate-400">soon</span>@endif
                    </label>
                @endforeach
            </div>
            @error('method')<span class="block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror

            <div data-panel="email" class="rounded-xl bg-indigo-50/60 px-3.5 py-3 text-xs leading-relaxed text-slate-600 dark:bg-indigo-500/10 dark:text-slate-300">
                We email you a 6-digit code. Enter it and you are in. No password to remember; you can sign in the same way next time.
            </div>
            <div data-panel="password" class="space-y-3">
                <input type="password" name="password" autocomplete="new-password" minlength="8" placeholder="Choose a password (8+ characters)" class="{{ $inputClass }}">
                <input type="password" name="password_confirmation" autocomplete="new-password" placeholder="Repeat the password" class="{{ $inputClass }}">
                @error('password')<span class="block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
                <p class="text-[11px] text-slate-500 dark:text-slate-400">Your account is created at once. We then email a code to confirm your address, which starts your free trial.</p>
            </div>
            <div data-panel="sms" class="rounded-xl bg-indigo-50/60 px-3.5 py-3 text-xs leading-relaxed text-slate-600 dark:bg-indigo-500/10 dark:text-slate-300">
                We text a 6-digit code to your mobile number below. Enter it and you are in.
            </div>
        </fieldset>

        <div>
            <label for="reg-phone" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">
                Mobile number <span id="phone-note" class="font-normal text-slate-400">(optional, for account alerts)</span>
            </label>
            <input type="tel" id="reg-phone" name="phone" value="{{ old('phone') }}" autocomplete="tel" inputmode="tel" placeholder="98765 43210" class="{{ $inputClass }}">
            @error('phone')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>

        <button type="submit" id="signup-submit" data-loading-label="Please wait…" class="w-full rounded-xl bg-gradient-to-r from-indigo-600 to-emerald-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:opacity-95 disabled:opacity-60">
            Send me a code
        </button>
        <p class="text-center text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
            By continuing you accept our <a href="{{ route('terms.show') }}" class="underline">terms of use</a>. One free trial per person.
        </p>
    </form>

    <div class="border-t border-slate-100 pt-4 text-center text-xs text-slate-600 dark:border-slate-800 dark:text-slate-400">
        Already have an account?
        <a href="{{ route('login') }}" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">Sign in</a>
    </div>
</x-auth.card>
@endsection

@push('scripts')
    <script>
    (() => {
        const form = document.getElementById('signup-form');
        if (!form) { return; }
        const radios = form.querySelectorAll('input[name="method"]');
        const tabs = form.querySelectorAll('[data-method-tab]');
        const panels = form.querySelectorAll('[data-panel]');
        const phone = document.getElementById('reg-phone');
        const phoneNote = document.getElementById('phone-note');
        const submit = document.getElementById('signup-submit');
        const labels = { email: 'Send me a code', password: 'Create my account', sms: 'Send me an SMS code' };

        const select = (key) => {
            tabs.forEach((tab) => {
                const active = tab.dataset.methodTab === key;
                tab.classList.toggle('bg-white', active);
                tab.classList.toggle('text-indigo-700', active);
                tab.classList.toggle('shadow-sm', active);
                tab.classList.toggle('dark:bg-slate-900', active);
                tab.classList.toggle('text-slate-600', !active);
            });
            panels.forEach((panel) => panel.classList.toggle('hidden', panel.dataset.panel !== key));
            form.querySelectorAll('[data-panel="password"] input').forEach((input) => { input.required = key === 'password'; input.disabled = key !== 'password'; });
            phone.required = key === 'sms';
            phoneNote.textContent = key === 'sms' ? '(we text the code to this number)' : '(optional, for account alerts)';
            submit.textContent = labels[key];
        };

        radios.forEach((radio) => radio.addEventListener('change', () => select(radio.value)));
        select(form.dataset.start || 'email');
    })();
    </script>
@endpush
