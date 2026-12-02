@extends('layouts.app')

@section('title', $report['stock']['symbol'].' 360° report - InvestingIQ')

@section('content')
@php
    $c = $report['components'];
    $labelStyles = [
        'Strengthening' => 'bg-emerald-500/15 text-emerald-800 border-emerald-500/30 dark:text-emerald-300',
        'Neutral' => 'bg-slate-500/15 text-slate-700 border-slate-500/30 dark:text-slate-300',
        'Weakening' => 'bg-rose-500/15 text-rose-800 border-rose-500/30 dark:text-rose-300',
        'Not enough data' => 'bg-slate-500/10 text-slate-500 border-slate-500/20',
    ];
    $areas = ['trend' => ['Price trend', '📈'], 'institutional' => ['Fund houses', '🏦'], 'deals' => ['Large deals', '🤝'], 'news' => ['News sentiment', '📰']];
    $toneClasses = [
        'positive' => 'border-emerald-500/30 bg-emerald-500/5',
        'negative' => 'border-rose-500/30 bg-rose-500/5',
        'neutral' => 'border-slate-200 bg-slate-50 dark:border-slate-800 dark:bg-slate-800/40',
    ];
    $dot = ['positive' => 'bg-emerald-500', 'negative' => 'bg-rose-500', 'neutral' => 'bg-slate-400'];
    $sentimentTone = fn ($value) => $value === null ? 'neutral' : ($value > 0 ? 'positive' : ($value < 0 ? 'negative' : 'neutral'));
    $money = fn ($value) => '₹'.number_format((float) $value, 2);
    $pct = fn ($value) => $value === null ? '—' : (($value >= 0 ? '+' : '').number_format($value, 1).'%');
    $backUrl = $portfolio ? route('portfolio.index', ['portfolio' => $portfolio->id]) : route('portfolio.index');
@endphp

<div class="space-y-6">
    <div class="glass-panel rounded-3xl p-6">
        <a href="{{ $backUrl }}" class="text-xs font-semibold text-indigo-600 hover:underline dark:text-indigo-300">← Back to Portfolio</a>
        <div class="mt-2 flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
            <div class="min-w-0">
                <h1 class="font-heading text-2xl font-black tracking-tight text-slate-900 dark:text-white">{{ $report['stock']['name'] }} <span class="font-mono text-base font-semibold text-slate-500">{{ $report['stock']['symbol'] }}</span></h1>
                <div class="mt-2 flex flex-wrap gap-1.5 text-[11px] font-semibold text-slate-600 dark:text-slate-300">
                    <x-ui.stock-tags :category="$report['stock']['market_category']" :sector="$report['stock']['sector']" />
                    @if($report['stock']['market_cap_cr'])<span class="rounded-full border border-slate-200 px-2.5 py-0.5 dark:border-slate-700">Market cap ₹{{ number_format($report['stock']['market_cap_cr']) }} Cr</span>@endif
                </div>
                <p class="mt-3 max-w-3xl text-sm leading-relaxed text-slate-700 dark:text-slate-300">{{ $report['summary'] }}</p>
            </div>
            <div class="flex shrink-0 flex-col items-start gap-3 lg:items-end">
                <div class="rounded-2xl border px-5 py-3 text-center {{ $labelStyles[$report['label']] ?? $labelStyles['Not enough data'] }}">
                    <div class="text-[10px] font-bold uppercase tracking-wider opacity-80">Overall reading</div>
                    <div class="text-xl font-black">{{ strtoupper($report['label']) }}</div>
                    <div class="font-mono text-xs tabular-nums">{{ $report['score'] > 0 ? '+' : '' }}{{ number_format($report['score'], 2) }} · {{ $report['confidence_label'] }} confidence</div>
                </div>
                @feature('research_reports')
                    <a href="{{ route('research.show', $stock->symbol) }}" class="rounded-xl border border-amber-400/60 bg-[#1B2A4A] px-4 py-2 text-xs font-bold text-white shadow hover:bg-[#24375f]">📑 Full research report</a>
                @endfeature
                @if($canScan)
                    <button type="button" id="scan-button" class="hidden rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow hover:bg-indigo-500 disabled:cursor-progress disabled:opacity-70">↻ Scan latest sources</button>
                    <noscript>
                        <form method="POST" action="{{ route('insights.stock.refresh', $stock->symbol) }}">
                            @csrf
                            <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow hover:bg-indigo-500">↻ Refresh news &amp; deals</button>
                        </form>
                    </noscript>
                @endif
            </div>
        </div>
    </div>

    @php
        $needsScan = $canScan && ($lastScan === null || $lastScan->lt(now()->subHours(3)));
        $scanSources = ['nse' => 'NSE announcements', 'bse' => 'BSE announcements', 'deals' => 'NSE bulk & block deals', 'google' => 'Google News', 'press' => 'Moneycontrol, Economic Times, Business Standard, Mint', 'yahoo' => 'Yahoo Finance', 'sector' => 'Sector news', 'ai' => 'AI sentiment scoring'];
    @endphp
    <x-ui.ai-notice what="The overall reading, news sentiment and highlights on this page are" />

    <section id="scan-panel" class="glass-panel rounded-2xl p-4" aria-label="Source scan"
             data-scan-url="{{ route('insights.stock.scan', $stock->symbol) }}" data-auto="{{ $needsScan ? '1' : '0' }}">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 id="scan-title" class="text-sm font-bold text-slate-900 dark:text-white">{{ ! $canScan ? 'Showing the latest stored readings' : ($needsScan ? 'Checking the latest from the exchanges, news sites and Yahoo Finance…' : 'Sources are up to date') }}</h2>
                <p id="scan-subtitle" class="text-[11px] text-slate-500 dark:text-slate-400">
                    @if($lastScan)Last scanned {{ $lastScan->diffForHumans() }}.@else Not scanned yet.@endif
                    This page is already showing everything collected so far.
                    @unless($canScan)
                        <span class="mt-1 block font-semibold text-amber-700 dark:text-amber-300">{{ $untrackedMessage }}
                            <a href="{{ route('pricing.index') }}" class="underline">See plans</a>
                        </span>
                    @endunless
                </p>
            </div>
        </div>
        <ul id="scan-sources" class="mt-3 {{ $needsScan ? '' : 'hidden' }} grid grid-cols-1 gap-1.5 text-xs sm:grid-cols-2 lg:grid-cols-4">
            @foreach($scanSources as $key => $label)
                <li data-source="{{ $key }}" class="flex items-start gap-2 rounded-lg bg-slate-50 px-3 py-2 dark:bg-slate-800/50">
                    <span data-icon class="mt-0.5 inline-block h-3 w-3 shrink-0 rounded-full bg-slate-300 dark:bg-slate-600"></span>
                    <span class="min-w-0"><span class="block font-semibold text-slate-700 dark:text-slate-200">{{ $label }}</span><span data-note class="block text-[10px] text-slate-500 dark:text-slate-400">Waiting…</span></span>
                </li>
            @endforeach
        </ul>
    </section>

    @if($position)
        <section class="glass-panel rounded-2xl p-5" aria-label="Your position">
            <h2 class="text-sm font-bold text-slate-900 dark:text-white">Your position in {{ $portfolio->name }}</h2>
            <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-5">
                <x-ui.kpi-card label="Quantity" :value="rtrim(rtrim(number_format($position['quantity'], 4), '0'), '.')" />
                <x-ui.kpi-card label="Average cost" :value="$money($position['average_cost'])" />
                <x-ui.kpi-card label="Market value" :value="$position['market_value'] !== null ? $money($position['market_value']) : '—'" />
                <x-ui.kpi-card label="Unrealised P&L" :value="$position['unrealized_pnl'] !== null ? $money($position['unrealized_pnl']) : '—'" :trend="($position['unrealized_pnl'] ?? 0) >= 0 ? 'positive' : 'negative'" />
                <x-ui.kpi-card label="Share of portfolio" :value="$position['weight_pct'] !== null ? $position['weight_pct'].'%' : '—'" />
            </div>
            @if($deep['position'])
                @include('insights._deep', ['part' => 'position'])
            @endif
        </section>
    @endif

    @include('insights._deep', ['part' => 'watch'])

    <section aria-label="Key highlights">
        <h2 class="mb-3 text-sm font-bold text-slate-900 dark:text-white">Key highlights</h2>
        @if($report['highlights'] === [])
            <p class="glass-panel rounded-2xl p-4 text-sm text-slate-500 dark:text-slate-400">Nothing unusual stands out right now. Press <em>Refresh news &amp; deals</em> to collect the latest.</p>
        @else
            <ul class="grid grid-cols-1 gap-2 lg:grid-cols-2">
                @foreach($report['highlights'] as $highlight)
                    <li class="flex gap-3 rounded-xl border p-3 {{ $toneClasses[$highlight['tone']] }}">
                        <span class="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full {{ $dot[$highlight['tone']] }}" aria-hidden="true"></span>
                        <div class="min-w-0 text-sm text-slate-800 dark:text-slate-200">
                            <div class="mb-0.5 text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                {{ $highlight['area'] }}@if($highlight['date']) · {{ \Carbon\Carbon::parse($highlight['date'])->format('d M') }}@endif
                                <span class="sr-only">{{ $highlight['tone'] }}</span>
                            </div>
                            @if($highlight['url'])
                                <a href="{{ $highlight['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="hover:underline">{{ $highlight['text'] }}</a>
                            @else
                                {{ $highlight['text'] }}
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- The last seven days, from every source --}}
    @php
        $week = $report['week'];
        $chipClass = function (string $label): string {
            return match (true) {
                str_contains($label, 'NSE') || str_contains($label, 'BSE') => 'bg-indigo-500/15 text-indigo-800 dark:text-indigo-300',
                str_contains($label, 'Yahoo') => 'bg-violet-500/15 text-violet-800 dark:text-violet-300',
                str_contains($label, 'Moneycontrol') => 'bg-emerald-500/15 text-emerald-800 dark:text-emerald-300',
                preg_match('/economic times|business standard|mint|financial express|livemint/i', $label) === 1 => 'bg-teal-500/15 text-teal-800 dark:text-teal-300',
                default => 'bg-sky-500/15 text-sky-800 dark:text-sky-300',
            };
        };
        $weekDot = ['positive' => 'bg-emerald-500', 'negative' => 'bg-rose-500', 'neutral' => 'bg-slate-400'];
    @endphp
    <section id="this-week" class="glass-panel rounded-2xl p-5" aria-label="This week at a glance">
        <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">🗓️ This week at a glance</h2>
                <p class="text-[11px] text-slate-500 dark:text-slate-400">{{ \Carbon\Carbon::parse($week['from'])->format('d M') }} – {{ \Carbon\Carbon::parse($week['to'])->format('d M Y') }} · {{ $week['total'] }} {{ $week['total'] === 1 ? 'item' : 'items' }} from all sources</p>
            </div>
            @if($week['total'] > 0)
                <p class="text-[11px] font-semibold text-slate-600 dark:text-slate-300">
                    <span class="text-emerald-700 dark:text-emerald-300">{{ $week['sentiment']['positive'] }} positive</span> ·
                    <span class="text-rose-700 dark:text-rose-300">{{ $week['sentiment']['negative'] }} negative</span> ·
                    {{ $week['sentiment']['neutral'] }} neutral @if($week['sentiment']['unscored'] > 0) · {{ $week['sentiment']['unscored'] }} awaiting assessment @endif
                </p>
            @endif
        </div>

        @if($week['total'] === 0)
            <p class="mt-3 rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">Nothing collected for the last seven days yet. The scan above fetches the latest; press <em>Scan latest sources</em> to run it again.</p>
        @else
            <div class="mt-3 flex flex-wrap gap-1.5">
                @foreach($week['by_source'] as $label => $count)
                    <span class="rounded-full px-2.5 py-1 text-[11px] font-bold {{ $chipClass($label) }}">{{ $label }} · {{ $count }}</span>
                @endforeach
            </div>
            <div class="mt-4 space-y-4">
                @foreach($week['days'] as $day)
                    <div>
                        <h3 class="text-[11px] font-extrabold uppercase tracking-wider text-slate-500 dark:text-slate-400">{{ $day['label'] }}</h3>
                        <ul class="mt-1.5 space-y-1.5">
                            @foreach($day['items'] as $item)
                                @php
                                    $tone = $item['sentiment'] === null ? 'neutral' : ($item['sentiment'] > 0 ? 'positive' : ($item['sentiment'] < 0 ? 'negative' : 'neutral'));
                                @endphp
                                <li class="flex gap-3 rounded-lg border border-slate-200 px-3 py-2 text-xs dark:border-slate-800">
                                    <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full {{ $weekDot[$tone] }}" title="{{ $item['sentiment'] === null ? 'Awaiting assessment' : ($item['sentiment'] > 0 ? 'Positive' : ($item['sentiment'] < 0 ? 'Negative' : 'Neutral')) }}"></span>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="rounded-full px-2 py-0.5 text-[10px] font-bold {{ $chipClass($item['source']) }}">{{ $item['source'] }}</span>
                                            @if($item['category'] !== 'general')<span class="text-[10px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ str_replace('_', ' ', $item['category']) }}</span>@endif
                                            @if($item['importance'] >= 4)<span class="text-[10px] font-extrabold text-amber-600 dark:text-amber-400">IMPORTANT</span>@endif
                                            @if($item['time'])<span class="font-mono text-[10px] text-slate-400">{{ $item['time'] }}</span>@endif
                                        </div>
                                        @if($item['url'])
                                            <a href="{{ $item['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="mt-0.5 block font-semibold text-slate-900 hover:underline dark:text-white">{{ $item['headline'] }}</a>
                                        @else
                                            <span class="mt-0.5 block font-semibold text-slate-900 dark:text-white">{{ $item['headline'] }}</span>
                                        @endif
                                        @if($item['reason'])<span class="block text-[11px] text-slate-500 dark:text-slate-400">{{ $item['reason'] }}</span>@endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        @endif

        <p class="mt-4 text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
            News from Google, Yahoo Finance and the business press reaches back a full week. NSE and BSE filings are collected as they are published and
            only exist for the current day on the exchanges' own feeds, so their history builds up day by day @if($week['oldest_collected']) (collected since {{ \Carbon\Carbon::parse($week['oldest_collected'])->format('d M') }})@endif.
        </p>
    </section>

    <section class="glass-panel rounded-2xl p-5" aria-label="More on other sites">
        <h2 class="text-sm font-bold text-slate-900 dark:text-white">🔗 Go deeper on other sites</h2>
        <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">Google Finance and Screener offer no feed we may read automatically, so open them directly for charts, ratios and long-term financials.</p>
        <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
            @foreach($report['links'] as $link)
                <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" class="rounded-xl border border-slate-200 p-3 transition hover:border-indigo-400 dark:border-slate-800">
                    <span class="block text-sm font-bold text-slate-900 dark:text-white">{{ $link['label'] }} ↗</span>
                    <span class="mt-0.5 block text-[10px] text-slate-500 dark:text-slate-400">{{ $link['note'] }}</span>
                </a>
            @endforeach
        </div>
    </section>

    <section class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Scores by area">
        @foreach($areas as $key => [$title, $icon])
            @php($component = $c[$key])
            <article class="glass-panel rounded-2xl p-4 {{ $component['available'] ? '' : 'opacity-70' }}">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><span aria-hidden="true">{{ $icon }}</span> {{ $title }}</h3>
                    <span class="text-[10px] text-slate-400">weight {{ (int) (\App\Services\Insights\StockInsightService::WEIGHTS[$key] * 100) }}%</span>
                </div>
                @if($component['available'])
                    @php($width = min(50, abs($component['score']) / 2 * 50))
                    <div class="relative mt-3 h-2.5 rounded-full bg-slate-200 dark:bg-slate-800" role="img" aria-label="{{ $title }} score {{ $component['score'] }} on a scale from minus 2 to plus 2">
                        <div class="absolute left-1/2 top-0 h-2.5 w-px bg-slate-400"></div>
                        <div class="absolute top-0 h-2.5 rounded-full {{ $component['score'] >= 0 ? 'left-1/2 bg-emerald-500' : 'bg-rose-500' }}" style="{{ $component['score'] >= 0 ? '' : 'right: 50%;' }} width: {{ $width }}%"></div>
                    </div>
                    <div class="mt-1 flex justify-between font-mono text-[10px] text-slate-400"><span>−2</span><span class="font-bold text-slate-700 dark:text-slate-200">{{ $component['score'] > 0 ? '+' : '' }}{{ number_format($component['score'], 2) }}</span><span>+2</span></div>
                @endif
                <p class="mt-2 text-sm font-semibold text-slate-800 dark:text-slate-200">{{ $component['headline'] }}</p>
                @if($component['locked'] ?? false)
                    <a href="{{ route('pricing.index', ['required_tier' => 'ELITE']) }}" class="mt-1 inline-block text-xs font-bold text-amber-700 hover:underline dark:text-amber-300">🔒 Upgrade to see it</a>
                @endif
            </article>
        @endforeach
    </section>

    @include('insights._deep', ['part' => 'risk'])

    {{-- Price trend --}}
    <section class="glass-panel rounded-2xl p-5" aria-label="Price trend">
        <h2 class="text-sm font-bold text-slate-900 dark:text-white">📈 Price trend</h2>
        @if($c['trend']['available'])
            @php($m = $c['trend']['metrics'])
            <div class="mt-3 grid grid-cols-1 gap-4 lg:grid-cols-3">
                <x-ui.chart-container class="lg:col-span-2" title="Closing price, last {{ count($c['trend']['series']) }} sessions" label="Line chart of the stock's closing price" height="h-56"
                    :chart="['type' => 'line', 'data' => ['labels' => array_column($c['trend']['series'], 0), 'datasets' => [['label' => 'Close (₹)', 'data' => array_column($c['trend']['series'], 1), 'borderColor' => '#6366f1', 'backgroundColor' => '#6366f1', 'pointRadius' => 0, 'borderWidth' => 2, 'tension' => 0.2]]], 'options' => ['plugins' => ['legend' => ['display' => false]], 'scales' => ['y' => ['beginAtZero' => false]]]]" />
                <dl class="grid grid-cols-2 content-start gap-x-4 gap-y-3 text-xs">
                    @foreach([['Last close', $money($m['last_close'])], ['As of', \Carbon\Carbon::parse($m['as_of'])->format('d M Y')], ['5-session change', $pct($m['return_5d'])], ['20-session change', $pct($m['return_20d'])], ['60-session change', $pct($m['return_60d'])], ['From recent high', $pct($m['from_recent_high_pct'])], ['20-session average', $m['sma_20'] ? $money($m['sma_20']) : '—'], ['50-session average', $m['sma_50'] ? $money($m['sma_50']) : '—'], ['Volume vs average', $m['volume_vs_average'] ? number_format($m['volume_vs_average'], 1).'x' : '—'], ['Days on 52W-high list (30d)', $m['days_on_52w_high_list']]] as [$label, $value])
                        <div><dt class="text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">{{ $label }}</dt><dd class="mt-0.5 font-mono font-bold tabular-nums text-slate-900 dark:text-white">{{ $value }}</dd></div>
                    @endforeach
                </dl>
            </div>
            <ul class="mt-4 space-y-1.5 text-xs text-slate-700 dark:text-slate-300">
                @foreach($c['trend']['points'] as $point)
                    <li class="flex gap-2"><span class="font-mono tabular-nums {{ $point['impact'] > 0 ? 'text-emerald-600' : ($point['impact'] < 0 ? 'text-rose-600' : 'text-slate-400') }}">{{ $point['impact'] > 0 ? '+' : '' }}{{ number_format($point['impact'], 2) }}</span><span>{{ $point['text'] }}</span></li>
                @endforeach
            </ul>
        @else
            <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ $c['trend']['headline'] }}</p>
        @endif
    </section>

    {{-- Fund houses --}}
    <section class="glass-panel rounded-2xl p-5" aria-label="Fund house activity">
        <h2 class="text-sm font-bold text-slate-900 dark:text-white">🏦 What fund houses are doing</h2>
        @if($c['institutional']['available'])
            @php($m = $c['institutional']['metrics'])
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $m['period'] }} · {{ $m['fund_houses'] }} fund houses · {{ $m['schemes_buying'] }} schemes buying, {{ $m['schemes_selling'] }} selling, {{ $m['schemes_unchanged'] }} unchanged</p>
            <ul class="mt-3 space-y-1.5 text-xs text-slate-700 dark:text-slate-300">
                @foreach($c['institutional']['points'] as $point)<li>• {{ $point['text'] }}</li>@endforeach
            </ul>
            <div class="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                @foreach([['Adding', $c['institutional']['top_buyers'], 'text-emerald-700 dark:text-emerald-300'], ['Trimming', $c['institutional']['top_sellers'], 'text-rose-700 dark:text-rose-300']] as [$title, $houses, $tone])
                    <div>
                        <h3 class="text-xs font-extrabold {{ $tone }}">{{ $title }}</h3>
                        @forelse($houses as $house)
                            <div class="mt-1.5 flex items-center justify-between gap-3 rounded-lg bg-slate-50 px-3 py-2 text-xs dark:bg-slate-800/50">
                                <span class="min-w-0 truncate font-semibold text-slate-800 dark:text-slate-200">{{ $house['name'] }}</span>
                                <span class="shrink-0 font-mono tabular-nums {{ $tone }}">{{ $house['net_delta'] > 0 ? '+' : '' }}{{ number_format($house['net_delta'], 2) }} pp · {{ $house['schemes'] }} {{ $house['schemes'] === 1 ? 'scheme' : 'schemes' }}</span>
                            </div>
                        @empty
                            <p class="mt-1.5 text-xs text-slate-500">None this month.</p>
                        @endforelse
                    </div>
                @endforeach
            </div>
            <p class="mt-3 text-[11px] text-slate-500 dark:text-slate-400">pp = percentage points of a scheme's portfolio. <a href="{{ route('mutual-funds.index', ['stock' => $stock->symbol, 'market_category' => 'ALL']) }}" class="font-semibold text-indigo-600 underline dark:text-indigo-300">Open in MF Trends</a> for scheme-level detail.</p>
        @elseif($c['institutional']['locked'] ?? false)
            <div><a href="{{ route('pricing.index', ['required_tier' => 'ELITE']) }}" class="mt-2 inline-flex items-center gap-1.5 rounded-lg border border-dashed border-amber-400/60 px-3 py-2 text-xs font-bold text-amber-800 hover:bg-amber-50 dark:text-amber-300 dark:hover:bg-amber-500/10">🔒 Comes with the {{ config('plans.plans.ELITE.name') }} plan: see which fund houses are buying or selling, month by month</a></div>
        @else
            <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ $c['institutional']['headline'] }}</p>
        @endif
    </section>

    @include('insights._deep', ['part' => 'flows'])
    @include('insights._deep', ['part' => 'sector'])

    {{-- Deals --}}
    <section class="glass-panel rounded-2xl p-5" aria-label="Bulk and block deals">
        <h2 class="text-sm font-bold text-slate-900 dark:text-white">🤝 Bulk &amp; block deals (last 30 days)</h2>
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $c['deals']['headline'] }}</p>
        @if(! empty($c['deals']['deals']))
            <ul class="mt-3 space-y-2">
                @foreach($c['deals']['deals'] as $deal)
                    <li class="flex gap-3 rounded-xl border p-3 text-xs {{ $toneClasses[$sentimentTone($deal['sentiment'])] }}">
                        <span class="mt-1 h-2.5 w-2.5 shrink-0 rounded-full {{ $dot[$sentimentTone($deal['sentiment'])] }}"></span>
                        <div class="min-w-0">
                            <div class="font-semibold text-slate-800 dark:text-slate-200">{{ $deal['headline'] }}</div>
                            <div class="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400">
                                {{ \Carbon\Carbon::parse($deal['date'])->format('d M Y') }}
                                @if($deal['client_type'] === 'trading_firm') · trading firm (usually intraday)@elseif($deal['client_type'] === 'institution') · institution / fund @endif
                                @if($deal['reason']) — {{ $deal['reason'] }}@endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        <p class="mt-3 text-[11px] text-slate-500 dark:text-slate-400">Source: NSE bulk and block deal files. The exchange publishes only the latest day, so history builds up from when this app started collecting it.</p>
    </section>

    {{-- News --}}
    <section class="glass-panel rounded-2xl p-5" aria-label="News">
        <h2 class="text-sm font-bold text-slate-900 dark:text-white">📰 News about {{ $report['stock']['name'] }}</h2>
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $c['news']['headline'] }}</p>
        @foreach([['Company news', $c['news']['company_news'] ?? []], ['Sector news'.($report['stock']['sector'] ? ' · '.$report['stock']['sector'] : ''), $c['news']['sector_news'] ?? []]] as [$title, $articles])
            @if($articles !== [])
                <h3 class="mt-4 text-xs font-extrabold uppercase tracking-wider text-slate-500 dark:text-slate-400">{{ $title }}</h3>
                <ul class="mt-2 space-y-2">
                    @foreach($articles as $article)
                        <li class="flex gap-3 rounded-xl border p-3 text-xs {{ $toneClasses[$sentimentTone($article['sentiment'])] }}">
                            <span class="mt-1 h-2.5 w-2.5 shrink-0 rounded-full {{ $dot[$sentimentTone($article['sentiment'])] }}" aria-hidden="true"></span>
                            <div class="min-w-0">
                                <a href="{{ $article['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="font-semibold text-slate-900 hover:underline dark:text-white">{{ $article['headline'] }}</a>
                                <div class="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400">
                                    {{ $article['publisher'] }} · {{ \Carbon\Carbon::parse($article['date'])->format('d M') }}
                                    · <span class="font-semibold">{{ $article['sentiment'] > 0 ? 'Positive' : ($article['sentiment'] < 0 ? 'Negative' : 'Neutral') }}</span>
                                    @if($article['category'] !== 'general') · {{ ucfirst($article['category']) }}@endif
                                    @if($article['reason']) — {{ $article['reason'] }}@endif
                                    <span class="text-slate-400">({{ $article['classified_by'] === 'llm' ? 'AI-assessed' : 'keyword-assessed' }})</span>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endforeach
        <p class="mt-3 text-[11px] text-slate-500 dark:text-slate-400">Headlines come from Google News and link to their publishers. Sentiment is assessed automatically and can be wrong: read the story before acting on it.</p>
    </section>

    <p class="rounded-2xl border border-slate-200 bg-slate-50 p-4 text-[11px] leading-relaxed text-slate-600 dark:border-slate-800 dark:bg-slate-900/60 dark:text-slate-400">
        <strong>For information only, not investment advice.</strong> This report summarises public price, mutual-fund, exchange-deal and news data. It is generated automatically, may be incomplete or delayed,
        and does not take your goals, taxes or risk appetite into account. Exchange filings are collected from the day this app started watching them, so older history may be missing, and results dates are not included yet. Consult a SEBI-registered adviser before making investment decisions.
    </p>
</div>

<script>
(() => {
    const panel = document.getElementById('scan-panel');
    const button = document.getElementById('scan-button');
    if (!panel || !button) { return; }
    const title = document.getElementById('scan-title');
    const subtitle = document.getElementById('scan-subtitle');
    const list = document.getElementById('scan-sources');
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    const icons = { waiting: 'bg-slate-300 dark:bg-slate-600', running: 'bg-indigo-500 animate-pulse', ok: 'bg-emerald-500', fail: 'bg-rose-500', quiet: 'bg-slate-400' };
    button.classList.remove('hidden');

    const setRow = (key, state, note) => {
        const row = list.querySelector(`[data-source="${key}"]`);
        if (!row) { return; }
        row.querySelector('[data-icon]').className = `mt-0.5 inline-block h-3 w-3 shrink-0 rounded-full ${icons[state]}`;
        row.querySelector('[data-note]').textContent = note;
    };

    const run = async () => {
        button.disabled = true;
        button.textContent = 'Scanning…';
        list.classList.remove('hidden');
        title.textContent = 'Checking the latest from the exchanges, news sites and Yahoo Finance…';
        list.querySelectorAll('[data-source]').forEach((row) => setRow(row.dataset.source, 'running', 'Checking…'));

        try {
            const response = await fetch(panel.dataset.scanUrl, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token } });
            const payload = await response.json();
            if (response.status === 202) { throw new Error(payload.message ?? 'A scan is already running.'); }
            if (!response.ok || payload.state !== 'done') { throw new Error(payload.message ?? 'The scan could not finish.'); }

            let fresh = 0;
            payload.result.sources.forEach((source) => {
                const note = source.ok ? (source.items > 0 ? `${source.items} new` : (source.note ?? 'Nothing new')) : (source.note ?? 'Did not respond');
                setRow(source.key, source.ok ? (source.items > 0 ? 'ok' : 'quiet') : 'fail', note);
                fresh += source.key === 'ai' || source.key === 'sector' ? 0 : source.items;
            });
            const down = payload.result.sources.filter((source) => !source.ok).length;
            title.textContent = fresh > 0 ? `Scan complete: ${fresh} new ${fresh === 1 ? 'item' : 'items'} found.` : 'Scan complete: nothing new since the last check.';
            subtitle.textContent = down > 0 ? `${down} ${down === 1 ? 'source' : 'sources'} did not respond; the others are included below.` : 'Every source responded.';
            button.disabled = false;
            button.textContent = '↻ Scan latest sources';
            if (fresh > 0 || panel.dataset.auto === '1') { window.setTimeout(() => window.location.reload(), 1400); }
        } catch (error) {
            title.textContent = 'The scan could not finish.';
            subtitle.textContent = error.message;
            list.querySelectorAll('[data-source]').forEach((row) => setRow(row.dataset.source, 'waiting', 'Not checked'));
            button.disabled = false;
            button.textContent = '↻ Try scanning again';
        }
    };

    button.addEventListener('click', () => { panel.dataset.auto = '0'; run(); });
    if (panel.dataset.auto === '1') { run(); }
})();
</script>
@endsection
