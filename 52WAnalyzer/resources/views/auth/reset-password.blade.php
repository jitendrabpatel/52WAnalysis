@extends('layouts.app')

@section('title', 'Choose a new password - InvestingIQ')

@php
    $inputClass = 'w-full px-3.5 py-2.5 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl text-sm text-slate-900 dark:text-white placeholder-slate-400 focus:ring-2 focus:ring-indigo-500 focus:outline-none shadow-sm';
@endphp

@section('content')
<x-auth.card title="Choose a new password" subtitle="Use at least 8 characters. You will be asked to sign in again afterwards.">
    <form method="POST" action="{{ route('password.update') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div>
            <label for="reset-email" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">Email address</label>
            <input type="email" id="reset-email" name="email" value="{{ old('email', $email) }}" required autocomplete="email" class="{{ $inputClass }}">
            @error('email')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>
        <div>
            <label for="reset-password" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">New password</label>
            <input type="password" id="reset-password" name="password" required autofocus autocomplete="new-password" minlength="8" class="{{ $inputClass }}">
            @error('password')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>
        <div>
            <label for="reset-confirm" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">Repeat new password</label>
            <input type="password" id="reset-confirm" name="password_confirmation" required autocomplete="new-password" class="{{ $inputClass }}">
        </div>
        <button type="submit" data-loading-label="Saving…" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:bg-indigo-500">Save new password</button>
    </form>
</x-auth.card>
@endsection
