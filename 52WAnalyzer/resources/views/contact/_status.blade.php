@php
    $statusClasses = [
        'open' => 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300',
        'in_progress' => 'bg-indigo-100 text-indigo-800 dark:bg-indigo-500/15 dark:text-indigo-300',
        'awaiting_customer' => 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
        'resolved' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
        'closed' => 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
    ];
@endphp
<span class="inline-block whitespace-nowrap rounded-full px-2.5 py-0.5 text-[11px] font-bold {{ $statusClasses[$ticket->status] ?? $statusClasses['closed'] }}">{{ $ticket->statusLabel() }}</span>
