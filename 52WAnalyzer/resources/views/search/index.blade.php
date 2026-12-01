@extends('layouts.app')

@section('title', ($results['term'] !== '' ? 'Search: '.$results['term'] : 'Search').' - InvestingIQ')

@php
    $linkChips = function (array $links): string {
        return collect($links)->map(function (array $link): string {
            $classes = $link['locked']
                ? 'border-slate-200 bg-slate-50 text-slate-500 hover:border-amber-300 hover:text-amber-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-400'
                : 'border-indigo-200 bg-indigo-50 text-indigo-700 hover:bg-indigo-100 dark:border-indigo-500/30 dark:bg-indigo-500/10 dark:text-indigo-300';
            $badge = $link['locked']
                ? '<span class="rounded bg-amber-100 px-1 text-[9px] font-black uppercase text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">'.e($link['tier'] ? $link['tier'].' plan' : 'Sign in').'</span>'
                : '';
            $title = $link['locked'] ? ($link['tier'] ? 'Included in the '.$link['tier'].' plan and above' : 'Sign in to open') : ($link['detail'] ?? $link['label']);

            return '<a href="'.e($link['url']).'" title="'.e($title).'" class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-xs font-bold transition '.$classes.'">'
                .($link['locked'] ? '<span aria-hidden="true">🔒</span>' : '').e($link['label']).$badge.'</a>';
        })->implode('');
    };
@endphp

@section('content')
<div class="mx-auto max-w-5xl space-y-6">
    <header class="space-y-3">
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">Search</h1>
        <form method="GET" action="{{ route('search') }}" role="search" class="flex gap-2">
            <label for="site-search" class="sr-only">Search stocks, sectors, funds and pages</label>
            <input id="site-search" type="search" name="q" value="{{ $results['term'] }}" maxlength="100" autofocus
                   placeholder="Symbol, company, ISIN, sector, fund or page name"
                   class="w-full rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            <button type="submit" class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white shadow hover:bg-indigo-500">Search</button>
        </form>
        @if($results['term'] !== '')
            <p class="text-sm text-slate-600 dark:text-slate-400" role="status">
                @if($results['total'] === 0)
                    Nothing found for <strong>“{{ $results['term'] }}”</strong>. Try a symbol (TEMPSENS), part of a company name, a sector or a fund name.
                @else
                    {{ $results['total'] }} result{{ $results['total'] === 1 ? '' : 's' }} for <strong>“{{ $results['term'] }}”</strong>. Links marked 🔒 need a higher plan.
                @endif
            </p>
        @else
            <p class="text-sm text-slate-600 dark:text-slate-400">Type at least two characters.</p>
        @endif
    </header>

    @if($results['stocks'] !== [])
        <section aria-labelledby="search-stocks" class="space-y-3">
            <h2 id="search-stocks" class="text-xs font-black uppercase tracking-widest text-slate-500 dark:text-slate-400">Stocks</h2>
            @foreach($results['stocks'] as $item)
                @php($stock = $item['stock'])
                <article class="glass-card rounded-2xl p-5">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <h3 class="text-lg font-black text-slate-900 dark:text-white">
                                <span class="font-mono">{{ $stock->symbol }}</span>
                                <span class="ml-1 text-sm font-semibold text-slate-600 dark:text-slate-300">{{ $stock->company_name }}</span>
                            </h3>
                            <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">
                                {{ collect([$stock->marketCategoryLabel(), $stock->sector, $stock->market_cap_cr ? '₹'.number_format((float) $stock->market_cap_cr).' Cr market cap' : null, $stock->isin])->filter()->implode(' · ') }}
                            </p>
                        </div>
                        @if($stock->marketIndices->isNotEmpty())
                            <p class="text-[11px] text-slate-500 dark:text-slate-400">{{ $stock->marketIndices->pluck('name')->sort()->take(4)->implode(', ') }}{{ $stock->marketIndices->count() > 4 ? ' +'.($stock->marketIndices->count() - 4).' more' : '' }}</p>
                        @endif
                    </div>
                    <ul class="mt-3 space-y-1 text-sm text-slate-700 dark:text-slate-300">
                        @foreach($item['facts'] as $fact)
                            <li class="flex gap-2"><span aria-hidden="true" class="text-indigo-500">•</span>{{ $fact }}</li>
                        @endforeach
                    </ul>
                    @if($item['links'] !== [])
                        <div class="mt-4 flex flex-wrap gap-2">{!! $linkChips($item['links']) !!}</div>
                    @endif
                </article>
            @endforeach
        </section>
    @endif

    @if($results['sectors'] !== [])
        <section aria-labelledby="search-sectors" class="space-y-3">
            <h2 id="search-sectors" class="text-xs font-black uppercase tracking-widest text-slate-500 dark:text-slate-400">Sectors</h2>
            @foreach($results['sectors'] as $sector)
                <article class="glass-card rounded-2xl p-4">
                    <h3 class="font-bold text-slate-900 dark:text-white">{{ $sector['name'] }}</h3>
                    <p class="text-xs text-slate-500 dark:text-slate-400">{{ number_format($sector['stocks']) }} stocks · {{ $sector['highs_today'] }} on the latest 52-week high list</p>
                    @if($sector['links'] !== [])
                        <div class="mt-3 flex flex-wrap gap-2">{!! $linkChips($sector['links']) !!}</div>
                    @endif
                </article>
            @endforeach
        </section>
    @endif

    @if($results['funds'] !== [])
        <section aria-labelledby="search-funds" class="space-y-3">
            <h2 id="search-funds" class="text-xs font-black uppercase tracking-widest text-slate-500 dark:text-slate-400">Mutual-fund schemes</h2>
            @foreach($results['funds'] as $fund)
                <article class="glass-card flex flex-wrap items-center justify-between gap-3 rounded-2xl p-4">
                    <div>
                        <h3 class="font-bold text-slate-900 dark:text-white">{{ $fund['name'] }}</h3>
                        <p class="text-xs text-slate-500 dark:text-slate-400">{{ $fund['detail'] }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">{!! $linkChips($fund['links']) !!}</div>
                </article>
            @endforeach
        </section>
    @endif

    @if($results['pages'] !== [])
        <section aria-labelledby="search-pages" class="space-y-3">
            <h2 id="search-pages" class="text-xs font-black uppercase tracking-widest text-slate-500 dark:text-slate-400">Pages</h2>
            <div class="glass-card flex flex-wrap gap-2 rounded-2xl p-4">{!! $linkChips($results['pages']) !!}</div>
        </section>
    @endif
</div>
@endsection
