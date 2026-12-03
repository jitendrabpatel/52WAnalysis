@extends('layouts.app')

@section('title', 'Change password - InvestingIQ')

@php
    $inputClass = 'w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-900 dark:text-white';
@endphp

@section('content')
<x-auth.card title="Change your password"
             :badge="$forced ? 'Please choose your own password to continue' : null"
             :subtitle="$forced ? 'Your account was set up with a temporary password. Choose a new one that only you know.' : 'Enter your current password, then a new one.'">
    <form method="POST" action="{{ route('password.change.update') }}" class="space-y-4">
        @csrf
        @method('PUT')
        <div>
            <label for="current_password" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">{{ $forced ? 'Temporary password' : 'Current password' }}</label>
            <input type="password" id="current_password" name="current_password" required autofocus autocomplete="current-password" class="{{ $inputClass }}">
            @error('current_password')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>
        <div>
            <label for="password" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">New password (8+ characters)</label>
            <input type="password" id="password" name="password" required minlength="8" autocomplete="new-password" class="{{ $inputClass }}">
            @error('password')<span class="mt-1 block text-xs font-semibold text-rose-500">{{ $message }}</span>@enderror
        </div>
        <div>
            <label for="password_confirmation" class="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300">Repeat new password</label>
            <input type="password" id="password_confirmation" name="password_confirmation" required minlength="8" autocomplete="new-password" class="{{ $inputClass }}">
        </div>
        <button type="submit" data-loading-label="Saving…" class="w-full rounded-xl bg-gradient-to-r from-indigo-600 to-emerald-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:opacity-95">
            Save new password
        </button>
    </form>
    @if($forced)
        <form method="POST" action="{{ route('logout') }}" class="text-center text-xs">
            @csrf
            <button type="submit" class="font-semibold text-slate-500 hover:underline dark:text-slate-400">Sign out instead</button>
        </form>
    @endif
</x-auth.card>
@endsection
