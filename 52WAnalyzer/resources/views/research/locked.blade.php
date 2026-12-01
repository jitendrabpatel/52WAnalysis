@extends('layouts.app')

@section('title', 'Company analysis: '.($stock->company_name ?: $stock->symbol).' - InvestingIQ')

@section('content')
<div class="mx-auto max-w-xl space-y-5">
    <a href="{{ route('insights.stock', $stock->symbol) }}" class="text-xs font-bold text-indigo-700 hover:underline dark:text-indigo-300">← 360° view</a>

    <section class="glass-card space-y-4 rounded-2xl p-6" aria-labelledby="open-report-title">
        <div>
            <p class="text-xs font-bold uppercase tracking-widest text-slate-500 dark:text-slate-400">Company analysis report</p>
            <h1 id="open-report-title" class="mt-1 text-2xl font-black text-slate-900 dark:text-white">{{ $stock->company_name ?: $stock->symbol }} <span class="font-mono text-base text-slate-500">{{ $stock->symbol }}</span></h1>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">20 sections: business and industry, financials, forensic accounting checks, what the annual report and earnings calls say, management track record, technicals and peers, with a Word download.</p>
        </div>

        @if(session('error'))
            <p class="rounded-xl bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-800 dark:bg-rose-500/10 dark:text-rose-300" role="alert">{{ session('error') }}</p>
        @endif

        @if($remaining > 0)
            <p class="text-sm text-slate-700 dark:text-slate-300">
                Opening it uses <strong>1 of your {{ $limit }}</strong> company reports for {{ now()->format('F') }}; you have <strong>{{ $remaining }}</strong> left. Once opened, you can come back to it, refresh it and download it as often as you like this month.
            </p>
            <form method="POST" action="{{ route('research.open', $stock->symbol) }}">
                @csrf
                <button type="submit" data-loading-label="Opening…" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow hover:bg-indigo-500">Open the report (uses 1 of {{ $remaining }} left)</button>
            </form>
        @else
            <p class="text-sm text-slate-700 dark:text-slate-300">
                You have used all <strong>{{ $limit }}</strong> company reports for {{ now()->format('F') }}. They reset on {{ now()->addMonthNoOverflow()->startOfMonth()->format('j F') }}.
            </p>
            <a href="{{ route('pricing.index') }}" class="block w-full rounded-xl bg-indigo-600 px-4 py-3 text-center text-sm font-bold text-white shadow hover:bg-indigo-500">
                See plans: {{ config('plans.company_reports.PRO') }} reports on {{ config('plans.plans.PRO.name') }}, {{ config('plans.company_reports.ELITE') }} on {{ config('plans.plans.ELITE.name') }}
            </a>
        @endif

        @if($opened !== [])
            <div class="border-t border-slate-200 pt-3 text-xs text-slate-600 dark:border-slate-800 dark:text-slate-300">
                Opened this month:
                @foreach($opened as $symbol)
                    <a href="{{ route('research.show', $symbol) }}" class="font-mono font-bold text-indigo-700 hover:underline dark:text-indigo-300">{{ $symbol }}</a>@if(! $loop->last), @endif
                @endforeach
            </div>
        @endif
    </section>
</div>
@endsection
