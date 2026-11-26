@extends('layouts.app')

@section('title', 'Verify your details - InvestingIQ')

@php
    $codeClass = 'w-full rounded-xl border border-slate-300 bg-white px-3.5 py-3 text-center font-mono text-xl tracking-[0.4em] text-slate-900 shadow-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-900 dark:text-white';
@endphp

@section('content')
<x-auth.card title="Verify your details" subtitle="Enter the two codes we just sent. This confirms the email and mobile number really are yours.">
    <form method="POST" action="{{ route('register.verify.post') }}" class="space-y-5">
        @csrf
        <div>
            <label for="email-code" class="mb-1.5 flex items-center justify-between text-xs font-bold text-slate-700 dark:text-slate-300">
                <span>Code from email <span class="font-normal text-slate-400">({{ $email }})</span></span>
                @if($emailOk)<span class="text-emerald-600 dark:text-emerald-400">✓ Verified</span>@endif
            </label>
            @unless($emailOk)
                <input type="text" id="email-code" name="email_code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="••••••" class="{{ $codeClass }}">
                @error('email_code')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
            @endunless
        </div>
        <div>
            <label for="phone-code" class="mb-1.5 flex items-center justify-between text-xs font-bold text-slate-700 dark:text-slate-300">
                <span>Code from SMS <span class="font-normal text-slate-400">({{ $phone }})</span></span>
                @if($phoneOk)<span class="text-emerald-600 dark:text-emerald-400">✓ Verified</span>@endif
            </label>
            @unless($phoneOk)
                <input type="text" id="phone-code" name="phone_code" required inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="••••••" class="{{ $codeClass }}">
                @error('phone_code')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
            @endunless
        </div>
        <button type="submit" data-loading-label="Creating your account…" class="w-full rounded-xl bg-gradient-to-r from-indigo-600 to-emerald-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:opacity-95">
            Create my account and start the trial
        </button>
    </form>

    <div class="flex items-center justify-between border-t border-slate-100 pt-4 text-xs dark:border-slate-800">
        <form method="POST" action="{{ route('register.resend') }}">
            @csrf
            <button type="submit" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">Send new codes</button>
        </form>
        <a href="{{ route('register') }}" class="font-semibold text-slate-500 hover:underline dark:text-slate-400">Change my details</a>
    </div>
</x-auth.card>
@endsection
