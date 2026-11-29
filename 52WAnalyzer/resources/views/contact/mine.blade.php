@extends('layouts.app')

@section('title', 'My requests - InvestingIQ')

@section('content')
<div class="mx-auto max-w-4xl space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">My requests</h1>
        <a href="{{ route('contact.create') }}" class="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow hover:bg-indigo-500">New request</a>
    </div>

    @if($tickets->isEmpty())
        <div class="glass-card rounded-2xl p-6 text-sm text-slate-600 dark:text-slate-300">You have not sent any requests yet.</div>
    @else
        <ul class="divide-y divide-slate-200 overflow-hidden rounded-2xl border border-slate-200 bg-white dark:divide-slate-800 dark:border-slate-800 dark:bg-slate-900">
            @foreach($tickets as $ticket)
                <li>
                    <a href="{{ route('contact.show', $ticket) }}" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 hover:bg-slate-50 dark:hover:bg-slate-800/50">
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-bold text-slate-900 dark:text-white">{{ $ticket->subject }}</span>
                            <span class="text-[11px] text-slate-500 dark:text-slate-400"><span class="font-mono">{{ $ticket->reference }}</span> · {{ $ticket->categoryLabel() }} · {{ $ticket->updated_at->timezone('Asia/Kolkata')->format('d M Y') }}</span>
                        </span>
                        @include('contact._status')
                    </a>
                </li>
            @endforeach
        </ul>
        {{ $tickets->links() }}
    @endif
</div>
@endsection
