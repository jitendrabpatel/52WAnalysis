@extends('layouts.app')

@section('title', 'Request '.$ticket->reference.' - Support desk')

@section('content')
<div class="mx-auto max-w-5xl space-y-5">
    <a href="{{ route('admin.support.index') }}" class="text-xs font-bold text-indigo-700 hover:underline dark:text-indigo-300">← Support desk</a>

    @if(session('status'))
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm font-semibold text-emerald-800 dark:text-emerald-300" role="status">{{ session('status') }}</div>
    @endif

    <div class="grid grid-cols-1 gap-5 lg:grid-cols-[1fr_18rem]">
        <div class="space-y-4">
            <header class="glass-panel rounded-2xl p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="font-mono text-xs font-bold text-slate-500">{{ $ticket->reference }} · {{ $ticket->categoryLabel() }}@if($ticket->priority === 'high') · <span class="text-rose-600">High priority</span>@endif</div>
                        <h1 class="mt-1 text-xl font-black text-slate-900 dark:text-white">{{ $ticket->subject }}</h1>
                    </div>
                    @include('contact._status')
                </div>
            </header>

            <ol class="space-y-3" aria-label="Conversation">
                @foreach($ticket->messages as $message)
                    <li class="rounded-2xl border p-4 text-sm {{ $message->internal ? 'border-dashed border-amber-400 bg-amber-50 dark:bg-amber-500/10' : ($message->author === 'support' ? 'border-indigo-300 bg-indigo-50 dark:border-indigo-500/40 dark:bg-indigo-500/10' : 'border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900') }}">
                        <div class="mb-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">
                            {{ $message->internal ? 'Internal note (not shown to the customer)' : ($message->author === 'support' ? 'Support reply' : $ticket->name) }} · {{ $message->created_at->timezone('Asia/Kolkata')->format('d M Y, H:i') }}
                        </div>
                        <p class="whitespace-pre-line text-slate-800 dark:text-slate-200">{{ $message->body }}</p>
                    </li>
                @endforeach
            </ol>

            <form method="POST" action="{{ route('admin.support.update', $ticket) }}" class="glass-card space-y-3 rounded-2xl p-5">
                @csrf
                @method('PUT')
                <label class="block space-y-1">
                    <span class="block text-xs font-bold text-slate-700 dark:text-slate-300">Reply or note</span>
                    <textarea name="message" rows="5" maxlength="5000" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">{{ old('message') }}</textarea>
                    @error('message')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
                </label>
                <div class="flex flex-wrap items-end gap-4">
                    <label class="space-y-1 text-xs">
                        <span class="block font-bold text-slate-700 dark:text-slate-300">Status</span>
                        <select name="status" class="rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                            @foreach(\App\Models\SupportTicket::STATUSES as $key => $label)
                                <option value="{{ $key }}" @selected(old('status', $ticket->status === 'open' ? 'in_progress' : $ticket->status) === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="flex items-center gap-2 text-xs text-slate-700 dark:text-slate-300"><input type="checkbox" name="internal" value="1" class="rounded"> Internal note only (the customer is not told)</label>
                    <button type="submit" class="ml-auto rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white shadow hover:bg-indigo-500">Save &amp; notify</button>
                </div>
            </form>
        </div>

        <aside class="glass-card h-fit space-y-2 rounded-2xl p-5 text-xs text-slate-700 dark:text-slate-300">
            <h2 class="text-sm font-extrabold text-slate-900 dark:text-white">Customer</h2>
            <p><strong>{{ $ticket->name }}</strong></p>
            <p><a href="mailto:{{ $ticket->email }}" class="text-indigo-600 underline dark:text-indigo-300">{{ $ticket->email }}</a></p>
            <p><a href="tel:{{ $ticket->phone }}" class="text-indigo-600 underline dark:text-indigo-300">{{ $ticket->phone }}</a></p>
            <p>{{ $ticket->user ? 'Registered user ('.$ticket->user->subscription_tier.')' : 'Not signed in when writing' }}</p>
            <p>Opened {{ $ticket->created_at->timezone('Asia/Kolkata')->format('d M Y, H:i') }}</p>
            @if($ticket->resolved_at)<p>Resolved {{ $ticket->resolved_at->timezone('Asia/Kolkata')->format('d M Y, H:i') }}</p>@endif
            @if($ticket->page_url)<p class="break-all">From page: {{ $ticket->page_url }}</p>@endif
        </aside>
    </div>
</div>
@endsection
