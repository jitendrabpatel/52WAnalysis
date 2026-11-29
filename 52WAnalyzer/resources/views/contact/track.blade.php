@extends('layouts.app')

@section('title', 'Track a request - InvestingIQ')

@section('content')
<div class="mx-auto max-w-md space-y-5">
    <header>
        <a href="{{ route('contact.create') }}" class="text-xs font-bold text-indigo-700 hover:underline dark:text-indigo-300">← Contact us</a>
        <h1 class="mt-1 text-2xl font-black tracking-tight text-slate-900 dark:text-white">Track a request</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">Enter the reference number from your confirmation email and the email address you used.</p>
    </header>
    <form method="POST" action="{{ route('contact.lookup') }}" class="glass-card space-y-4 rounded-2xl p-5">
        @csrf
        <label class="block space-y-1">
            <span class="block text-xs font-bold text-slate-700 dark:text-slate-300">Reference number</span>
            <input type="text" name="reference" value="{{ old('reference', $reference) }}" required maxlength="20" placeholder="IQ-2611-000123" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 font-mono text-sm uppercase dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            @error('reference')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
        </label>
        <label class="block space-y-1">
            <span class="block text-xs font-bold text-slate-700 dark:text-slate-300">Email</span>
            <input type="email" name="email" value="{{ old('email', auth()->user()?->email) }}" required maxlength="190" autocomplete="email" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            @error('email')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
        </label>
        <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-bold text-white shadow hover:bg-indigo-500">Show my request</button>
    </form>
</div>
@endsection
