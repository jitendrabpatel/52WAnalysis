@extends('layouts.app')

@section('title', 'Enter your code - InvestingIQ')

@php
    $codeClass = 'w-full rounded-xl border border-slate-300 bg-white px-3.5 py-3 text-center font-mono text-xl tracking-[0.4em] text-slate-900 shadow-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-900 dark:text-white';
    $bySms = $method === 'sms';
@endphp

@section('content')
<x-auth.card :title="$bySms ? 'Check your phone' : 'Check your email'"
             :subtitle="'We sent a 6-digit code to '.$destination.'. It works for 10 minutes.'">
    <form method="POST" action="{{ route('register.verify.post') }}" class="space-y-4">
        @csrf
        <div>
            <label for="signup-code" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">6-digit code</label>
            <input type="text" id="signup-code" name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="••••••" class="{{ $codeClass }}">
            @error('code')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>
        <button type="submit" data-loading-label="Creating your account…" class="w-full rounded-xl bg-gradient-to-r from-indigo-600 to-emerald-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:opacity-95">
            Create my account
        </button>
    </form>

    <div class="flex items-center justify-between border-t border-slate-100 pt-4 text-xs dark:border-slate-800">
        <form method="POST" action="{{ route('register.resend') }}">
            @csrf
            <button type="submit" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">Send a new code</button>
        </form>
        <a href="{{ route('register') }}" class="font-semibold text-slate-500 hover:underline dark:text-slate-400">Change my details</a>
    </div>
    @unless($bySms)
        <p class="text-center text-[11px] text-slate-500 dark:text-slate-400">Nothing in your inbox? Check Spam or Promotions.</p>
    @endunless
</x-auth.card>
@endsection
