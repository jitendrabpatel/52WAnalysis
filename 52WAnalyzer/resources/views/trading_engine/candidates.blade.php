@extends('layouts.app')

@section('title', 'Trade Candidates - InvestingIQ')

@section('content')
<div class="space-y-6">

    <!-- Navigation Subtabs -->
    <div class="flex items-center space-x-3 border-b border-slate-200 dark:border-slate-800 pb-3">
        <a href="{{ route('trading-engine.candidates') }}" class="px-4 py-2 rounded-xl text-sm font-bold bg-violet-50 dark:bg-violet-600/20 text-violet-700 dark:text-violet-300 border border-violet-200 dark:border-violet-500/30 flex items-center gap-2">
            <span>🎯</span> Trade Candidates
            <span class="px-2 py-0.5 text-xs rounded-full bg-violet-100 dark:bg-violet-500/20 text-violet-800 dark:text-violet-200 font-bold">{{ $totalCandidates }}</span>
        </a>
        <a href="{{ route('trading-engine.avoid') }}" class="px-4 py-2 rounded-xl text-sm font-semibold text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-slate-800/60 transition flex items-center gap-2">
            <span>🚫</span> Avoid List
        </a>
        <a href="{{ route('trading-engine.patterns') }}" class="px-4 py-2 rounded-xl text-sm font-semibold text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-slate-800/60 transition flex items-center gap-2">
            <span>📈</span> Pattern Scanner
        </a>
    </div>

    <!-- Latest archive snapshot stats -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="glass-card p-4 rounded-2xl">
            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Latest JSON Snapshot</span>
            <div class="mt-2 text-2xl font-black text-slate-900 dark:text-white font-mono">{{ $archiveDate ?? 'No archive data' }}</div>
            <div class="text-[11px] text-violet-600 dark:text-violet-400 mt-1 font-semibold">{{ $totalCandidates }} eligible EQ signals</div>
        </div>

        <div class="glass-card p-4 rounded-2xl">
            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">52-Week High Signals</span>
            <div class="mt-2 text-3xl font-black text-emerald-600 dark:text-emerald-400 font-mono">{{ $highCount }}</div>
            <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">Includes overlap with volume gainers</div>
        </div>

        <div class="glass-card p-4 rounded-2xl">
            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Volume Gainers / Confluence</span>
            <div class="mt-2 text-3xl font-black text-amber-600 dark:text-amber-400 font-mono">{{ $volumeCount }} / {{ $confluenceCount }}</div>
            <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">Latest archived snapshot only</div>
        </div>
    </div>

    <!-- Filter & Search Bar -->
    <div class="glass-panel p-4 rounded-2xl flex flex-col sm:flex-row items-center justify-between gap-4">
        <form method="GET" action="{{ route('trading-engine.candidates') }}" class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
            <input type="text" name="search" value="{{ request('search') }}" data-instrument-suggestions="stock" placeholder="Search symbol or company..."
                   class="bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3.5 py-1.5 text-xs text-slate-900 dark:text-white placeholder-slate-400 dark:placeholder-slate-500 focus:ring-2 focus:ring-violet-500 focus:outline-none shadow-sm">

            <select name="market_category" class="bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-1.5 text-xs text-slate-800 dark:text-white focus:outline-none shadow-sm">
                @foreach($marketCategories as $key => $label)
                    <option value="{{ $key }}" {{ $marketCategory === $key ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
            
            <select name="setup_type" class="bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-1.5 text-xs text-slate-800 dark:text-white focus:outline-none shadow-sm">
                <option value="ALL">All JSON Signals</option>
                <option value="52WH" {{ request('setup_type') == '52WH' ? 'selected' : '' }}>52-Week High</option>
                <option value="VG" {{ request('setup_type') == 'VG' ? 'selected' : '' }}>Volume Gainer</option>
                <option value="BOTH" {{ request('setup_type') == 'BOTH' ? 'selected' : '' }}>52W + Volume Confluence</option>
            </select>

            <select name="sort" class="bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-1.5 text-xs text-slate-800 dark:text-white focus:outline-none shadow-sm">
                <option value="priority" {{ request('sort', 'priority') == 'priority' ? 'selected' : '' }}>Confluence first</option>
                <option value="change_desc" {{ request('sort') == 'change_desc' ? 'selected' : '' }}>Daily change</option>
                <option value="volume_desc" {{ request('sort') == 'volume_desc' ? 'selected' : '' }}>Weekly volume change</option>
            </select>

            <button type="submit" class="px-4 py-1.5 bg-violet-600 hover:bg-violet-500 text-white text-xs font-bold rounded-xl shadow-sm transition">
                Filter
            </button>
            @if(request('search') || request('setup_type') || request('sort'))
                <a href="{{ route('trading-engine.candidates') }}" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 text-xs rounded-xl transition">
                    Clear
                </a>
            @endif
        </form>

        <div class="text-xs text-slate-600 dark:text-slate-400">
            Showing <span class="font-bold text-slate-900 dark:text-white">{{ $candidates->total() }}</span> archived signals
        </div>
    </div>

    <p class="text-xs text-slate-500 dark:text-slate-400">
        Entry reference is the snapshot LTP. The displayed stop is a 5% planning reference, not a technical support level; verify prices before trading.
    </p>

    <!-- Candidates Table -->
    <div class="glass-panel rounded-2xl overflow-hidden shadow-xl">
        <x-ui.data-table label="Trade candidates" export-name="trading-engine-trade-candidates">
                <thead>
                    <tr class="bg-slate-50 dark:bg-slate-900/90 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:text-slate-400 border-b border-slate-200 dark:border-slate-800">
                        <th class="py-3.5 px-4">Symbol</th>
                        <th class="py-3.5 px-4">Archive Signal</th>
                        <th class="py-3.5 px-4 text-right">Snapshot LTP (₹)</th>
                        <th class="py-3.5 px-4 text-right">Daily Change</th>
                        <th class="py-3.5 px-4 text-center">52W Streak</th>
                        <th class="py-3.5 px-4 text-right">1W Volume Change</th>
                        <th class="py-3.5 px-4 text-right">Reference Stop (5%)</th>
                        <th class="py-3.5 px-4 text-right">Target (2R)</th>
                        <th class="py-3.5 px-4 text-center">R:R</th>
                        <th class="py-3.5 px-4 text-center">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                    @forelse($candidates as $c)
                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40 transition-colors group">
                            <!-- Symbol -->
                            <td class="py-3 px-4">
                                <span class="font-extrabold text-slate-900 dark:text-white font-mono text-base group-hover:text-violet-600 dark:group-hover:text-violet-400 transition-colors block">
                                    {{ $c->stock->symbol }}
                                </span>
                                <span class="text-xs text-slate-500 dark:text-slate-400 truncate max-w-xs block">
                                    {{ $c->stock->company_name ?? 'Equity' }}
                                </span>
                                <span class="text-[10px] font-semibold text-violet-600 dark:text-violet-300">{{ $c->stock->marketCategoryLabel() }}</span>
                                <x-index-membership-hint :indices="$c->stock->marketIndices" />
                            </td>

                            <td class="py-3 px-4">
                                <span class="font-bold text-slate-700 dark:text-slate-200">{{ $c->source_label }}</span>
                                <span class="block text-[10px] text-slate-500 dark:text-slate-400">{{ $c->archive_date }}</span>
                            </td>

                            <td class="py-3 px-4 text-right font-mono font-bold text-slate-900 dark:text-white">
                                ₹{{ number_format($c->entry_price, 2) }}
                            </td>

                            <td class="py-3 px-4 text-right font-mono {{ $c->daily_change_pct >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}">
                                {{ number_format($c->daily_change_pct, 2) }}%
                            </td>

                            <td class="py-3 px-4 text-center font-mono">
                                {{ $c->consecutive_days > 0 ? $c->consecutive_days.' days' : '—' }}
                            </td>

                            <td class="py-3 px-4 text-right font-mono">
                                {{ $c->week1_change > 0 ? number_format($c->week1_change, 2).'x' : '—' }}
                            </td>

                            <td class="py-3 px-4 text-right font-mono font-bold text-rose-600 dark:text-rose-400">
                                ₹{{ number_format($c->stop_loss, 2) }}
                            </td>

                            <td class="py-3 px-4 text-right font-mono text-emerald-700 dark:text-emerald-300 font-semibold">
                                ₹{{ number_format($c->target_2r, 2) }}
                            </td>

                            <td class="py-3 px-4 text-center font-mono font-extrabold text-amber-600 dark:text-amber-400">
                                1 : {{ number_format($c->rr_ratio, 1) }}
                            </td>

                            <!-- Action -->
                            <td class="py-3 px-4 text-center">
                                <a href="{{ route('risk-calculator.index', ['symbol' => $c->stock->symbol, 'entry' => $c->entry_price, 'sl' => $c->stop_loss, 'target' => $c->target_2r]) }}"
                                   class="inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-bold bg-violet-50 hover:bg-violet-100 dark:bg-violet-600/20 dark:hover:bg-violet-600/40 text-violet-700 dark:text-violet-300 border border-violet-200 dark:border-violet-500/30 transition gap-1 shadow-sm">
                                    <span>🧮</span> Calculate Size
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="py-12 text-center text-slate-500 dark:text-slate-400">
                                No eligible archived signals match this filter.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.data-table>

        @if($candidates->hasPages())
            <div class="px-4 py-3 bg-slate-50 dark:bg-slate-900/60 border-t border-slate-200 dark:border-slate-800">
                {{ $candidates->links() }}
            </div>
        @endif
    </div>

</div>
@endsection
