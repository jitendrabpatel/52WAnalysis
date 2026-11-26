@extends('layouts.app')

@section('title', 'Verify your mobile number - InvestingIQ')

@php
    $inputClass = 'w-full px-3.5 py-2.5 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl text-sm text-slate-900 dark:text-white placeholder-slate-400 focus:ring-2 focus:ring-indigo-500 focus:outline-none shadow-sm';
    $trialPending = $user->role === 'guest' && $user->trial_ends_at === null;
@endphp

@section('content')
<x-auth.card title="Verify your mobile number"
             :badge="$trialPending ? '🎁 Verifying starts your 7-day free trial' : null"
             subtitle="We send a one-time code by SMS. A verified number also lets you sign in with a code and receive alerts.">
    <form method="POST" action="{{ route('phone.send') }}" class="space-y-3">
        @csrf
        <div>
            <label for="verify-phone" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">Mobile number</label>
            <input type="tel" id="verify-phone" name="phone" value="{{ old('phone', $user->phone) }}" required autocomplete="tel" inputmode="tel" placeholder="98765 43210" class="{{ $inputClass }}">
            @error('phone')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>
        <button type="submit" data-loading-label="Sending…" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:bg-indigo-500">
            {{ $sentTo ? 'Send a new code' : 'Send me a code' }}
        </button>
    </form>

    @if($sentTo)
        <form method="POST" action="{{ route('phone.confirm') }}" class="space-y-3 border-t border-slate-100 pt-4 dark:border-slate-800">
            @csrf
            <label for="phone-otp" class="block text-xs font-bold text-slate-700 dark:text-slate-300">Enter the code sent to {{ $sentTo }}</label>
            <input type="text" id="phone-otp" name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="••••••"
                   class="w-full rounded-xl border border-slate-300 bg-white px-3.5 py-3 text-center font-mono text-xl tracking-[0.4em] text-slate-900 shadow-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            @error('code')<span class="block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
            <button type="submit" data-loading-label="Checking…" class="w-full rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-emerald-500/25 transition hover:bg-emerald-500">Verify</button>
        </form>
    @endif
</x-auth.card>
@endsection
