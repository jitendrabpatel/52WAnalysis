@extends('layouts.app')

@section('title', 'Support desk - InvestingIQ')

@section('content')
<div class="space-y-6">
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">Support desk</h1>
            <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">Complaints, data errors, suggestions and feedback from the Contact Us page. High-priority requests are listed first.</p>
        </div>
        <div class="flex flex-wrap gap-2 text-xs">
            @foreach(\App\Models\SupportTicket::STATUSES as $key => $label)
                <span class="rounded-full border border-slate-200 bg-white px-2.5 py-1 font-semibold text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300">{{ $label }}: {{ $counts[$key] ?? 0 }}</span>
            @endforeach
        </div>
    </header>

    @if(session('status'))
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm font-semibold text-emerald-800 dark:text-emerald-300" role="status">{{ session('status') }}</div>
    @endif

    <form method="POST" action="{{ route('admin.support.settings') }}" class="glass-card rounded-2xl p-5">
        @csrf
        @method('PUT')
        <label class="block space-y-1">
            <span class="block text-sm font-extrabold text-slate-900 dark:text-white">Email new requests to</span>
            <span class="block text-xs text-slate-500 dark:text-slate-400">One or more addresses, separated by commas. Leave empty to only see requests here.</span>
            <div class="flex flex-col gap-2 sm:flex-row">
                <input type="text" name="notification_emails" value="{{ old('notification_emails', implode(', ', $notificationEmails)) }}" placeholder="support@yourcompany.in, you@gmail.com" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                <button type="submit" class="shrink-0 rounded-xl bg-indigo-600 px-4 py-2 text-sm font-bold text-white shadow hover:bg-indigo-500">Save</button>
            </div>
            @error('notification_emails')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
        </label>
        @if($notificationEmails === [])
            <p class="mt-2 text-xs font-semibold text-amber-700 dark:text-amber-300">No address set yet: new requests are not being emailed to anyone.</p>
        @endif
        @if(config('mail.default') === 'log')
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Email is not set up on this server yet (MAIL_MAILER=log), so emails are written to the log file instead of being sent.</p>
        @endif
    </form>

    <form method="GET" action="{{ route('admin.support.index') }}" class="flex flex-wrap items-end gap-3">
        <label class="space-y-1 text-xs">
            <span class="block font-bold text-slate-600 dark:text-slate-300">Status</span>
            <select name="status" class="rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                <option value="active" @selected($status === 'active')>Needs attention</option>
                <option value="all" @selected($status === 'all')>All</option>
                @foreach(\App\Models\SupportTicket::STATUSES as $key => $label)
                    <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="space-y-1 text-xs">
            <span class="block font-bold text-slate-600 dark:text-slate-300">Type</span>
            <select name="category" class="rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                <option value="">All types</option>
                @foreach(\App\Models\SupportTicket::CATEGORIES as $key => $label)
                    <option value="{{ $key }}" @selected($category === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="space-y-1 text-xs">
            <span class="block font-bold text-slate-600 dark:text-slate-300">Search</span>
            <input type="search" name="search" value="{{ $search }}" placeholder="Reference, name, email, mobile, subject" class="w-72 rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
        </label>
        <button type="submit" class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-bold text-slate-800 hover:border-indigo-400 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100">Filter</button>
    </form>

    @if($tickets->isEmpty())
        <div class="glass-card rounded-2xl p-6 text-sm text-slate-600 dark:text-slate-300">No requests match.</div>
    @else
        <x-ui.data-table label="Support requests" caption="Support requests" export-name="support-requests">
            <thead>
                <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
                    <th class="px-4 py-3">Request</th><th class="px-4 py-3">Customer</th><th class="px-4 py-3">Type</th><th class="px-4 py-3">Status</th><th class="px-4 py-3 text-right">Messages</th><th class="px-4 py-3 text-right">Updated</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                @foreach($tickets as $ticket)
                    <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                        <td class="px-4 py-3" data-label="Request">
                            <a href="{{ route('admin.support.show', $ticket) }}" class="font-bold text-slate-900 underline decoration-dotted underline-offset-4 hover:text-indigo-700 dark:text-white">{{ $ticket->subject }}</a>
                            <div class="text-[11px] text-slate-500"><span class="font-mono">{{ $ticket->reference }}</span>@if($ticket->priority === 'high') · <span class="font-bold text-rose-600">High priority</span>@endif</div>
                        </td>
                        <td class="px-4 py-3 text-xs" data-label="Customer">{{ $ticket->name }}<div class="text-slate-500">{{ $ticket->email }} · {{ $ticket->phone }}</div></td>
                        <td class="px-4 py-3 text-xs" data-label="Type">{{ $ticket->categoryLabel() }}</td>
                        <td class="px-4 py-3" data-label="Status">@include('contact._status')</td>
                        <td class="px-4 py-3 text-right font-mono text-xs" data-label="Messages">{{ $ticket->public_messages_count }}</td>
                        <td class="px-4 py-3 text-right text-xs text-slate-500" data-label="Updated">{{ $ticket->updated_at->timezone('Asia/Kolkata')->format('d M, H:i') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-ui.data-table>
        {{ $tickets->links() }}
    @endif
</div>
@endsection
