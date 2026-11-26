@extends('layouts.app')

@section('title', 'Reset your password - InvestingIQ')

@section('content')
<x-auth.card title="Reset your password" subtitle="Enter your email and we will send you a link to choose a new one. Prefer not to use a password? Go back and sign in with a one-time code.">
    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <div>
            <label for="forgot-email" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">Email address</label>
            <input type="email" id="forgot-email" name="email" value="{{ old('email') }}" required autofocus autocomplete="email" inputmode="email" placeholder="you@example.com"
                   class="w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            @error('email')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>
        <button type="submit" data-loading-label="Sending…" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:bg-indigo-500">Email me a reset link</button>
    </form>
    <div class="border-t border-slate-100 pt-4 text-center text-xs dark:border-slate-800">
        <a href="{{ route('login') }}" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">← Back to sign in</a>
    </div>
</x-auth.card>
@endsection
