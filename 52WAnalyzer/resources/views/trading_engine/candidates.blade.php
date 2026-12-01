@extends('layouts.app')

@section('title', ($showPlans ? 'Trade Candidates' : 'Breakout Screener').' - InvestingIQ')

@php
    $gradeClasses = [
        'A' => 'bg-emerald-600 text-white',
        'B' => 'bg-amber-500 text-white',
        'C' => 'bg-slate-300 text-slate-800 dark:bg-slate-700 dark:text-slate-100',
    ];
    $outcomeClasses = [
        'target' => 'text-emerald-700 dark:text-emerald-300',
        'partial' => 'text-teal-700 dark:text-teal-300',
        'open' => 'text-slate-600 dark:text-slate-300',
        'stopped' => 'text-rose-700 dark:text-rose-300',
    ];
    $selectClass = 'bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-1.5 text-xs text-slate-800 dark:text-white focus:outline-none shadow-sm';
    $hasFilters = collect(request()->except(['page', 'date', 'market_category']))->filter(fn ($value) => filled($value))->isNotEmpty();
    $showOutcomes = $showPlans && ! $isLatest;
    $columnCount = 5 + ($showPlans ? 1 : 0) + ($showOutcomes ? 1 : 0) + 1;
@endphp

@section('content')
<div class="space-y-6">

    <!-- Navigation Subtabs -->
    <div class="flex items-center space-x-3 border-b border-slate-200 dark:border-slate-800 pb-3">
        <a href="{{ route('trading-engine.candidates') }}" class="px-4 py-2 rounded-xl text-sm font-bold bg-violet-50 dark:bg-violet-600/20 text-violet-700 dark:text-violet-300 border border-violet-200 dark:border-violet-500/30 flex items-center gap-2">
            <span>🎯</span> {{ $showPlans && ! $isEducation ? 'Trade Candidates' : 'Breakout Screener' }}
            <span class="px-2 py-0.5 text-xs rounded-full bg-violet-100 dark:bg-violet-500/20 text-violet-800 dark:text-violet-200 font-bold">{{ $totalCandidates }}</span>
        </a>
        <a href="{{ route('trading-engine.avoid') }}" class="px-4 py-2 rounded-xl text-sm font-semibold text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-slate-800/60 transition flex items-center gap-2">
            <span>⚠️</span> Risk Flags
        </a>
        <a href="{{ route('trading-engine.patterns') }}" class="px-4 py-2 rounded-xl text-sm font-semibold text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-slate-800/60 transition flex items-center gap-2">
            <span>📈</span> Chart Patterns
        </a>
    </div>

    {{-- What this page may show under SEBI rules in the current mode --}}
    @if($isInternalView)
        <div class="rounded-2xl border border-violet-300 bg-violet-50 px-4 py-3 text-xs text-violet-900 dark:border-violet-500/40 dark:bg-violet-500/10 dark:text-violet-200" role="note">
            <strong>Internal view.</strong> Trade plans, grades and outcomes are visible to you as admin only. Users see the factual screener, because InvestingIQ runs in analytics mode (not SEBI-registered).
        </div>
    @elseif($isEducation)
        <div class="rounded-2xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200" role="note">
            <strong>Education example.</strong> These are signals from {{ \Illuminate\Support\Carbon::parse($archiveDate)->format('j M Y') }}, more than three months ago, used to show how the screening rules and a rule-based trade plan work out. They are not recommendations and say nothing about future results.
        </div>
    @elseif(! $showPlans)
        <div class="rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-700 dark:border-slate-700 dark:bg-slate-900/70 dark:text-slate-300" role="note">
            <strong>Factual screener.</strong> Stocks that made a 52-week high or a volume spike, with their trend, volume and liquidity data. InvestingIQ is not registered with SEBI as a Research Analyst or Investment Adviser and does not recommend trades. To learn how rule-based trade plans work, pick an education example (data over three months old) in “Signals from”.
        </div>
    @endif

    <!-- Summary -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="glass-card p-4 rounded-2xl">
            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Signals from</span>
            <div class="mt-2 text-xl font-black text-slate-900 dark:text-white">{{ $archiveDate ? \Illuminate\Support\Carbon::parse($archiveDate)->format('D, j M Y') : 'No data yet' }}</div>
            <div class="text-[11px] mt-1 font-semibold {{ $isLatest ? 'text-violet-600 dark:text-violet-400' : 'text-amber-700 dark:text-amber-300' }}">
                {{ $isLatest ? 'Latest session' : ($isEducation ? 'Education example' : 'Past session').($showOutcomes ? ': outcomes shown' : '') }} · {{ $totalCandidates }} stocks
            </div>
        </div>

        <div class="glass-card p-4 rounded-2xl">
            @if($showPlans)
                <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Setup grades</span>
                <div class="mt-2 flex items-baseline gap-3 font-mono">
                    @foreach(['A', 'B', 'C'] as $letter)
                        <span class="text-2xl font-black {{ $letter === 'A' ? 'text-emerald-600 dark:text-emerald-400' : ($letter === 'B' ? 'text-amber-600 dark:text-amber-400' : 'text-slate-500 dark:text-slate-400') }}">{{ $gradeCounts[$letter] ?? 0 }}<span class="ml-0.5 text-xs">{{ $letter }}</span></span>
                    @endforeach
                </div>
                <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">A = score 75+, B = 60–74</div>
            @else
                <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Above the 50-day average</span>
                <div class="mt-2 text-2xl font-black font-mono text-emerald-600 dark:text-emerald-400">{{ $aboveTrendCount }} <span class="text-sm text-slate-500">of {{ $totalCandidates }}</span></div>
                <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">Stocks with 50+ days of prices</div>
            @endif
        </div>

        <div class="glass-card p-4 rounded-2xl">
            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">52W highs / Volume / Both</span>
            <div class="mt-2 text-2xl font-black font-mono text-slate-900 dark:text-white">
                <span class="text-emerald-600 dark:text-emerald-400">{{ $highCount }}</span> / <span class="text-amber-600 dark:text-amber-400">{{ $volumeCount }}</span> / <span class="text-violet-600 dark:text-violet-400">{{ $confluenceCount }}</span>
            </div>
            <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">“Both” = new high on heavy volume</div>
        </div>

        <div class="glass-card p-4 rounded-2xl">
            @if($outcomes)
                <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">How the rules played out</span>
                <div class="mt-2 space-y-1 text-xs text-slate-700 dark:text-slate-300">
                    @foreach(['all' => 'All', 'A' => 'Grade A'] as $key => $label)
                        @php($o = $outcomes[$key])
                        <div>
                            <strong>{{ $label }}:</strong>
                            @if($o['count'] > 0)
                                {{ $o['target'] }} hit 2R · {{ $o['stopped'] }} stopped · {{ $o['open'] }} open ·
                                <span class="font-bold {{ ($o['average_return'] ?? 0) >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}">{{ sprintf('%+.1f', $o['average_return']) }}% avg</span>
                            @else
                                no later prices yet
                            @endif
                        </div>
                    @endforeach
                </div>
            @elseif($showPlans)
                <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Check the method</span>
                <p class="mt-2 text-xs text-slate-600 dark:text-slate-300">Pick an earlier date to see how that day’s plans played out: stopped, 2R target hit or still open.</p>
            @else
                <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Learn the method</span>
                <p class="mt-2 text-xs text-slate-600 dark:text-slate-300">
                    @if($educationDates !== [])
                        Education examples (data over three months old) show rule-based trade plans and how they played out.
                    @else
                        Education examples appear once the data is more than three months old.
                    @endif
                </p>
            @endif
        </div>
    </div>

    <!-- Filters -->
    <form method="GET" action="{{ route('trading-engine.candidates') }}" class="glass-panel p-4 rounded-2xl flex flex-wrap items-end gap-2">
        <label class="space-y-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">
            <span class="block">Signals from</span>
            <select name="date" class="{{ $selectClass }}">
                <optgroup label="Recent sessions">
                    @foreach($signalDates as $date)
                        <option value="{{ $date }}" @selected($date === $archiveDate)>{{ \Illuminate\Support\Carbon::parse($date)->format('D, j M') }}{{ $loop->first ? ' (latest)' : '' }}</option>
                    @endforeach
                </optgroup>
                @if($educationDates !== [])
                    <optgroup label="Education examples (3+ months old)">
                        @foreach($educationDates as $date)
                            <option value="{{ $date }}" @selected($date === $archiveDate)>{{ \Illuminate\Support\Carbon::parse($date)->format('D, j M Y') }}</option>
                        @endforeach
                    </optgroup>
                @endif
            </select>
        </label>
        <label class="space-y-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">
            <span class="block">Search</span>
            <input type="text" name="search" value="{{ $filters['search'] }}" data-instrument-suggestions="stock" placeholder="Symbol or company" class="{{ $selectClass }} w-40">
        </label>
        <label class="space-y-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">
            <span class="block">Board</span>
            <select name="market_category" class="{{ $selectClass }}">
                @foreach($marketCategories as $key => $label)
                    <option value="{{ $key }}" @selected($marketCategory === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="space-y-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">
            <span class="block">Signal</span>
            <select name="setup_type" class="{{ $selectClass }}">
                @foreach(['ALL' => 'All signals', '52WH' => '52-week high', 'VG' => 'Volume gainer', 'BOTH' => 'Both (confluence)'] as $value => $label)
                    <option value="{{ $value }}" @selected($filters['setup_type'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        @if($showPlans)
            <label class="space-y-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">
                <span class="block">Grade</span>
                <select name="grade" class="{{ $selectClass }}">
                    @foreach(['ALL' => 'All grades', 'AB' => 'A and B', 'A' => 'A only'] as $value => $label)
                        <option value="{{ $value }}" @selected($filters['grade'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="space-y-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">
                <span class="block">Max risk to stop</span>
                <select name="max_risk" class="{{ $selectClass }}">
                    <option value="">Any</option>
                    @foreach([4, 6, 8, 10] as $risk)
                        <option value="{{ $risk }}" @selected((string) $filters['max_risk'] === (string) $risk)>≤ {{ $risk }}%</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label class="space-y-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">
            <span class="block">Daily turnover</span>
            <select name="min_turnover" class="{{ $selectClass }}">
                <option value="">Any</option>
                @foreach([1, 5, 10, 25] as $crore)
                    <option value="{{ $crore }}" @selected((string) $filters['min_turnover'] === (string) $crore)>≥ ₹{{ $crore }} cr</option>
                @endforeach
            </select>
        </label>
        <label class="space-y-1 text-[11px] font-bold text-slate-500 dark:text-slate-400">
            <span class="block">Sort</span>
            <select name="sort" class="{{ $selectClass }}">
                @foreach($sorts as $value => $label)
                    <option value="{{ $value }}" @selected($filters['sort'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="inline-flex items-center gap-1.5 pb-2 text-xs font-semibold text-slate-700 dark:text-slate-300">
            <input type="checkbox" name="hide_extended" value="1" @checked($filters['hide_extended']) class="rounded border-slate-300"> Hide over 20% above 20-day avg
        </label>
        <button type="submit" class="px-4 py-1.5 bg-violet-600 hover:bg-violet-500 text-white text-xs font-bold rounded-xl shadow-sm transition">Apply</button>
        @if($hasFilters)
            <a href="{{ route('trading-engine.candidates', array_filter(['date' => $isLatest ? null : $archiveDate, 'market_category' => $marketCategory === \App\Models\Stock::DEFAULT_MARKET_CATEGORY ? null : $marketCategory])) }}" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 text-xs rounded-xl transition">Clear</a>
        @endif
        <span class="ml-auto pb-1.5 text-xs text-slate-600 dark:text-slate-400">Showing <strong class="text-slate-900 dark:text-white">{{ $candidates->total() }}</strong> of {{ $totalCandidates }}</span>
    </form>

    <p class="text-xs leading-relaxed text-slate-500 dark:text-slate-400">
        @if($showPlans)
            Plans are worked out by fixed rules from end-of-day prices. Entry is the signal day’s close. The stop sits below the 10-day swing low or 2 × ATR, whichever is closer, but never within one ATR of entry; targets are 1R, 2R and 3R of that risk. Open a row’s “Why” for every point of its score. Check live prices before acting.
        @else
            All figures are factual, from end-of-day prices: the signal day’s close, its average daily range (ATR), the 20- and 50-day averages, volume against its averages and average daily turnover. Use the risk calculator with your own stop to size any position you decide on.
        @endif
    </p>

    <!-- Candidates -->
    <div class="glass-panel rounded-2xl overflow-hidden shadow-xl">
        <x-ui.data-table label="{{ $showPlans ? 'Trade candidates' : 'Breakout screener' }}" export-name="trading-engine-{{ $showPlans ? 'trade-candidates' : 'breakout-screener' }}">
            <thead>
                <tr class="bg-slate-50 dark:bg-slate-900/90 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:text-slate-400 border-b border-slate-200 dark:border-slate-800">
                    @if($showPlans)
                        <th class="py-3.5 px-4">Setup</th>
                    @endif
                    <th class="py-3.5 px-4">Stock</th>
                    <th class="py-3.5 px-4">Signal</th>
                    <th class="py-3.5 px-4 text-right">{{ $showPlans ? 'Trade plan (₹)' : 'Price & range (₹)' }}</th>
                    <th class="py-3.5 px-4">Trend</th>
                    <th class="py-3.5 px-4 text-right">Volume &amp; liquidity</th>
                    @if($showOutcomes)
                        <th class="py-3.5 px-4">Since the signal</th>
                    @endif
                    <th class="py-3.5 px-4 text-center">Tools</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60 align-top">
                @forelse($candidates as $c)
                    <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40 transition-colors">
                        @if($showPlans)
                            <td class="py-3 px-4">
                                <div class="flex items-center gap-2">
                                    <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-sm font-black {{ $gradeClasses[$c->grade] }}" title="Setup grade">{{ $c->grade }}</span>
                                    <span class="font-mono text-sm font-bold text-slate-700 dark:text-slate-200">{{ $c->score }}</span>
                                </div>
                                @if($c->flags)
                                    <div class="mt-1.5 flex flex-wrap gap-1">
                                        @foreach($c->flags as $flag)
                                            <span class="rounded bg-rose-50 px-1.5 py-0.5 text-[10px] font-bold text-rose-700 ring-1 ring-rose-200 dark:bg-rose-500/10 dark:text-rose-300 dark:ring-rose-500/30">{{ $flag }}</span>
                                        @endforeach
                                    </div>
                                @endif
                                <details class="mt-1.5 text-[11px]">
                                    <summary class="cursor-pointer font-bold text-violet-700 dark:text-violet-300">Why</summary>
                                    <ul class="mt-1 w-64 space-y-0.5 text-slate-600 dark:text-slate-300">
                                        <li class="text-slate-500 dark:text-slate-400">Starts at 40</li>
                                        @foreach($c->reasons as $reason)
                                            <li><span class="font-mono font-bold {{ $reason['points'] >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}">{{ sprintf('%+d', $reason['points']) }}</span> {{ $reason['text'] }}</li>
                                        @endforeach
                                    </ul>
                                </details>
                            </td>
                        @endif

                        <td class="py-3 px-4">
                            <span class="font-extrabold text-slate-900 dark:text-white font-mono text-base block">{{ $c->stock->symbol }}</span>
                            <span class="text-xs text-slate-500 dark:text-slate-400 truncate max-w-[14rem] block">{{ $c->stock->company_name ?? 'Equity' }}</span>
                            <x-ui.stock-tags :category="$c->stock->marketCategoryLabel()" :sector="$c->stock->sector" class="mt-1" />
                            <x-index-membership-hint :indices="$c->stock->marketIndices" />
                            @if($isRegistered && in_array($c->stock->symbol, $heldSymbols, true))
                                <span class="mt-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">Research Analyst holds a position</span>
                            @endif
                        </td>

                        <td class="py-3 px-4 text-xs text-slate-700 dark:text-slate-300">
                            <span class="font-bold text-slate-800 dark:text-slate-100 block">{{ $c->source_label }}</span>
                            <span class="block font-mono {{ $c->daily_change_pct >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}">{{ sprintf('%+.2f', $c->daily_change_pct) }}% on the day</span>
                            @if($c->consecutive_days > 0)
                                <span class="block">{{ $c->consecutive_days }}-day streak at highs</span>
                            @endif
                        </td>

                        <td class="py-3 px-4 text-right font-mono text-xs">
                            <div class="text-sm font-bold text-slate-900 dark:text-white">{{ number_format($c->entry_price, 2) }}</div>
                            @if($showPlans)
                                <div class="font-bold text-rose-600 dark:text-rose-400" title="{{ $c->stop_method }}">Stop {{ number_format($c->stop_loss, 2) }} <span class="font-normal">({{ number_format($c->risk_pct, 1) }}%)</span></div>
                                <div class="font-sans text-[10px] text-slate-500 dark:text-slate-400">{{ $c->stop_method }}</div>
                                <div class="mt-0.5 text-emerald-700 dark:text-emerald-300">1R {{ number_format($c->target_1r, 2) }} · 2R {{ number_format($c->target_2r, 2) }}</div>
                            @else
                                <div class="font-sans text-[10px] text-slate-500 dark:text-slate-400">close on the signal day</div>
                                @if($c->atr !== null)
                                    <div class="mt-0.5 text-slate-600 dark:text-slate-300">ATR {{ number_format($c->atr, 2) }} ({{ number_format($c->atr / $c->entry_price * 100, 1) }}%)</div>
                                @endif
                                @if($c->close_in_range !== null)
                                    <div class="font-sans text-[10px] text-slate-500 dark:text-slate-400">closed {{ $c->close_in_range }}% up the day’s range</div>
                                @endif
                            @endif
                        </td>

                        <td class="py-3 px-4 text-xs text-slate-700 dark:text-slate-300">
                            @if($c->sma20 !== null)
                                <span class="block">
                                    20-day avg {!! $c->entry_price > $c->sma20 ? '<span class="text-emerald-600 dark:text-emerald-400">✓ above</span>' : '<span class="text-rose-600 dark:text-rose-400">✗ below</span>' !!}
                                    @if($c->sma50 !== null)
                                        · 50-day {!! $c->entry_price > $c->sma50 ? '<span class="text-emerald-600 dark:text-emerald-400">✓</span>' : '<span class="text-rose-600 dark:text-rose-400">✗</span>' !!}
                                    @endif
                                </span>
                                <span class="block">{{ sprintf('%+.1f', $c->extension_pct) }}% from the 20-day avg</span>
                            @else
                                <span class="block text-slate-500">Too little history for trend</span>
                            @endif
                            <span class="block font-semibold">
                                @if($c->prior_high !== null && $c->prior_high > $c->entry_price * 1.005)
                                    @if($showPlans && $c->rr_ratio !== null)
                                        {{ number_format($c->rr_ratio, 1) }}R to the prior high (₹{{ number_format($c->prior_high, 2) }})
                                    @else
                                        Prior high ₹{{ number_format($c->prior_high, 2) }} ({{ sprintf('%+.1f', ($c->prior_high / $c->entry_price - 1) * 100) }}%)
                                    @endif
                                @else
                                    At its highest price in the stored history
                                @endif
                            </span>
                        </td>

                        <td class="py-3 px-4 text-right font-mono text-xs text-slate-700 dark:text-slate-300">
                            <div>{{ $c->volume_ratio !== null ? number_format($c->volume_ratio, 1).'× 20-day vol' : '—' }}</div>
                            @if($c->week1_change > 0)
                                <div class="text-amber-700 dark:text-amber-300">{{ number_format($c->week1_change, 1) }}× 1-week avg</div>
                            @endif
                            <div class="font-sans text-[11px] text-slate-500 dark:text-slate-400">{{ $c->turnover_cr !== null ? '₹'.number_format($c->turnover_cr, $c->turnover_cr < 10 ? 2 : 0).' cr/day' : '' }}</div>
                        </td>

                        @if($showOutcomes)
                            <td class="py-3 px-4 text-xs">
                                @if($c->outcome)
                                    <span class="block font-bold {{ $outcomeClasses[$c->outcome['status']] }}">{{ $c->outcome['label'] }}</span>
                                    <span class="block font-mono {{ $c->outcome['return_pct'] >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}">{{ sprintf('%+.1f', $c->outcome['return_pct']) }}%</span>
                                    <span class="block text-[10px] text-slate-500 dark:text-slate-400">after {{ $c->outcome['sessions'] }} session{{ $c->outcome['sessions'] === 1 ? '' : 's' }}</span>
                                @else
                                    <span class="text-slate-500">No later prices</span>
                                @endif
                            </td>
                        @endif

                        <td class="py-3 px-4 text-center">
                            <div class="flex flex-col items-center gap-1.5">
                                <a href="{{ route('risk-calculator.index', $showPlans ? ['symbol' => $c->stock->symbol, 'entry' => $c->entry_price, 'sl' => $c->stop_loss, 'target' => $c->target_2r] : ['symbol' => $c->stock->symbol, 'entry' => $c->entry_price]) }}"
                                   class="inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-bold bg-violet-50 hover:bg-violet-100 dark:bg-violet-600/20 dark:hover:bg-violet-600/40 text-violet-700 dark:text-violet-300 border border-violet-200 dark:border-violet-500/30 transition gap-1 shadow-sm">
                                    🧮 Risk calculator
                                </a>
                                @feature('portfolio_insights')
                                    <a href="{{ route('insights.stock', $c->stock->symbol) }}" class="text-[11px] font-bold text-indigo-700 hover:underline dark:text-indigo-300">360° view</a>
                                @endfeature
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $columnCount }}" class="py-12 text-center text-slate-500 dark:text-slate-400">
                            No stocks match these filters.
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

    @if($isRegistered && $showPlans && ! $isEducation)
        <x-compliance.ra-disclosure :symbols="$candidates->getCollection()->map(fn ($c) => $c->stock->symbol)->all()" />
    @endif
</div>
@endsection
