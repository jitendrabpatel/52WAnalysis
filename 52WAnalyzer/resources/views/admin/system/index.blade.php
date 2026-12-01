@extends('layouts.app')

@section('title', 'System health - InvestingIQ')

@php
    $badge = fn (string $tone, string $text): string => '<span class="rounded-full px-2.5 py-0.5 text-xs font-black '.match ($tone) {
        'ok' => 'bg-emerald-500/10 text-emerald-700 ring-1 ring-emerald-500/30 dark:text-emerald-300',
        'warn' => 'bg-amber-500/10 text-amber-800 ring-1 ring-amber-500/30 dark:text-amber-300',
        default => 'bg-rose-500/10 text-rose-700 ring-1 ring-rose-500/30 dark:text-rose-300',
    }.'">'.e($text).'</span>';
    $ago = fn (?\Illuminate\Support\Carbon $time): string => $time === null ? 'never' : $time->timezone('Asia/Kolkata')->format('j M, g:i A').' ('.$time->diffForHumans().')';
@endphp

@section('content')
<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">System health</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">Background work that keeps the data fresh: scheduled tasks, queued jobs (research reports), MF Trends preparation and production settings.</p>
    </header>

    <div class="grid gap-4 lg:grid-cols-3">
        {{-- Scheduler --}}
        <section class="glass-card space-y-3 rounded-2xl p-5" aria-labelledby="health-scheduler">
            <div class="flex items-center justify-between gap-2">
                <h2 id="health-scheduler" class="font-extrabold text-slate-900 dark:text-white">Scheduled tasks</h2>
                @if($scheduler['cron_running'])
                    {!! $badge('ok', 'Running on cron') !!}
                @elseif($scheduler['web_fallback'])
                    {!! $badge('warn', 'Running on visitor traffic') !!}
                @else
                    {!! $badge('bad', 'Not running') !!}
                @endif
            </div>
            <dl class="space-y-1 text-sm text-slate-700 dark:text-slate-300">
                <div><dt class="inline font-semibold">Last cron tick:</dt> <dd class="inline">{{ $ago($scheduler['last_cron']) }}</dd></div>
                <div><dt class="inline font-semibold">Last run from a page visit:</dt> <dd class="inline">{{ $scheduler['web_fallback'] ? $ago($scheduler['last_web_run']) : 'switched off' }}</dd></div>
            </dl>
            <p class="text-xs leading-relaxed text-slate-500 dark:text-slate-400">
                @if($scheduler['cron_running'])
                    All set. The server cron runs the schedule every minute.
                @elseif($scheduler['web_fallback'])
                    No server cron found, so tasks run after visitors' page loads (at most once a minute, visitors do not wait). Tasks are late when nobody visits, e.g. at night. For exact timing add this cron job in your hosting panel, every minute:
                    <code class="mt-1 block break-all rounded bg-slate-100 px-2 py-1 font-mono text-[11px] text-slate-800 dark:bg-slate-800 dark:text-slate-200">cd {{ base_path() }} &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</code>
                @else
                    Nothing is running scheduled tasks. Add the cron job below in your hosting panel, or set SCHEDULER_WEB_FALLBACK=true in .env:
                    <code class="mt-1 block break-all rounded bg-slate-100 px-2 py-1 font-mono text-[11px] text-slate-800 dark:bg-slate-800 dark:text-slate-200">cd {{ base_path() }} &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</code>
                @endif
            </p>
        </section>

        {{-- Queue --}}
        <section class="glass-card space-y-3 rounded-2xl p-5" aria-labelledby="health-queue">
            <div class="flex items-center justify-between gap-2">
                <h2 id="health-queue" class="font-extrabold text-slate-900 dark:text-white">Queued jobs</h2>
                @if($queue['failed'] > 0)
                    {!! $badge('bad', $queue['failed'].' failed') !!}
                @elseif($queue['oldest_pending'] !== null && $queue['oldest_pending']->lt(now()->subMinutes(10)))
                    {!! $badge('warn', 'Waiting too long') !!}
                @else
                    {!! $badge('ok', 'Healthy') !!}
                @endif
            </div>
            <dl class="space-y-1 text-sm text-slate-700 dark:text-slate-300">
                <div><dt class="inline font-semibold">Waiting:</dt> <dd class="inline">{{ $queue['pending'] }}{{ $queue['oldest_pending'] ? ', oldest since '.$ago($queue['oldest_pending']) : '' }}</dd></div>
                <div><dt class="inline font-semibold">Running now:</dt> <dd class="inline">{{ $queue['running'] }}</dd></div>
                <div><dt class="inline font-semibold">Failed:</dt> <dd class="inline">{{ $queue['failed'] }}</dd></div>
            </dl>
            @if($queue['latest_failure'])
                <p class="rounded-lg bg-rose-50 p-2 text-xs text-rose-800 dark:bg-rose-500/10 dark:text-rose-300">
                    <strong>{{ $queue['latest_failure']['job'] }}</strong> failed {{ $queue['latest_failure']['at']->diffForHumans() }}: {{ $queue['latest_failure']['message'] }}
                </p>
                <form method="POST" action="{{ route('admin.system.retry-failed-jobs') }}">
                    @csrf
                    <button type="submit" data-loading-label="Retrying…" class="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-rose-500">Retry failed jobs</button>
                </form>
            @endif
            <p class="text-xs text-slate-500 dark:text-slate-400">The scheduler starts a worker every minute, so no separate worker process is needed.</p>
        </section>

        {{-- MF Trends --}}
        <section class="glass-card space-y-3 rounded-2xl p-5" aria-labelledby="health-mf">
            <div class="flex items-center justify-between gap-2">
                <h2 id="health-mf" class="font-extrabold text-slate-900 dark:text-white">MF Trends</h2>
                @if($mutualFunds['up_to_date'])
                    {!! $badge('ok', 'Prepared') !!}
                @else
                    {!! $badge('warn', 'Not prepared') !!}
                @endif
            </div>
            <p class="text-sm text-slate-700 dark:text-slate-300">
                @if($mutualFunds['prepared_at'])
                    Last prepared {{ $ago($mutualFunds['prepared_at']) }} in {{ $mutualFunds['seconds'] }} s.
                @else
                    Not prepared yet.
                @endif
                @unless($mutualFunds['up_to_date'])
                    New holdings arrived since, so the first visitor would wait for the comparison.
                @endunless
            </p>
            <form method="POST" action="{{ route('admin.system.warm-mutual-funds') }}">
                @csrf
                <button type="submit" data-loading-label="Queuing…" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-indigo-500">Prepare now</button>
            </form>
            <p class="text-xs text-slate-500 dark:text-slate-400">Happens automatically after every holdings import and daily at 6:30 am.</p>
        </section>
    </div>

    {{-- Production settings --}}
    <section class="glass-card rounded-2xl p-5" aria-labelledby="health-settings">
        <h2 id="health-settings" class="font-extrabold text-slate-900 dark:text-white">Production settings</h2>
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">These come from the .env file on the server and cannot be changed from here.</p>
        <ul class="mt-3 divide-y divide-slate-200 dark:divide-slate-800">
            @foreach($settings as $setting)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                    <span class="font-semibold text-slate-800 dark:text-slate-200">{{ $setting['label'] }}</span>
                    <span class="flex items-center gap-2">
                        <code class="font-mono text-[11px] text-slate-500 dark:text-slate-400">{{ $setting['detail'] }}</code>
                        {!! $badge($setting['ok'] ? 'ok' : 'warn', $setting['ok'] ? 'OK' : 'Check') !!}
                    </span>
                </li>
            @endforeach
        </ul>
    </section>

    {{-- Schedule --}}
    <section class="glass-card rounded-2xl p-5" aria-labelledby="health-schedule">
        <h2 id="health-schedule" class="font-extrabold text-slate-900 dark:text-white">What runs when</h2>
        <div class="mt-3 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                    <tr><th class="py-2 pr-4">Task</th><th class="py-2 pr-4">Schedule (cron)</th><th class="py-2">Next run (IST)</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                    @foreach($scheduledTasks as $task)
                        <tr>
                            <td class="py-2 pr-4 font-mono text-xs text-slate-800 dark:text-slate-200">{{ $task['task'] }}</td>
                            <td class="py-2 pr-4 font-mono text-xs text-slate-500 dark:text-slate-400">{{ $task['when'] }}</td>
                            <td class="py-2 text-xs text-slate-700 dark:text-slate-300">{{ $task['next']->format('D j M, g:i A') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
