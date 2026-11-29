@extends('layouts.app')

@section('title', 'Volume Gainers Hub - InvestingIQ')

@section('content')
<div class="space-y-6">
    @php
        $volumeQuery = ['date' => $selectedDate, 'category' => $category];
        $preservedVolumeFilters = request()->only([
            'search',
            'confidence',
            'min_multiplier',
            'min_turnover',
            'sort',
            'sector',
            'market_cap_min',
            'market_cap_max',
        ]);
        $volumeUrl = fn (array $overrides): string => route(
            'volume-gainers.index',
            array_filter(
                array_merge($volumeQuery, $preservedVolumeFilters, $overrides),
                static fn ($value): bool => $value !== null && $value !== ''
            )
        );
    @endphp

    <!-- Header Banner -->
    <div class="glass-panel p-6 rounded-3xl bg-gradient-to-r from-amber-50/80 via-white to-white dark:from-amber-950/40 dark:via-slate-900 dark:to-slate-900 border border-amber-200 dark:border-amber-500/30 flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
        <div>
            <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-amber-500/10 border border-amber-500/20 text-amber-700 dark:text-amber-400 text-xs font-bold uppercase tracking-wider mb-2">
                <span>⚡</span> Full Market-Wide Discovery Engine
            </div>
            <h1 class="text-2xl font-black text-slate-900 dark:text-white tracking-tight">NSE Volume Gainers & Spurts</h1>
            <p class="text-sm text-slate-600 dark:text-slate-400 mt-1 max-w-2xl">
                Breaks the 25-stock limitation of NSE's default web widget. Evaluates rolling 5-day (1W) and 10-day (2W) average volumes across listed securities to detect volume surges.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <span class="text-xs uppercase font-bold tracking-wider text-slate-600 dark:text-slate-400">Date:</span>
            <form method="GET" action="{{ route('volume-gainers.index') }}" id="date-form" class="flex flex-wrap items-center gap-2">
                <select name="date" onchange="document.getElementById('date-form').submit()" 
                        class="bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 text-slate-800 dark:text-white text-sm font-semibold rounded-xl px-3.5 py-2 focus:ring-2 focus:ring-amber-500 focus:outline-none cursor-pointer shadow-sm">
                    @foreach($availableDates as $d)
                        <option value="{{ $d }}" {{ $d === $selectedDate ? 'selected' : '' }}>
                            📅 {{ date('D, d M Y', strtotime($d)) }} {{ $loop->first ? '(Latest)' : '' }}
                        </option>
                    @endforeach
                </select>
                <select name="category" onchange="document.getElementById('date-form').submit()"
                        aria-label="Filter by market category"
                        class="bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 text-slate-800 dark:text-white text-sm font-semibold rounded-xl px-3.5 py-2 focus:ring-2 focus:ring-amber-500 focus:outline-none cursor-pointer shadow-sm">
                    @foreach($categories as $key => $label)
                        <option value="{{ $key }}" {{ $key === $category ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
                <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Sector
                    <select name="sector" class="mt-1 block bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 text-slate-800 dark:text-white text-sm rounded-xl px-3 py-2 shadow-sm">
                        <option value="">All sectors</option>
                        @foreach($sectors as $availableSector)
                            <option value="{{ $availableSector }}" {{ $availableSector === $sector ? 'selected' : '' }}>{{ $availableSector }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Min market cap (₹ Cr)
                    <input type="number" min="0" step="0.01" name="market_cap_min" value="{{ $marketCapMin }}"
                           class="mt-1 block w-36 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                </label>
                <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Max market cap (₹ Cr)
                    <input type="number" min="0" step="0.01" name="market_cap_max" value="{{ $marketCapMax }}"
                           class="mt-1 block w-36 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                </label>
                @foreach(['search', 'confidence', 'min_multiplier', 'min_turnover', 'sort'] as $preservedField)
                    @if(request($preservedField))
                        <input type="hidden" name="{{ $preservedField }}" value="{{ request($preservedField) }}">
                    @endif
                @endforeach
                <button type="submit" class="rounded-xl bg-amber-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-amber-500">
                    Apply facets
                </button>
            </form>
        </div>
    </div>
    @if($dateWasAdjusted)
        <div role="status" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-950/30 dark:text-amber-200">
            No volume-gainer data was available for the requested date. Showing the latest available trading date, {{ date('D, d M Y', strtotime($selectedDate)) }}.
        </div>
    @endif

    <!-- Summary Metrics -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-4">
        <x-ui.kpi-card
            label="Total Volume Gainers"
            :value="$totalGainers"
            description="Market-wide tracked"
            trend="positive"
        />
        <x-ui.kpi-card
            label="Top 1W Volume Spurt"
            :value="$topGainer?->week1_change ? number_format($topGainer->week1_change, 1).'x' : '—'"
            :description="$topGainer?->stock?->symbol ?? 'N/A'"
            trend="positive"
        />
        <x-ui.kpi-card
            label="Persistent (3/3)"
            :value="$persistentCount"
            description="Highest confidence"
            trend="positive"
        />
        <x-ui.kpi-card
            label="Repeating (2/3)"
            :value="$repeatingCount"
            description="Multi-session signals"
        />
        <x-ui.kpi-card
            label="Total Traded Turnover"
            :value="'₹'.number_format($totalTurnoverLakhs / 100, 1).' Cr'"
            description="Combined turnover"
        />
    </div>

    @php
        $singleSessionCount = max(0, $totalGainers - $persistentCount - $repeatingCount);
        $confidenceBase = max(1, $totalGainers);
        $persistentWidth = $totalGainers === 0 ? 0 : round(($persistentCount / $confidenceBase) * 100);
        $repeatingWidth = $totalGainers === 0 ? 0 : round(($repeatingCount / $confidenceBase) * 100);
        $singleSessionWidth = $totalGainers === 0 ? 0 : max(0, 100 - $persistentWidth - $repeatingWidth);
    @endphp
    <x-ui.chart-container
        title="Signal confidence mix"
        description="How often volume-gainer signals appeared across recent sessions."
        :label="'Volume-gainer confidence mix: '.$persistentCount.' persistent, '.$repeatingCount.' repeating, '.$singleSessionCount.' single-session'"
        :chart="['type' => 'doughnut', 'data' => ['labels' => ['Persistent', 'Repeating', 'Single-session'], 'datasets' => [['data' => [$persistentCount, $repeatingCount, $singleSessionCount], 'backgroundColor' => ['#10b981', '#6366f1', '#f59e0b']]]]]"
    >
        <div class="space-y-3">
            <div class="flex h-3 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-800" aria-hidden="true">
                <div class="bg-emerald-500" style="width: {{ $persistentWidth }}%"></div>
                <div class="bg-indigo-500" style="width: {{ $repeatingWidth }}%"></div>
                <div class="bg-amber-500" style="width: {{ $singleSessionWidth }}%"></div>
            </div>
            <div class="grid grid-cols-1 gap-2 text-xs sm:grid-cols-3">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex items-center gap-1.5 text-slate-600 dark:text-slate-300"><span class="h-2 w-2 rounded-full bg-emerald-500"></span> Persistent</span>
                    <strong class="font-mono tabular-nums text-slate-900 dark:text-white">{{ $persistentCount }}</strong>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex items-center gap-1.5 text-slate-600 dark:text-slate-300"><span class="h-2 w-2 rounded-full bg-indigo-500"></span> Repeating</span>
                    <strong class="font-mono tabular-nums text-slate-900 dark:text-white">{{ $repeatingCount }}</strong>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex items-center gap-1.5 text-slate-600 dark:text-slate-300"><span class="h-2 w-2 rounded-full bg-amber-500"></span> Single-session</span>
                    <strong class="font-mono tabular-nums text-slate-900 dark:text-white">{{ $singleSessionCount }}</strong>
                </div>
            </div>
        </div>
    </x-ui.chart-container>

    <!-- Filters & Search Bar -->
    <x-ui.filter-drawer id="volume-gainer-filters" label="Confidence & search filters" class="glass-panel rounded-2xl">
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 p-4">
        <!-- Confidence Pills -->
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-xs font-bold text-slate-600 dark:text-slate-400 mr-1">Confidence:</span>
            <a href="{{ $volumeUrl(['confidence' => null, 'min_multiplier' => null]) }}"
               class="px-3 py-1 rounded-lg text-xs font-semibold transition {{ !request('confidence') ? 'bg-amber-600 text-white' : 'bg-slate-200 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white' }}">
                All ({{ $totalGainers }})
            </a>
            <a href="{{ $volumeUrl(['confidence' => '★★★', 'min_multiplier' => null]) }}"
               class="px-3 py-1 rounded-lg text-xs font-semibold transition {{ request('confidence') === '★★★' ? 'bg-emerald-600 text-white' : 'bg-slate-200 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white' }}">
                ★★★ Persistent ({{ $persistentCount }})
            </a>
            <a href="{{ $volumeUrl(['confidence' => '★★', 'min_multiplier' => null]) }}"
               class="px-3 py-1 rounded-lg text-xs font-semibold transition {{ request('confidence') === '★★' ? 'bg-indigo-600 text-white' : 'bg-slate-200 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white' }}">
                ★★ Repeating ({{ $repeatingCount }})
            </a>
            <a href="{{ $volumeUrl(['min_multiplier' => 5, 'confidence' => null]) }}"
               class="px-3 py-1 rounded-lg text-xs font-semibold transition {{ request('min_multiplier') == 5 ? 'bg-purple-600 text-white' : 'bg-slate-200 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white' }}">
                🔥 Spurt ≥ 5x
            </a>
            <a href="{{ $volumeUrl(['min_multiplier' => 10, 'confidence' => null]) }}"
               class="px-3 py-1 rounded-lg text-xs font-semibold transition {{ request('min_multiplier') == 10 ? 'bg-rose-600 text-white' : 'bg-slate-200 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white' }}">
                🚀 Spurt ≥ 10x
            </a>
        </div>

        <!-- Search Form -->
        <form method="GET" action="{{ route('volume-gainers.index') }}" class="flex flex-wrap items-center gap-2">
            <input type="hidden" name="date" value="{{ $selectedDate }}">
            <input type="hidden" name="category" value="{{ $category }}">
            <input type="hidden" name="sector" value="{{ $sector }}">
            <input type="hidden" name="market_cap_min" value="{{ $marketCapMin }}">
            <input type="hidden" name="market_cap_max" value="{{ $marketCapMax }}">
            @foreach(['confidence', 'min_multiplier', 'min_turnover', 'sort'] as $preservedField)
                @if(request($preservedField))
                    <input type="hidden" name="{{ $preservedField }}" value="{{ request($preservedField) }}">
                @endif
            @endforeach
            <input type="text" name="search" value="{{ request('search') }}" data-instrument-suggestions="stock" placeholder="Search symbol or company..."
                   class="bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3.5 py-1.5 text-xs text-slate-900 dark:text-white placeholder-slate-400 dark:placeholder-slate-500 focus:ring-2 focus:ring-amber-500 focus:outline-none shadow-sm">
            <button type="submit" class="px-3 py-1.5 bg-amber-600 hover:bg-amber-500 text-white text-xs font-bold rounded-xl shadow-sm transition">
                Search
            </button>
            @if(request('search') || request('confidence') || request('min_multiplier') || request('min_turnover') || $sector !== null || $marketCapMin !== null || $marketCapMax !== null)
                <a href="{{ route('volume-gainers.index', ['date' => $selectedDate, 'category' => $category]) }}" class="px-2.5 py-1.5 bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 text-xs rounded-xl transition">
                    Clear
                </a>
            @endif
        </form>
    </div>
    </x-ui.filter-drawer>

    <!-- Volume Gainers Data Table -->
    <div class="glass-panel rounded-2xl overflow-hidden shadow-xl">
        <x-ui.data-table
            label="Volume gainer stock results"
            caption="Stocks with detected trading-volume increases on the selected date"
            :export-name="'volume-gainers-'.$selectedDate"
        >
                <thead>
                    <tr class="bg-slate-50 dark:bg-slate-900/90 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:text-slate-400 border-b border-slate-200 dark:border-slate-800">
                        <th class="py-3.5 px-4">Symbol & Company</th>
                        <th class="py-3.5 px-4 text-center">1W Volume Spurt</th>
                        <th class="py-3.5 px-4 text-center">2W Volume Spurt</th>
                        <th class="py-3.5 px-4 text-right" title="Shares traded that day (L = lakh)">Volume</th>
                        <th class="py-3.5 px-4 text-right">LTP (₹)</th>
                        <th class="py-3.5 px-4 text-right">% Chg</th>
                        <th class="py-3.5 px-4 text-right">Turnover</th>
                        <th class="py-3.5 px-4 text-center">Confidence</th>
                        <th class="py-3.5 px-4 text-center" data-export-ignore>Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                    @forelse($gainers as $g)
                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40 transition-colors group">
                            <!-- Symbol -->
                            <td class="py-3 px-4" data-label="Symbol & Company">
                                <span class="font-extrabold text-slate-900 dark:text-white font-mono text-base group-hover:text-amber-600 dark:group-hover:text-amber-400 transition-colors block">
                                    {{ $g->stock->symbol }}
                                </span>
                                <x-ui.stock-badge :label="$g->stock->marketCategoryLabel()" class="mt-1" />
                                <span class="text-xs text-slate-500 dark:text-slate-400 truncate max-w-xs block">
                                    {{ $g->stock->company_name ?? 'Equity' }}
                                </span>
                                <x-ui.sector-pill :label="$g->stock->sector" class="mt-1" />
                                <x-index-membership-hint :indices="$g->stock->marketIndices" />
                            </td>

                            <!-- 1W Spurt Multiplier -->
                            <td class="py-3 px-4 text-center" data-label="1W Volume Spurt">
                                @if($g->week1_change >= 20)
                                    <span class="px-2.5 py-1 rounded-full text-xs font-black bg-gradient-to-r from-rose-500/15 to-amber-500/15 text-rose-700 dark:text-rose-300 border border-rose-500/30">
                                        🚀 {{ number_format($g->week1_change, 2) }}x
                                    </span>
                                @elseif($g->week1_change >= 5)
                                    <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-amber-500/15 text-amber-700 dark:text-amber-400 border border-amber-500/30">
                                        ⚡ {{ number_format($g->week1_change, 2) }}x
                                    </span>
                                @else
                                    <span class="px-2 py-0.5 rounded text-xs font-semibold bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300">
                                        {{ number_format($g->week1_change, 2) }}x
                                    </span>
                                @endif
                            </td>

                            <!-- 2W Spurt Multiplier -->
                            <td class="py-3 px-4 text-center font-mono text-xs font-medium text-slate-600 dark:text-slate-300" data-label="2W Volume Spurt">
                                {{ $g->week2_change ? number_format($g->week2_change, 2) . 'x' : '-' }}
                            </td>

                            <!-- Volume -->
                            <td class="py-3 px-4 text-right font-mono text-slate-800 dark:text-slate-300 font-semibold" data-label="Volume" title="{{ number_format($g->volume) }} shares traded">
                                {{ $g->volume >= 100000 ? number_format($g->volume / 100000, 2).' L' : number_format($g->volume) }}
                                <span class="block text-[10px] font-normal text-slate-500 dark:text-slate-400">shares</span>
                            </td>

                            <!-- LTP -->
                            <td class="py-3 px-4 text-right font-mono font-semibold text-slate-900 dark:text-white" data-label="LTP (₹)">
                                ₹{{ number_format($g->ltp, 2) }}
                            </td>

                            <!-- % Change -->
                            <td class="py-3 px-4 text-right font-mono font-bold" data-label="% Chg">
                                @if($g->p_change >= 0)
                                    <span class="text-emerald-700 dark:text-emerald-400 bg-emerald-500/10 px-2 py-0.5 rounded text-xs">
                                        +{{ number_format($g->p_change, 2) }}%
                                    </span>
                                @else
                                    <span class="text-rose-700 dark:text-rose-400 bg-rose-500/10 px-2 py-0.5 rounded text-xs">
                                        {{ number_format($g->p_change, 2) }}%
                                    </span>
                                @endif
                            </td>

                            <!-- Turnover -->
                            <td class="py-3 px-4 text-right font-mono text-slate-600 dark:text-slate-300 text-xs" data-label="Turnover">
                                ₹{{ number_format($g->turnover_lakhs, 2) }} L
                            </td>

                            <!-- Confidence Stars -->
                            <td class="py-3 px-4 text-center" data-label="Confidence">
                                @if($g->confidence === '★★★')
                                    <span class="text-emerald-600 dark:text-emerald-400 text-sm font-black tracking-widest" title="Persistent: Seen in 3/3 sessions">★★★</span>
                                @elseif($g->confidence === '★★')
                                    <span class="text-indigo-600 dark:text-indigo-400 text-sm font-black tracking-widest" title="Repeating: Seen in 2/3 sessions">★★</span>
                                @else
                                    <span class="text-amber-600 dark:text-amber-400 text-sm font-bold tracking-widest" title="Spurt: Seen in 1 session">★</span>
                                @endif
                            </td>

                            <!-- Quick Action -->
                            <td class="py-3 px-4 text-center" data-label="Action">
                                <a href="{{ route('risk-calculator.index', ['symbol' => $g->stock->symbol, 'entry' => $g->ltp, 'sl' => round($g->ltp * 0.95, 2)]) }}"
                                   title="Load in Risk Calculator"
                                   class="inline-flex items-center p-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 dark:bg-amber-500/10 dark:hover:bg-amber-500/30 text-amber-600 dark:text-amber-400 border border-amber-200 dark:border-amber-500/20 transition">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                                    </svg>
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr data-empty-state>
                            <td colspan="9" class="py-12 text-center text-slate-500 dark:text-slate-400">
                                No Volume Gainer records match your criteria for this date.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
        </x-ui.data-table>

        @if($gainers->hasPages())
            <div class="px-4 py-3 bg-slate-50 dark:bg-slate-900/60 border-t border-slate-200 dark:border-slate-800">
                {{ $gainers->links() }}
            </div>
        @endif
    </div>

</div>
@endsection
