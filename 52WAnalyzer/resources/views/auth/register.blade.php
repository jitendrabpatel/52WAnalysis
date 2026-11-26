@extends('layouts.app')

@section('title', 'Start 7-Day Free Trial - InvestingIQ')

@php
    $inputClass = 'w-full px-3.5 py-2.5 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl text-sm text-slate-900 dark:text-white placeholder-slate-400 focus:ring-2 focus:ring-indigo-500 focus:outline-none shadow-sm';
    $googleReady = filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
@endphp

@section('content')
<x-auth.card title="Create your account" badge="🎁 7-DAY FULL PRO ACCESS TRIAL"
             subtitle="Instant access to 52W High breakouts, Volume Gainers and Pro analytics. No credit card required.">

    @if($googleReady)
        <a href="{{ route('auth.google') }}" class="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm font-bold text-slate-800 shadow-sm transition hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:hover:bg-slate-800">
            <svg class="h-4 w-4" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.5 5.4 2.6 13.2l7.9 6.1C12.4 13.6 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.5 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.7c-.6 3-2.3 5.5-4.8 7.2l7.5 5.8c4.4-4.1 7.1-10.1 7.1-17.5z"/><path fill="#FBBC05" d="M10.5 28.7c-.5-1.4-.8-3-.8-4.7s.3-3.2.8-4.7l-7.9-6.1C.9 16.4 0 20.1 0 24s.9 7.6 2.6 10.8l7.9-6.1z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.5-5.8c-2.1 1.4-4.9 2.3-8.4 2.3-6.3 0-11.6-4.1-13.5-9.8l-7.9 6.1C6.5 42.6 14.6 48 24 48z"/></svg>
            Sign up with Google
        </a>
        <div class="flex items-center gap-3 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
            <span class="h-px flex-1 bg-slate-200 dark:bg-slate-800"></span> or <span class="h-px flex-1 bg-slate-200 dark:bg-slate-800"></span>
        </div>
    @endif

    <form method="POST" action="{{ route('register.post') }}" class="space-y-4">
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
        <div>
            <label for="reg-phone" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">Mobile number <span class="font-normal text-slate-400">(we verify it by SMS; also used for alerts)</span></label>
            <input type="tel" id="reg-phone" name="phone" value="{{ old('phone') }}" required autocomplete="tel" inputmode="tel" placeholder="98765 43210" class="{{ $inputClass }}">
            @error('phone')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>

        <details class="rounded-xl border border-slate-200 px-3.5 py-2.5 text-xs dark:border-slate-800" {{ $errors->has('password') ? 'open' : '' }}>
            <summary class="cursor-pointer font-bold text-slate-700 dark:text-slate-300">Set a password (optional)</summary>
            <p class="mt-2 text-[11px] text-slate-500 dark:text-slate-400">Skip this if you prefer to sign in with a one-time code, Google or your fingerprint. You can add a password later.</p>
            <div class="mt-3 space-y-3">
                <input type="password" name="password" autocomplete="new-password" minlength="8" placeholder="At least 8 characters" class="{{ $inputClass }}">
                <input type="password" name="password_confirmation" autocomplete="new-password" placeholder="Repeat password" class="{{ $inputClass }}">
                @error('password')<span class="block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
            </div>
        </details>

        <button type="submit" data-loading-label="Sending codes…" class="w-full rounded-xl bg-gradient-to-r from-indigo-600 to-emerald-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:opacity-95">
            🚀 Continue: verify email and mobile
        </button>
        <p class="text-center text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
            Next we send a code to your email and another by SMS. The free trial is for one person per mobile number.
        </p>
    </form>

    <div class="border-t border-slate-100 pt-4 text-center text-xs text-slate-600 dark:border-slate-800 dark:text-slate-400">
        Already have an account?
        <a href="{{ route('login') }}" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">Sign in</a>
    </div>
</x-auth.card>
@endsection
