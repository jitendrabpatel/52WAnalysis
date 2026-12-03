@extends('layouts.app')

@section('title', 'Create users - InvestingIQ')

@php
    $inputClass = 'w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white';
    $created = session('created_user');
@endphp

@section('content')
<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">Create users</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">Make a demo, test or hand-set-up account with a temporary password. The email counts as verified, so no code is sent. Admin accounts cannot be created here.</p>
    </header>

    @if($created)
        <div class="rounded-2xl border border-amber-500/40 bg-amber-500/10 p-5 text-sm text-slate-900 dark:text-white" role="status">
            <div class="font-extrabold">{{ ($created['reset'] ?? false) ? 'New temporary password for' : 'Account created for' }} {{ $created['name'] }}</div>
            <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 font-mono text-sm">
                <dt class="font-sans text-xs font-bold text-slate-500">Username (email)</dt><dd>{{ $created['email'] }}</dd>
                <dt class="font-sans text-xs font-bold text-slate-500">Temporary password</dt><dd class="select-all font-bold">{{ $created['password'] }}</dd>
            </dl>
            <p class="mt-2 text-xs font-semibold text-amber-800 dark:text-amber-300">Copy this now: the password is not stored in readable form and will not be shown again.{{ $created['must_change'] ? ' They will be asked to choose their own password at first sign-in.' : '' }}</p>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.created-users.store') }}" class="glass-card grid gap-4 rounded-2xl p-5 sm:grid-cols-2">
        @csrf
        <label class="space-y-1 text-xs">
            <span class="block font-bold text-slate-600 dark:text-slate-300">Name</span>
            <input type="text" name="name" value="{{ old('name') }}" required maxlength="100" class="{{ $inputClass }}">
            @error('name')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
        </label>
        <label class="space-y-1 text-xs">
            <span class="block font-bold text-slate-600 dark:text-slate-300">Email (their username)</span>
            <input type="email" name="email" value="{{ old('email') }}" required maxlength="255" class="{{ $inputClass }}">
            @error('email')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
        </label>
        <label class="space-y-1 text-xs">
            <span class="block font-bold text-slate-600 dark:text-slate-300">Temporary password (leave empty to generate one)</span>
            <input type="text" name="password" value="{{ old('password') }}" minlength="8" maxlength="100" autocomplete="off" class="{{ $inputClass }} font-mono">
            @error('password')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
        </label>
        <div class="grid grid-cols-2 gap-3">
            <label class="space-y-1 text-xs">
                <span class="block font-bold text-slate-600 dark:text-slate-300">Plan</span>
                <select name="plan" class="{{ $inputClass }}">
                    @foreach($plans as $key => $label)
                        <option value="{{ $key }}" @selected(old('plan', 'TRIAL') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('plan')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
            </label>
            <label class="space-y-1 text-xs">
                <span class="block font-bold text-slate-600 dark:text-slate-300">Paid plan lasts (days)</span>
                <input type="number" name="days" value="{{ old('days', 30) }}" min="1" max="3650" class="{{ $inputClass }}">
                @error('days')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
            </label>
        </div>
        <label class="flex items-center gap-2 text-xs font-semibold text-slate-700 dark:text-slate-300 sm:col-span-2">
            <input type="hidden" name="must_change_password" value="0">
            <input type="checkbox" name="must_change_password" value="1" @checked(old('must_change_password', '1') === '1') class="rounded border-slate-300">
            Ask them to choose their own password at first sign-in
        </label>
        <div class="sm:col-span-2">
            <button type="submit" data-loading-label="Creating…" class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white shadow hover:bg-indigo-500">Create user</button>
        </div>
    </form>

    <section class="glass-card overflow-x-auto rounded-2xl p-5">
        <h2 class="mb-3 text-sm font-extrabold text-slate-900 dark:text-white">Accounts created here</h2>
        @if($users->isEmpty())
            <p class="text-xs text-slate-500 dark:text-slate-400">None yet.</p>
        @else
            <table class="w-full text-left text-xs">
                <thead class="text-slate-500 dark:text-slate-400">
                    <tr><th class="py-1.5 pr-3">Name</th><th class="pr-3">Email</th><th class="pr-3">Plan</th><th class="pr-3">Password</th><th class="pr-3">Last sign-in</th><th></th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-slate-800 dark:divide-slate-800 dark:text-slate-200">
                    @foreach($users as $row)
                        <tr>
                            <td class="py-2 pr-3 font-semibold">{{ $row->name }}</td>
                            <td class="pr-3">{{ $row->email }}</td>
                            <td class="pr-3">{{ $row->subscription_tier }} · {{ $row->subscription_status }}</td>
                            <td class="pr-3">{{ $row->must_change_password ? 'Temporary' : 'Chosen by user' }}</td>
                            <td class="pr-3">{{ $row->last_login_at?->timezone('Asia/Kolkata')->format('d M, h:i A') ?? 'Never' }}</td>
                            <td class="space-x-2 whitespace-nowrap text-right">
                                <form method="POST" action="{{ route('admin.created-users.reset', $row) }}" class="inline" onsubmit="return confirm('Set a new temporary password for {{ $row->email }}?');">
                                    @csrf
                                    <button type="submit" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">Reset password</button>
                                </form>
                                <form method="POST" action="{{ route('admin.created-users.destroy', $row) }}" class="inline" onsubmit="return confirm('Delete {{ $row->email }}? This cannot be undone.');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="font-bold text-rose-600 hover:underline">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
</div>
@endsection
