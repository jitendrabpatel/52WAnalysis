@extends('layouts.app')

@section('title', 'Fund Flow Tracker - InvestingIQ')

@php
    $rows = $result['rows'] ?? [];
    $crore = fn (float $value): string => ($value > 0 ? '+' : ($value < 0 ? '−' : '')).'₹'.number_format(abs($value), abs($value) >= 100 ? 0 : 1).' cr';
    $percent = fn (?float $value): string => $value === null ? '—' : ($value > 0 ? '+' : '').number_format($value, 1).'%';
    $tone = fn (float $value): string => $value > 0 ? 'text-emerald-700 dark:text-emerald-400' : ($value < 0 ? 'text-rose-700 dark:text-rose-400' : 'text-slate-500');
    $stanceClasses = [
        'New' => 'bg-emerald-600 text-white',
        'Buying' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
        'Holding' => 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
        'Selling' => 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
        'Exited' => 'bg-rose-600 text-white',
    ];
    $shortHouse = fn (string $amc): string => trim(str_ireplace([' Mutual Fund', ' Prudential', ' Asset', ' India'], '', $amc));
    $explanations = [
        'basket' => 'Pick up to five fund houses and a category. See where they agree: how many are buying or selling each stock, and whether every other fund house is doing the same or the opposite.',
        'unusual' => 'Stocks that far more schemes bought (or sold) this month than is normal, compared with other stocks this month and with the stock\'s own earlier months.',
        'entries' => 'Stocks that schemes bought for the first time, or sold completely, this month. A position opened by several fund houses at once is a strong vote of confidence.',
        'streaks' => 'Stocks that funds kept adding to (or cutting) month after month, up to the latest month. Persistent buying usually reflects a lasting change of view, not a one-off trade.',
        'breadth' => 'How many schemes hold each stock now compared with a few months ago. More holders from a small base often comes before wider institutional interest.',
        'sectors' => 'Where fund money is moving between sectors, month by month. Leave the fund houses blank for all active funds, or pick up to five to see where those managers are rotating.',
    ];
    $filterBase = ['view' => $view, 'category' => $category, 'passive' => $includePassive ? 1 : null, 'listings' => $includeListings ? 1 : null, 'month' => $month['date'] ?? null, 'periods' => $periods, 'amcs' => $selectedAmcs];
    $fieldClass = 'w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200';
    $labelClass = 'block text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400';

    // Every count opens the list of schemes behind it (see the script at the end).
    $monthList = $months->values();
    $latestDate = $monthList->first()['date'] ?? null;
    $monthDate = $month['date'] ?? $latestDate;
    $windowFrom = $monthList->take(max(1, $periods))->last()['date'] ?? $latestDate;
    $schemes = function (array $row, string $show, ?string $from, ?string $to, array $amcs = [], bool $excludeAmcs = false) use ($category): string {
        $attributes = [
            'data-schemes' => '',
            'data-stock-key' => $row['stock_key'],
            'data-stock-name' => $row['stock_name'],
            'data-show' => $show,
            'data-from' => $from,
            'data-to' => $to,
            'data-category' => $category,
            'data-amcs' => json_encode(array_values($amcs)),
            'data-exclude-amcs' => $excludeAmcs ? '1' : '',
            'aria-haspopup' => 'dialog',
            'aria-controls' => 'fund-flow-schemes',
            'title' => 'See which schemes',
        ];

        return collect($attributes)->map(fn ($value, $name): string => $name.'="'.e((string) $value).'"')->join(' ');
    };
    $countButton = 'rounded-lg px-2 py-1 underline decoration-dotted underline-offset-4 transition hover:bg-indigo-50 hover:decoration-indigo-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 dark:hover:bg-indigo-500/10';
@endphp

@section('content')
<div class="space-y-6">
    <div class="glass-panel rounded-3xl border border-indigo-200 bg-gradient-to-r from-indigo-50/80 via-white to-white p-6 dark:border-indigo-500/30 dark:from-indigo-950/30 dark:via-slate-900 dark:to-slate-900">
        <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-center">
            <div>
                <div class="mb-2 inline-flex items-center gap-2 rounded-full border border-indigo-500/20 bg-indigo-500/10 px-2.5 py-1 text-xs font-bold uppercase tracking-wider text-indigo-700 dark:text-indigo-300">
                    <span aria-hidden="true">🧭</span> Fund Flow Tracker
                </div>
                <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">What fund managers are actually buying and selling</h1>
                <p class="mt-1 max-w-3xl text-sm text-slate-600 dark:text-slate-400">
                    Based on the number of shares each scheme holds, so a price move is never mistaken for buying. Bonus issues and splits are adjusted for. Index funds and ETFs are left out unless you include them, because they only follow their index.
                </p>
            </div>
            <div class="flex shrink-0 flex-col gap-2 text-sm">
                @if($months->isNotEmpty())
                    <div class="rounded-2xl border border-slate-200 bg-white/80 px-4 py-3 dark:border-slate-700 dark:bg-slate-900/70">
                        <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Latest holdings</div>
                        <div class="mt-1 text-lg font-extrabold text-slate-900 dark:text-white">{{ $months->first()['label'] }}</div>
                    </div>
                @endif
                <a href="{{ route('mutual-funds.index') }}" class="text-center text-xs font-bold text-indigo-700 hover:underline dark:text-indigo-300">← Scheme buying &amp; selling trends</a>
            </div>
        </div>
    </div>

    @if($months->isEmpty())
        <div class="glass-card rounded-2xl p-6 text-sm text-slate-600 dark:text-slate-300">
            Fund flows need at least two months of holdings. Import holdings, then run <code>php artisan mutual-funds:build-flows</code>.
        </div>
    @else
        <nav class="flex flex-wrap gap-2" aria-label="Fund flow tracker views">
            @foreach($views as $key => $label)
                @if(! $advanced && in_array($key, $advancedViews, true))
                    <a href="{{ route('pricing.index', ['required_tier' => 'ELITE']) }}" title="Comes with the {{ config('plans.plans.ELITE.name') }} plan"
                       class="rounded-xl border border-dashed border-slate-300 px-3.5 py-2 text-xs font-bold text-slate-400 hover:border-amber-400 hover:text-amber-700 dark:border-slate-700 dark:text-slate-500">🔒 {{ $label }}</a>
                    @continue
                @endif
                <a href="{{ route('mutual-funds.signals', array_filter(['view' => $key, 'category' => $category, 'passive' => $includePassive ? 1 : null, 'amcs' => $selectedAmcs])) }}"
                   @if($view === $key) aria-current="page" @endif
                   class="rounded-xl px-3.5 py-2 text-xs font-bold transition {{ $view === $key ? 'bg-indigo-600 text-white shadow' : 'border border-slate-200 bg-white text-slate-700 hover:border-indigo-400 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200' }}">{{ $label }}</a>
            @endforeach
        </nav>

        <form method="GET" action="{{ route('mutual-funds.signals') }}" class="glass-card space-y-4 rounded-2xl p-5" aria-label="Signal filters">
            <input type="hidden" name="view" value="{{ $view }}">
            <input type="hidden" name="side" value="{{ $side }}">
            <p class="text-sm text-slate-600 dark:text-slate-300">{{ $explanations[$view] }}</p>

            @if($advanced && in_array($view, ['basket', 'sectors'], true))
                <fieldset>
                    <legend class="{{ $labelClass }}">Fund houses ({{ $view === 'sectors' ? 'optional, ' : '' }}up to {{ \App\Services\FundFlows\FundFlowSignals::MAX_BASKET_HOUSES }})</legend>
                    <div class="mt-1 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-5">
                        @for($slot = 0; $slot < \App\Services\FundFlows\FundFlowSignals::MAX_BASKET_HOUSES; $slot++)
                            <select name="amcs[]" aria-label="Fund house {{ $slot + 1 }}" class="{{ $fieldClass }}">
                                <option value="">— Fund house {{ $slot + 1 }} —</option>
                                @foreach($amcs as $amc)
                                    <option value="{{ $amc }}" @selected(($selectedAmcs[$slot] ?? null) === $amc)>{{ $amc }}</option>
                                @endforeach
                            </select>
                        @endfor
                    </div>
                </fieldset>
            @endif

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <label class="space-y-1">
                    <span class="{{ $labelClass }}">Scheme category</span>
                    <select name="category" class="{{ $fieldClass }}">
                        <option value="ALL">All active categories</option>
                        @foreach($categories as $option)
                            <option value="{{ $option }}" @selected($category === $option)>{{ $option }}</option>
                        @endforeach
                    </select>
                </label>
                @if(in_array($view, ['unusual', 'entries'], true))
                    <label class="space-y-1">
                        <span class="{{ $labelClass }}">Month</span>
                        <select name="month" class="{{ $fieldClass }}">
                            @foreach($months as $option)
                                <option value="{{ $option['date'] }}" @selected($month['date'] === $option['date'])>{{ $option['label'] }} vs month before</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if(in_array($view, ['basket', 'breadth', 'sectors'], true))
                    <label class="space-y-1">
                        <span class="{{ $labelClass }}">Look back</span>
                        <select name="periods" class="{{ $fieldClass }}">
                            @for($option = 1; $option <= $maxPeriods; $option++)
                                <option value="{{ $option }}" @selected($periods === $option)>{{ $option === 1 ? 'Latest month' : "Last {$option} months" }}</option>
                            @endfor
                        </select>
                    </label>
                @endif
                <div class="flex flex-col justify-end gap-1.5 text-xs text-slate-700 dark:text-slate-300">
                    @unless($advanced)
                        <span class="text-slate-500 dark:text-slate-400">🔒 Index funds, IPO allotments and fund-house choice: {{ config('plans.plans.ELITE.name') }} plan</span>
                    @else
                    <label class="flex items-center gap-2"><input type="checkbox" name="passive" value="1" @checked($includePassive) class="rounded"> Include index funds &amp; ETFs</label>
                    @if(in_array($view, ['unusual', 'entries', 'breadth'], true))
                        <label class="flex items-center gap-2"><input type="checkbox" name="listings" value="1" @checked($includeListings) class="rounded"> Include IPO allotments</label>
                    @endif
                    @endunless
                </div>
                <div class="flex items-end">
                    <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-bold text-white shadow hover:bg-indigo-500">Show signals</button>
                </div>
            </div>
            @error('amcs')<p class="text-xs font-semibold text-rose-600">{{ $message }}</p>@enderror
        </form>

        <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Direction">
            @foreach($sides as $key => $label)
                <a href="{{ route('mutual-funds.signals', array_filter($filterBase + ['side' => $key])) }}"
                   @if($side === $key) aria-current="true" @endif
                   class="rounded-full px-3 py-1 text-xs font-bold {{ $side === $key ? ($loop->first ? 'bg-emerald-600 text-white' : 'bg-rose-600 text-white') : 'border border-slate-300 text-slate-600 hover:border-slate-500 dark:border-slate-700 dark:text-slate-300' }}">{{ $label }}</a>
            @endforeach
            <span class="text-xs text-slate-500 dark:text-slate-400">{{ number_format(count($rows)) }} {{ \Illuminate\Support\Str::plural($view === 'sectors' ? 'sector' : 'stock', count($rows)) }}</span>
        </div>

        @if($view === 'basket' && $selectedAmcs === [])
            <div class="glass-card rounded-2xl p-6 text-sm text-slate-600 dark:text-slate-300">
                Choose fund houses above to see where they agree.
                @if($suggestedBasket !== [])
                    <a href="{{ route('mutual-funds.signals', ['view' => 'basket', 'amcs' => $suggestedBasket, 'category' => $categories->contains('Small Cap') ? 'Small Cap' : 'ALL']) }}" class="ml-1 font-bold text-indigo-700 hover:underline dark:text-indigo-300">
                        Try {{ collect($suggestedBasket)->map($shortHouse)->join(', ', ' and ') }}{{ $categories->contains('Small Cap') ? ' in small caps' : '' }} →
                    </a>
                @endif
            </div>
        @elseif($view === 'sectors')
            @if($rows === [])
                <div class="glass-card rounded-2xl p-6 text-sm text-slate-600 dark:text-slate-300">No fund activity matches these filters.</div>
            @else
                @include('mutual_funds._signals_sectors')
            @endif
        @elseif($rows === [])
            <div class="glass-card rounded-2xl p-6 text-sm text-slate-600 dark:text-slate-300">No stocks match these filters.</div>
        @else
            <x-ui.data-table :label="$views[$view]" :caption="$views[$view].' – '.$sides[$side]" :export-name="'fund-flow-'.$view.'-'.$side">
                <thead>
                    <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
                        <th class="min-w-56 px-4 py-3">Stock</th>
                        @if($view === 'basket')
                            <th class="px-4 py-3 text-center">Agreement</th>
                            @foreach($result['houses'] as $house)
                                <th class="px-3 py-3 text-center">{{ $shortHouse($house) }}</th>
                            @endforeach
                            <th class="px-4 py-3 text-right">Basket flow</th>
                            <th class="px-4 py-3 text-center">Other fund houses</th>
                        @elseif($view === 'unusual')
                            <th class="px-4 py-3 text-center">Bought / sold</th>
                            <th class="px-4 py-3 text-center">Usually</th>
                            <th class="px-4 py-3 text-right">Fund shares held</th>
                            <th class="px-4 py-3 text-right">Net flow</th>
                            <th class="min-w-72 px-4 py-3">Why it stands out</th>
                        @elseif($view === 'entries')
                            <th class="px-4 py-3 text-center">Schemes</th>
                            <th class="px-4 py-3 text-center">Fund houses</th>
                            <th class="min-w-72 px-4 py-3">Who</th>
                            <th class="px-4 py-3 text-right">Value</th>
                            <th class="px-4 py-3 text-center">Holders now</th>
                        @elseif($view === 'streaks')
                            <th class="px-4 py-3 text-center">Months in a row</th>
                            <th class="px-4 py-3 text-right">Fund shares held</th>
                            <th class="px-4 py-3 text-center">Latest bought / sold</th>
                            <th class="px-4 py-3 text-right">Latest net flow</th>
                            <th class="px-4 py-3 text-center">Holders</th>
                        @else
                            <th class="px-4 py-3 text-center">Holders {{ $result['from'] }}</th>
                            <th class="px-4 py-3 text-center">Holders {{ $result['to'] }}</th>
                            <th class="px-4 py-3 text-center">Change</th>
                            <th class="px-4 py-3 text-right">Held by funds</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                    @foreach($rows as $row)
                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                            <td class="px-4 py-3" data-label="Stock">
                                @if($row['symbol'])
                                    <a href="{{ route('insights.stock', $row['symbol']) }}" class="font-bold text-slate-900 underline decoration-dotted decoration-slate-400 underline-offset-4 hover:text-indigo-700 dark:text-white dark:hover:text-indigo-300" title="Open the 360° report">{{ $row['stock_name'] }}</a>
                                    <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                                        <span class="font-mono font-bold">{{ $row['symbol'] }}</span>
                                        <x-ui.sector-pill :label="$row['sector']" />
                                        <a href="{{ route('mutual-funds.index', ['stock' => $row['symbol'], 'market_category' => 'ALL']) }}" class="font-semibold text-indigo-700 hover:underline dark:text-indigo-300">MF trend</a>
                                    </div>
                                @else
                                    <span class="font-bold text-slate-900 dark:text-white">{{ $row['stock_name'] }}</span>
                                @endif
                                @if($row['is_listing'] ?? false)
                                    <span class="mt-1 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">IPO / new listing</span>
                                @endif
                            </td>

                            @if($view === 'basket')
                                <td class="px-4 py-3 text-center" data-label="Agreement">
                                    <button type="button" {!! $schemes($row, $side === 'selling' ? 'sold' : 'bought', $windowFrom, $latestDate, $result['houses']) !!} class="{{ $countButton }}">
                                        <span class="font-mono text-sm font-extrabold {{ $side === 'selling' ? 'text-rose-700 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400' }}">{{ $side === 'selling' ? $row['selling'] : $row['buying'] }} of {{ count($result['houses']) }}</span>
                                        <span class="block text-[11px] text-slate-500">{{ $side === 'selling' ? 'selling' : 'buying' }}</span>
                                    </button>
                                </td>
                                @foreach($result['houses'] as $house)
                                    @php($stance = $row['houses'][$house] ?? null)
                                    <td class="px-3 py-3 text-center" data-label="{{ $shortHouse($house) }}">
                                        @if($stance)
                                            <button type="button" {!! $schemes($row, 'all', $windowFrom, $latestDate, [$house]) !!} class="inline-flex flex-col rounded-lg px-2 py-1 text-[11px] font-bold transition hover:ring-2 hover:ring-indigo-400 {{ $stanceClasses[$stance['label']] }}">
                                                {{ $stance['label'] }}
                                                @if(in_array($stance['label'], ['Buying', 'Selling', 'Holding'], true))<span class="font-mono font-semibold opacity-80">{{ $percent($stance['change_pct']) }}</span>@endif
                                            </button>
                                        @else
                                            <span class="text-xs text-slate-400" title="Not held">—</span>
                                        @endif
                                    </td>
                                @endforeach
                                <td class="px-4 py-3 text-right font-mono text-xs font-bold {{ $tone($row['flow_value_cr']) }}" data-label="Basket flow">{{ $crore($row['flow_value_cr']) }}</td>
                                <td class="px-4 py-3 text-center text-xs" data-label="Other fund houses">
                                    <button type="button" {!! $schemes($row, 'bought', $windowFrom, $latestDate, $result['houses'], true) !!} class="{{ $countButton }} text-emerald-700 dark:text-emerald-400">{{ $row['industry']['buyers'] }} buying</button> ·
                                    <button type="button" {!! $schemes($row, 'sold', $windowFrom, $latestDate, $result['houses'], true) !!} class="{{ $countButton }} text-rose-700 dark:text-rose-400">{{ $row['industry']['sellers'] }} selling</button>
                                    @if($row['divergent'])
                                        <div class="mt-1 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">Against the crowd</div>
                                    @endif
                                </td>
                            @elseif($view === 'unusual')
                                <td class="px-4 py-3 text-center font-mono text-xs" data-label="Bought / sold">
                                    <button type="button" {!! $schemes($row, 'bought', $monthDate, $monthDate) !!} class="{{ $countButton }} font-bold text-emerald-700 dark:text-emerald-400">{{ $row['buyers'] }}</button> /
                                    <button type="button" {!! $schemes($row, 'sold', $monthDate, $monthDate) !!} class="{{ $countButton }} font-bold text-rose-700 dark:text-rose-400">{{ $row['sellers'] }}</button>
                                    @if($row['opened'] || $row['exited'])<div class="text-[10px] text-slate-500">{{ $row['opened'] }} new · {{ $row['exited'] }} exited</div>@endif
                                </td>
                                <td class="px-4 py-3 text-center font-mono text-xs text-slate-600 dark:text-slate-300" data-label="Usually">{{ $row['usual'] === null ? '—' : number_format($row['usual'], 1).' / month' }}</td>
                                <td class="px-4 py-3 text-right font-mono text-xs font-bold {{ $tone((float) $row['change_pct']) }}" data-label="Fund shares held">{{ $percent($row['change_pct']) }}</td>
                                <td class="px-4 py-3 text-right font-mono text-xs font-bold {{ $tone($row['flow_value_cr']) }}" data-label="Net flow">{{ $crore($row['flow_value_cr']) }}</td>
                                <td class="px-4 py-3 text-xs text-slate-700 dark:text-slate-300" data-label="Why it stands out">{{ ucfirst(implode('; ', $row['reasons'])) }}.</td>
                            @elseif($view === 'entries')
                                <td class="px-4 py-3 text-center font-mono text-sm font-extrabold" data-label="Schemes"><button type="button" {!! $schemes($row, $side === 'exit' ? 'exited' : 'new', $monthDate, $monthDate) !!} class="{{ $countButton }}">{{ $row['schemes'] }}</button></td>
                                <td class="px-4 py-3 text-center font-mono text-sm font-extrabold" data-label="Fund houses"><button type="button" {!! $schemes($row, $side === 'exit' ? 'exited' : 'new', $monthDate, $monthDate) !!} class="{{ $countButton }}">{{ count($row['houses']) }}</button></td>
                                <td class="px-4 py-3 text-xs text-slate-600 dark:text-slate-300" data-label="Who">{{ collect($row['houses'])->take(6)->map($shortHouse)->join(', ') }}@if(count($row['houses']) > 6) and {{ count($row['houses']) - 6 }} more @endif</td>
                                <td class="px-4 py-3 text-right font-mono text-xs font-bold {{ $tone($row['flow_value_cr']) }}" data-label="Value">{{ $crore($row['flow_value_cr']) }}</td>
                                <td class="px-4 py-3 text-center font-mono text-xs" data-label="Holders now"><button type="button" {!! $schemes($row, 'holders', $monthDate, $monthDate) !!} class="{{ $countButton }}">{{ $row['holders_now'] }}</button></td>
                            @elseif($view === 'streaks')
                                <td class="px-4 py-3 text-center font-mono text-sm font-extrabold" data-label="Months in a row"><button type="button" {!! $schemes($row, 'all', $monthList[$row['streak'] - 1]['date'] ?? $latestDate, $latestDate) !!} class="{{ $countButton }}">{{ $row['streak'] }} of {{ $result['months'] }}</button></td>
                                <td class="px-4 py-3 text-right font-mono text-xs font-bold {{ $tone($row['cumulative_pct']) }}" data-label="Fund shares held">{{ $percent($row['cumulative_pct']) }}</td>
                                <td class="px-4 py-3 text-center font-mono text-xs" data-label="Latest bought / sold">
                                    <button type="button" {!! $schemes($row, 'bought', $latestDate, $latestDate) !!} class="{{ $countButton }} font-bold text-emerald-700 dark:text-emerald-400">{{ $row['buyers'] }}</button> /
                                    <button type="button" {!! $schemes($row, 'sold', $latestDate, $latestDate) !!} class="{{ $countButton }} font-bold text-rose-700 dark:text-rose-400">{{ $row['sellers'] }}</button>
                                </td>
                                <td class="px-4 py-3 text-right font-mono text-xs font-bold {{ $tone($row['flow_value_cr']) }}" data-label="Latest net flow">{{ $crore($row['flow_value_cr']) }}</td>
                                <td class="px-4 py-3 text-center font-mono text-xs" data-label="Holders"><button type="button" {!! $schemes($row, 'holders', $latestDate, $latestDate) !!} class="{{ $countButton }}">{{ $row['holders_now'] }}</button></td>
                            @else
                                <td class="px-4 py-3 text-center font-mono text-xs" data-label="Holders {{ $result['from'] }}"><button type="button" {!! $schemes($row, 'held_before', $windowFrom, $latestDate) !!} class="{{ $countButton }}">{{ $row['holders_then'] }}</button></td>
                                <td class="px-4 py-3 text-center font-mono text-xs font-bold" data-label="Holders {{ $result['to'] }}"><button type="button" {!! $schemes($row, 'holders', $windowFrom, $latestDate) !!} class="{{ $countButton }}">{{ $row['holders_now'] }}</button></td>
                                <td class="px-4 py-3 text-center font-mono text-xs font-bold {{ $tone((float) $row['change']) }}" data-label="Change"><button type="button" {!! $schemes($row, $row['change'] > 0 ? 'joined' : 'left', $windowFrom, $latestDate) !!} class="{{ $countButton }}">{{ $row['change'] > 0 ? '+' : '' }}{{ $row['change'] }}</button> @if($row['change_pct'] !== null)<span class="font-normal opacity-75">({{ $percent($row['change_pct']) }})</span>@endif</td>
                                <td class="px-4 py-3 text-right font-mono text-xs" data-label="Held by funds">₹{{ number_format($row['held_value_cr'], 0) }} cr</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.data-table>
        @endif

        <p class="text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
            <strong>How to read this:</strong> a scheme counts as buying when its shares in a stock rose by at least {{ rtrim(rtrim(number_format(\App\Services\FundFlows\FundFlowBuilder::HOLD_THRESHOLD_PCT, 1), '0'), '.') }}% and selling when they fell by as much; smaller changes count as holding.
            Rupee flows use the month-end price, so they are approximate. Holdings are published monthly with a delay, so these signals describe last month's decisions.
            For information only. This is not investment advice.
        </p>
    @endif
</div>

<x-ui.modal id="fund-flow-schemes" title="Schemes behind this number" size="max-w-4xl">
    <div id="ffs-header" class="mb-3"></div>
    <div id="ffs-filters" class="mb-3 flex flex-wrap gap-1.5" role="group" aria-label="Show schemes that"></div>
    <div id="ffs-status" aria-live="polite">
        <x-ui.skeleton-loader :lines="4" label="Loading schemes" />
    </div>
    <div id="ffs-content" class="hidden"></div>
    <p class="mt-4 border-t border-slate-200 pt-3 text-[11px] leading-relaxed text-slate-500 dark:border-slate-800 dark:text-slate-400">
        Shares are adjusted for bonus issues and splits. <em>Value</em> is the approximate rupee amount bought (+) or sold (−) at month-end prices.
    </p>
</x-ui.modal>
@endsection

@push('scripts')
<script>
(() => {
    const endpoint = @json(route('mutual-funds.signals.schemes'));
    const includePassive = @json($includePassive);
    const header = document.getElementById('ffs-header');
    const filters = document.getElementById('ffs-filters');
    const status = document.getElementById('ffs-status');
    const content = document.getElementById('ffs-content');
    if (!header) { return; }

    // Which schemes each filter keeps. The page's counts use exactly these rules.
    const groups = {
        all: ['Everything', () => true],
        bought: ['Bought', (s) => s.stance === 'New' || s.stance === 'Buying'],
        sold: ['Sold', (s) => s.stance === 'Selling' || s.stance === 'Exited'],
        new: ['Opened a new position', (s) => s.stance === 'New'],
        exited: ['Sold out completely', (s) => s.stance === 'Exited'],
        holders: ['Hold it now', (s) => s.end_shares > 0],
        held_before: ['Held it at the start', (s) => s.start_shares > 0],
    };
    const aliases = { joined: 'new', left: 'exited' };
    const stanceClasses = {
        New: 'bg-emerald-600 text-white',
        Buying: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
        Holding: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
        Selling: 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
        Exited: 'bg-rose-600 text-white',
    };

    let data = null;
    let active = 'all';
    let controller = null;

    const el = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    };
    const shares = (value) => Number(value).toLocaleString('en-IN');
    const crore = (value) => `${value > 0 ? '+' : (value < 0 ? '−' : '')}₹${Math.abs(value).toLocaleString('en-IN', { maximumFractionDigits: Math.abs(value) >= 100 ? 0 : 1 })} cr`;
    const tone = (value) => value > 0 ? 'text-emerald-700 dark:text-emerald-400' : (value < 0 ? 'text-rose-700 dark:text-rose-400' : 'text-slate-500');

    const showMessage = (text, isError = false) => {
        content.classList.add('hidden');
        status.classList.remove('hidden');
        status.replaceChildren(el('p', `rounded-xl p-3 text-sm ${isError ? 'bg-rose-500/10 text-rose-800 dark:text-rose-300' : 'text-slate-600 dark:text-slate-300'}`, text));
    };

    const renderFilters = () => {
        filters.replaceChildren();
        Object.entries(groups).forEach(([key, [label, keep]]) => {
            const count = data.schemes.filter(keep).length;
            if (count === 0 && key !== active) { return; }
            const button = el('button', `rounded-full border px-3 py-1 text-xs font-bold transition ${key === active ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300 text-slate-700 hover:border-indigo-500 dark:border-slate-700 dark:text-slate-200'}`, `${label} (${count})`);
            button.type = 'button';
            button.setAttribute('aria-pressed', key === active ? 'true' : 'false');
            button.addEventListener('click', () => { active = key; renderFilters(); renderTable(); });
            filters.append(button);
        });
    };

    const renderTable = () => {
        const rows = data.schemes.filter(groups[active][1]);
        content.replaceChildren();
        if (rows.length === 0) {
            content.append(el('p', 'rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-500 dark:border-slate-700', 'No schemes in this group.'));
        } else {
            const wrap = el('div', 'max-h-[60vh] overflow-auto rounded-xl border border-slate-200 dark:border-slate-800');
            const table = el('table', 'w-full min-w-[40rem] text-left text-xs');
            const head = el('tr', 'sticky top-0 bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:bg-slate-900 dark:text-slate-400');
            ['Scheme', 'What it did', 'Shares', 'Portfolio weight', 'Value'].forEach((title, index) => head.append(el('th', `px-3 py-2 ${index > 1 ? 'text-right' : ''}`, title)));
            const thead = el('thead');
            thead.append(head);
            const body = el('tbody', 'divide-y divide-slate-100 dark:divide-slate-800');
            rows.forEach((scheme) => {
                const row = el('tr', 'hover:bg-slate-50 dark:hover:bg-slate-800/40');
                const name = el('td', 'px-3 py-2');
                name.append(el('div', 'font-semibold text-slate-800 dark:text-slate-100', scheme.scheme), el('div', 'text-[10px] text-slate-500 dark:text-slate-400', [scheme.amc, scheme.category].filter(Boolean).join(' · ')));
                const did = el('td', 'px-3 py-2');
                const badge = el('span', `inline-block rounded-md px-2 py-0.5 text-[11px] font-bold ${stanceClasses[scheme.stance] ?? ''}`, scheme.stance);
                did.append(badge);
                if (scheme.change_pct !== null && scheme.stance !== 'Exited') {
                    did.append(el('span', `ml-1.5 font-mono text-[11px] font-bold ${tone(scheme.change_pct)}`, `${scheme.change_pct > 0 ? '+' : ''}${scheme.change_pct}%`));
                }
                row.append(
                    name,
                    did,
                    el('td', 'whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums text-slate-700 dark:text-slate-300', `${shares(scheme.start_shares)} → ${shares(scheme.end_shares)}`),
                    el('td', 'whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums text-slate-700 dark:text-slate-300', `${scheme.start_weight.toFixed(2)}% → ${scheme.end_weight.toFixed(2)}%`),
                    el('td', `whitespace-nowrap px-3 py-2 text-right font-mono font-bold tabular-nums ${tone(scheme.flow_value_cr)}`, crore(scheme.flow_value_cr)),
                );
                body.append(row);
            });
            table.append(thead, body);
            wrap.append(table);
            content.append(wrap);
        }
        status.classList.add('hidden');
        content.classList.remove('hidden');
    };

    const load = async (trigger) => {
        controller?.abort();
        controller = new AbortController();
        const params = new URLSearchParams({ stock_key: trigger.dataset.stockKey, from: trigger.dataset.from, to: trigger.dataset.to, category: trigger.dataset.category || 'ALL' });
        if (includePassive) { params.set('passive', '1'); }
        JSON.parse(trigger.dataset.amcs || '[]').forEach((amc) => params.append('amcs[]', amc));
        if (trigger.dataset.excludeAmcs) { params.set('exclude_amcs', '1'); }

        try {
            const response = await fetch(`${endpoint}?${params}`, { headers: { Accept: 'application/json' }, signal: controller.signal });
            const payload = await response.json();
            if (!response.ok || !payload.success) { throw new Error(payload.message ?? 'Request failed'); }
            data = payload.data;
            const houses = JSON.parse(trigger.dataset.amcs || '[]');
            const scope = houses.length === 0 ? 'All fund houses' : (trigger.dataset.excludeAmcs ? 'Every fund house outside your basket' : houses.join(', '));
            header.replaceChildren(
                el('h3', 'text-lg font-extrabold text-slate-900 dark:text-white', data.stock.name || trigger.dataset.stockName),
                el('p', 'mt-1 text-xs text-slate-500 dark:text-slate-400', `${data.period.from} → ${data.period.to} · ${scope}${trigger.dataset.category && trigger.dataset.category !== 'ALL' ? ` · ${trigger.dataset.category}` : ''}${data.stock.symbol ? ` · ${data.stock.symbol}` : ''}`),
            );
            renderFilters();
            renderTable();
        } catch (error) {
            if (error.name !== 'AbortError') { showMessage('Could not load the schemes. Please try again.', true); }
        }
    };

    document.addEventListener('click', (event) => {
        const trigger = event.target instanceof Element ? event.target.closest('[data-schemes]') : null;
        if (!trigger) { return; }
        const show = trigger.dataset.show || 'all';
        active = groups[aliases[show] ?? show] ? (aliases[show] ?? show) : 'all';
        data = null;
        header.replaceChildren(el('h3', 'text-lg font-extrabold text-slate-900 dark:text-white', trigger.dataset.stockName));
        filters.replaceChildren();
        showMessage('Loading schemes…');
        window.openUiModal('fund-flow-schemes', trigger);
        load(trigger);
    });
})();
</script>
@endpush
