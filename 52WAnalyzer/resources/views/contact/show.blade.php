@extends('layouts.app')

@section('title', 'Request '.$ticket->reference.' - InvestingIQ')

@section('content')
<div class="mx-auto max-w-3xl space-y-5">
    <a href="{{ auth()->check() ? route('contact.mine') : route('contact.create') }}" class="text-xs font-bold text-indigo-700 hover:underline dark:text-indigo-300">← {{ auth()->check() ? 'My requests' : 'Contact us' }}</a>

    @if(session('status'))
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm font-semibold text-emerald-800 dark:text-emerald-300" role="status">{{ session('status') }}</div>
    @endif

    <header class="glass-panel rounded-2xl p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <div class="font-mono text-xs font-bold text-slate-500">{{ $ticket->reference }} · {{ $ticket->categoryLabel() }}</div>
                <h1 class="mt-1 text-xl font-black text-slate-900 dark:text-white">{{ $ticket->subject }}</h1>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Opened {{ $ticket->created_at->timezone('Asia/Kolkata')->format('d M Y, H:i') }} · last update {{ $ticket->updated_at->timezone('Asia/Kolkata')->format('d M Y, H:i') }}</p>
            </div>
            @include('contact._status')
        </div>
    </header>

    <ol class="space-y-3" aria-label="Conversation">
        @foreach($ticket->publicMessages as $message)
            <li class="rounded-2xl border p-4 text-sm {{ $message->author === 'support' ? 'border-indigo-300 bg-indigo-50 dark:border-indigo-500/40 dark:bg-indigo-500/10' : 'border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900' }}">
                <div class="mb-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">{{ $message->author === 'support' ? 'InvestingIQ support' : 'You' }} · {{ $message->created_at->timezone('Asia/Kolkata')->format('d M Y, H:i') }}</div>
                <p class="whitespace-pre-line text-slate-800 dark:text-slate-200">{{ $message->body }}</p>
            </li>
        @endforeach
    </ol>

    @if($ticket->status !== 'closed')
        <form method="POST" action="{{ route('contact.reply', $ticket) }}" class="glass-card space-y-3 rounded-2xl p-5">
            @csrf
            <label class="block space-y-1">
                <span class="block text-xs font-bold text-slate-700 dark:text-slate-300">Add information or reply</span>
                <textarea name="message" rows="4" required maxlength="5000" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">{{ old('message') }}</textarea>
                @error('message')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
            </label>
            <button type="submit" class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white shadow hover:bg-indigo-500">Send</button>
        </form>
    @else
        <p class="text-sm text-slate-600 dark:text-slate-400">This request is closed. <a href="{{ route('contact.create') }}" class="font-semibold text-indigo-600 underline dark:text-indigo-300">Open a new request</a> if you need more help.</p>
    @endif
</div>
@endsection
