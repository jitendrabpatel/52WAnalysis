<div>
    <!-- Very little is needed to make a happy life. - Marcus Aurelius -->
</div>
@extends('layouts.app')

@section('title', 'My Watchlists - InvestingIQ')

@section('content')
<div class="space-y-6">
    <div class="glass-panel p-6 rounded-3xl bg-gradient-to-r from-emerald-50/80 via-white to-white dark:from-emerald-950/30 dark:via-slate-900 dark:to-slate-900 border border-emerald-200 dark:border-emerald-500/30">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div>
                <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-emerald-500/10 border border-emerald-500/20 text-emerald-700 dark:text-emerald-400 text-xs font-bold uppercase tracking-wider mb-2">
                    <span>👁️</span> Personal Stock Tracker
                </div>
                <h1 class="text-2xl font-black text-slate-900 dark:text-white tracking-tight">My Watchlists</h1>
                <p class="text-sm text-slate-600 dark:text-slate-400 mt-1">
                    Track each symbol against 52-week highs, volume breakouts and mutual-fund portfolio changes.
                </p>
            </div>
            <div class="px-4 py-3 rounded-2xl bg-white/80 dark:bg-slate-900/70 border border-slate-200 dark:border-slate-700">
                <div class="text-[11px] uppercase font-bold tracking-wider text-slate-500 dark:text-slate-400">Your limits</div>
                <div class="mt-1 text-lg font-extrabold text-slate-900 dark:text-white">{{ $watchlists->count() }}/{{ $watchlistLimit }} lists</div>
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ number_format($watchlists->sum('stocks_count')) }}/{{ $watchlistLimit * $stockLimit }} tracked entries</div>
            </div>
        </div>
    </div>

    <form method="GET" action="{{ route('watchlists.index') }}" class="glass-panel p-4 rounded-2xl flex flex-wrap items-end gap-3">
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Stock market category
            <select name="market_category" class="mt-1 block bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                @foreach($marketCategories as $key => $label)
                    <option value="{{ $key }}" {{ $marketCategory === $key ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-sm font-bold">Filter</button>
    </form>

    @if(session('success'))
        <div class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-950/40 dark:text-emerald-300">
            {{ session('success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-500/30 dark:bg-rose-950/40 dark:text-rose-300">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('watchlists.store') }}" class="glass-panel p-4 rounded-2xl grid grid-cols-1 md:grid-cols-[1fr_2fr_auto] gap-3 items-end">
        @csrf
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            New watchlist name
            <input type="text" name="name" value="{{ old('name') }}" maxlength="100" required placeholder="e.g. Long-term ideas" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white placeholder-slate-400">
        </label>
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Notes <span class="font-normal text-slate-400">(optional)</span>
            <input type="text" name="notes" value="{{ old('notes') }}" maxlength="1000" placeholder="What are you tracking?" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white placeholder-slate-400">
        </label>
        <button type="submit" {{ $watchlists->count() >= $watchlistLimit ? 'disabled' : '' }} class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 disabled:opacity-50 disabled:cursor-not-allowed text-white text-sm font-bold">
            Create list
        </button>
        @if($watchlists->count() >= $watchlistLimit)
            <p class="text-xs text-amber-700 dark:text-amber-300 md:col-span-3">You have reached the 10-watchlist limit. Delete a list to create another.</p>
        @endif
    </form>

    @forelse($watchlists as $watchlist)
        <section class="glass-panel rounded-2xl overflow-hidden shadow-lg">
            <div class="p-4 border-b border-slate-200 dark:border-slate-800 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                <div>
                    <div class="flex items-center gap-2">
                        <h2 class="text-lg font-extrabold text-slate-900 dark:text-white">{{ $watchlist->name }}</h2>
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-bold {{ $watchlist->stocks_count >= $stockLimit ? 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300' }}">
                            {{ $watchlist->stocks_count }}/{{ $stockLimit }} stocks
                        </span>
                    </div>
                    @if($watchlist->notes)
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $watchlist->notes }}</p>
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('watchlists.stocks.store', $watchlist) }}" class="flex gap-2">
                        @csrf
                        <label class="sr-only" for="symbol-{{ $watchlist->id }}">Stock symbol</label>
                        <input id="symbol-{{ $watchlist->id }}" type="text" name="symbol" data-instrument-suggestions="stock" maxlength="30" required placeholder="Add symbol (e.g. RELIANCE)" class="w-48 sm:w-56 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-xs text-slate-900 dark:text-white placeholder-slate-400 uppercase">
                        <button type="submit" {{ $watchlist->stocks_count >= $stockLimit ? 'disabled' : '' }} class="px-3 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed text-white text-xs font-bold">Add stock</button>
                    </form>
                    <form method="POST" action="{{ route('watchlists.destroy', $watchlist) }}" onsubmit="return confirm('Delete this watchlist and its tracked stocks?')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="px-3 py-2 rounded-xl border border-rose-200 text-rose-700 hover:bg-rose-50 dark:border-rose-500/30 dark:text-rose-300 dark:hover:bg-rose-950/40 text-xs font-bold">Delete list</button>
                    </form>
                </div>
            </div>

            @if(($watchlist->hidden_by_filter ?? 0) > 0)
                <p class="border-b border-amber-200 bg-amber-50 px-4 py-2 text-xs text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200" role="status">
                    {{ $watchlist->hidden_by_filter }} {{ $watchlist->hidden_by_filter === 1 ? 'stock is' : 'stocks are' }} hidden by the {{ $marketCategories[$marketCategory] }} filter.
                    <a href="{{ route('watchlists.index', ['market_category' => 'ALL']) }}" class="font-bold underline">Show all</a>
                </p>
            @endif
            @if($watchlist->stocks->isEmpty())
                <div class="p-6 text-center text-sm text-slate-500 dark:text-slate-400">
                    {{ $watchlist->stocks_count > 0 ? 'No stocks in this watchlist match the selected market category.' : 'No stocks yet. Add a symbol from the existing stock database to start tracking indicators.' }}
                </div>
            @else
                <x-ui.data-table :own-data="true" label="Watchlist stocks" export-name="watchlists-watchlist-stocks">
                        <thead>
                            <tr class="bg-slate-50 dark:bg-slate-900/90 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:text-slate-400 border-b border-slate-200 dark:border-slate-800">
                                <th class="py-3 px-4">Symbol</th>
                                <th class="py-3 px-4">52-week high</th>
                                <th class="py-3 px-4">Volume gainer</th>
                                <th class="py-3 px-4">Mutual-fund activity</th>
                                <th class="py-3 px-4 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                            @foreach($watchlist->stocks as $stock)
                                @php
                                    $high = $latestHighs->get($stock->id);
                                    $volume = $latestVolumeGainers->get($stock->id);
                                    $fundSignal = $mutualFundSignals->get($stock->id);
                                @endphp
                                <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                    <td class="py-3 px-4">
                                        <div class="font-extrabold font-mono text-slate-900 dark:text-white">{{ $stock->symbol }}</div>
                                        <div class="text-xs text-slate-500 dark:text-slate-400">{{ $stock->company_name }}</div>
                                        <x-ui.stock-tags :category="$stock->marketCategoryLabel()" :sector="$stock->sector" class="mt-1" />
                                        <x-index-membership-hint :indices="$stock->marketIndices" />
                                    </td>
                                    <td class="py-3 px-4">
                                        @if($high)
                                            <span class="inline-flex flex-col">
                                                <span class="font-bold text-indigo-700 dark:text-indigo-300">{{ number_format((float) $high->p_change, 2) }}% change</span>
                                                <small class="text-[11px] text-slate-500 dark:text-slate-400">{{ $high->trade_date->format('d M Y') }} · {{ $high->consecutive_days }}d streak</small>
                                            </span>
                                        @else
                                            <span class="text-xs text-slate-400">No 52W record</span>
                                        @endif
                                    </td>
                                    <td class="py-3 px-4">
                                        @if($volume)
                                            <span class="inline-flex flex-col">
                                                <span class="font-bold text-amber-700 dark:text-amber-300">{{ number_format((float) $volume->week1_change, 2) }}× weekly volume</span>
                                                <small class="text-[11px] text-slate-500 dark:text-slate-400">{{ $volume->trade_date->format('d M Y') }}@if((int) $volume->volume > 0) · {{ number_format((int) $volume->volume) }} shares @endif</small>
                                            </span>
                                        @else
                                            <span class="text-xs text-slate-400">No volume signal</span>
                                        @endif
                                    </td>
                                    <td class="py-3 px-4">
                                        @if(! $fundActivityAllowed)
                                            <a href="{{ route('pricing.index', ['required_tier' => 'ELITE']) }}" class="text-xs font-semibold text-slate-400 hover:text-amber-700">🔒 {{ config('plans.plans.ELITE.name') }} plan</a>
                                        @elseif($fundSignal)
                                            @php
                                                $pct = $fundSignal->change_pct;
                                                $tone = $pct === null ? 'text-emerald-700 dark:text-emerald-300' : ($pct > 0.05 ? 'text-emerald-700 dark:text-emerald-300' : ($pct < -0.05 ? 'text-rose-700 dark:text-rose-300' : 'text-slate-600 dark:text-slate-300'));
                                            @endphp
                                            <span class="inline-flex flex-col">
                                                <span class="font-bold {{ $tone }}">
                                                    @if($pct === null)
                                                        New: funds started holding
                                                    @elseif(abs($pct) < 0.05)
                                                        Unchanged
                                                    @else
                                                        Funds {{ $pct > 0 ? 'added' : 'cut' }} {{ number_format(abs($pct), 1) }}%
                                                    @endif
                                                </span>
                                                <small class="text-[11px] text-slate-500 dark:text-slate-400">
                                                    {{ $fundSignal->buyers }} buying · {{ $fundSignal->sellers }} selling · {{ $fundSignal->holders }} holding
                                                    @if(abs($fundSignal->flow_value_cr) >= 0.1)
                                                        · ₹{{ number_format(abs($fundSignal->flow_value_cr), 1) }} cr net {{ $fundSignal->flow_value_cr > 0 ? 'bought' : 'sold' }}
                                                    @endif
                                                </small>
                                                <small class="text-[10px] text-slate-400">Active funds, shares · {{ $fundSignal->previous_month }} → {{ $fundSignal->latest_month }}</small>
                                            </span>
                                        @else
                                            <span class="text-xs text-slate-400">No active fund holds it</span>
                                        @endif
                                    </td>
                                    <td class="py-3 px-4 text-right">
                                        <form method="POST" action="{{ route('watchlists.stocks.destroy', [$watchlist, $stock]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="px-2.5 py-1 rounded-lg text-xs font-semibold text-rose-700 hover:bg-rose-50 dark:text-rose-300 dark:hover:bg-rose-950/40">Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-ui.data-table>
            @endif
        </section>
    @empty
        <div class="glass-panel p-8 rounded-2xl text-center">
            <h2 class="text-lg font-bold text-slate-900 dark:text-white">Create your first watchlist</h2>
            <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">You can create up to {{ $watchlistLimit }} personal lists and track up to {{ $stockLimit }} stocks in each.</p>
        </div>
    @endforelse
</div>
@endsection
