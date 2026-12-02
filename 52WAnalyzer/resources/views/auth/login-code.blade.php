@extends('layouts.app')

@section('title', 'Enter your code - InvestingIQ')

@section('content')
<x-auth.card title="Enter your code" :subtitle="'We sent a 6-digit code to '.$shown.'. It works for '.config('otp.expires_minutes').' minutes.'">
    <form method="POST" action="{{ route('login.code.verify') }}" class="space-y-4">
        @csrf
        <div>
            <label for="otp-code" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">6-digit code</label>
            <input type="text" id="otp-code" name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="••••••"
                   class="w-full rounded-xl border border-slate-300 bg-white px-3.5 py-3 text-center font-mono text-2xl tracking-[0.5em] text-slate-900 shadow-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            @error('code')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>
        <button type="submit" data-loading-label="Checking…" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:bg-indigo-500">Sign in</button>
    </form>

    <div class="flex items-center justify-between border-t border-slate-100 pt-4 text-xs dark:border-slate-800">
        <form method="POST" action="{{ route('login.code.send') }}">
            @csrf
            <input type="hidden" name="channel" value="{{ $channel }}">
            <input type="hidden" name="destination" value="{{ session('login_code.destination') }}">
            <button type="submit" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">Send a new code</button>
        </form>
        <form method="POST" action="{{ route('login.code.cancel') }}">
            @csrf
            <button type="submit" class="font-semibold text-slate-500 hover:underline dark:text-slate-400">Use another method</button>
        </form>
    </div>
    <p class="border-t border-slate-100 pt-3 text-center text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
        Nothing arrived? Check your Spam folder. A code is sent only to an existing account, so if you have not signed up yet,
        <a href="{{ route('register') }}" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">create your account</a> first.
    </p>
</x-auth.card>
@endsection
