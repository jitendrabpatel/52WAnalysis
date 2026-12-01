@extends('layouts.app')

@section('title', 'Mutual Fund Trends - InvestingIQ')

@section('content')
<div class="space-y-6">
    <div class="glass-panel p-6 rounded-3xl bg-gradient-to-r from-emerald-50/80 via-white to-white dark:from-emerald-950/30 dark:via-slate-900 dark:to-slate-900 border border-emerald-200 dark:border-emerald-500/30">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div>
                <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-emerald-500/10 border border-emerald-500/20 text-emerald-700 dark:text-emerald-400 text-xs font-bold uppercase tracking-wider mb-2">
                    <span>📈</span> Mutual Fund Activity
                </div>
                <h1 class="text-2xl font-black text-slate-900 dark:text-white tracking-tight">Scheme Buying &amp; Selling Trends</h1>
                <p class="text-sm text-slate-600 dark:text-slate-400 mt-1">
                    Compare month-to-month portfolio weight changes across mutual-fund schemes. Positive values indicate increased holdings; negative values indicate reduced holdings.
                </p>
            </div>
            @if($months->isNotEmpty())
                <div class="flex shrink-0 flex-col gap-2">
                <div class="px-4 py-3 rounded-2xl bg-white/80 dark:bg-slate-900/70 border border-slate-200 dark:border-slate-700">
                    <div class="text-[11px] uppercase font-bold tracking-wider text-slate-500 dark:text-slate-400">Latest holdings</div>
                    <div class="mt-1 text-lg font-extrabold text-slate-900 dark:text-white">{{ $months->first()->month_label }}</div>
                </div>
                <a href="{{ route('mutual-funds.signals') }}" class="rounded-2xl bg-indigo-600 px-4 py-3 text-center text-sm font-bold text-white shadow hover:bg-indigo-500">🧭 Fund Flow Tracker →</a>
                </div>
            @endif
        </div>
    </div>

    @if($schemeCode !== null)
        <div class="flex flex-col gap-3 rounded-2xl border border-emerald-200 bg-emerald-50/80 px-4 py-3 dark:border-emerald-500/30 dark:bg-emerald-950/30 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-sm text-emerald-900 dark:text-emerald-200">
                Showing trends for <strong>{{ $matrix['scheme_name'] ?? 'scheme code '.$schemeCode }}</strong>
            </p>
            <a href="{{ route('mutual-funds.index') }}" class="text-sm font-semibold text-emerald-800 underline underline-offset-2 dark:text-emerald-300">Clear scheme filter</a>
        </div>
    @endif

    <div class="grid grid-cols-2 lg:grid-cols-3 gap-4">
        <x-ui.kpi-card
            label="Schemes"
            :value="number_format($matrix['scheme_count'])"
            :description="$category === 'ALL' ? 'All imported categories' : $category"
        />
        <x-ui.kpi-card
            label="Stocks in results"
            :value="number_format($matrix['total_stock_count'])"
            :description="'Across '.count($matrix['transitions']).' monthly transitions'"
        />
        <div class="glass-card p-4 rounded-2xl col-span-2 lg:col-span-1">
            <div class="text-xs uppercase font-bold tracking-wider text-slate-500 dark:text-slate-400">How to read</div>
            <div class="mt-2 text-sm font-semibold text-slate-700 dark:text-slate-200">Cell = average change in fund portfolio weight</div>
            <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">Hover a value for scheme buy/sell counts and net change.</div>
        </div>
    </div>

    @if($focusStock)
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-indigo-500/30 bg-indigo-500/10 px-4 py-3 text-sm text-indigo-900 dark:text-indigo-200" role="note">
            <span>Showing mutual fund activity for <strong>{{ $focusStock->company_name ?: $focusStock->symbol }}</strong> ({{ $focusStock->symbol }}) only.</span>
            <span class="flex gap-3 text-xs font-bold">
                <a href="{{ route('insights.stock', $focusStock->symbol) }}" class="underline">← Back to its 360° report</a>
                <a href="{{ route('mutual-funds.index', ['market_category' => 'ALL']) }}" class="underline">Show all stocks</a>
            </span>
        </div>
    @elseif($stockRequested)
        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-sm text-amber-900 dark:text-amber-200" role="note">
            We could not find a stock with the symbol <strong>{{ $stockRequested }}</strong>, so all stocks are shown.
        </div>
    @endif

    <x-ui.filter-drawer id="mutual-fund-filters" label="Mutual-fund trend filters" class="glass-panel rounded-2xl">
    <form method="GET" action="{{ route('mutual-funds.index') }}" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 2xl:grid-cols-6 gap-3 items-end p-4">
        @if($focusStock)
            <input type="hidden" name="stock" value="{{ $focusStock->symbol }}">
        @endif
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Category
            <select name="category" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                <option value="ALL" {{ $category === 'ALL' ? 'selected' : '' }}>All categories</option>
                @foreach($categories as $availableCategory)
                    <option value="{{ $availableCategory }}" {{ $category === $availableCategory ? 'selected' : '' }}>{{ $availableCategory }}</option>
                @endforeach
            </select>
        </label>
        @if($fullAccess)
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            AMC
            <select name="amc" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                <option value="">All AMCs</option>
                @foreach($amcs as $availableAmc)
                    <option value="{{ $availableAmc }}" {{ $amc === $availableAmc ? 'selected' : '' }}>{{ $availableAmc }}</option>
                @endforeach
            </select>
        </label>
        @endif
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Stock market category
            <select name="market_category" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                @foreach($marketCategories as $key => $label)
                    <option value="{{ $key }}" {{ $marketCategory === $key ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Sector
            <select name="sector" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                <option value="">All sectors</option>
                @foreach($sectors as $availableSector)
                    <option value="{{ $availableSector }}" {{ $sector === $availableSector ? 'selected' : '' }}>{{ $availableSector }}</option>
                @endforeach
            </select>
        </label>
        @if($fullAccess)
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Min market cap (₹ Cr)
            <input type="number" min="0" step="0.01" name="market_cap_min" value="{{ $marketCapMin }}" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
        </label>
        @endif
        @if($fullAccess)
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Max market cap (₹ Cr)
            <input type="number" min="0" step="0.01" name="market_cap_max" value="{{ $marketCapMax }}" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
        </label>
        @endif
        @if($fullAccess)
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Min 1M holding change (%)
            <input type="number" min="-100" max="100" step="0.01" name="holding_change_min" value="{{ $holdingChangeMin }}" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
        </label>
        @endif
        @if($fullAccess)
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Max 1M holding change (%)
            <input type="number" min="-100" max="100" step="0.01" name="holding_change_max" value="{{ $holdingChangeMax }}" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
        </label>
        @endif
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Total periods
            <select id="total-periods" name="total_periods" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                @for($period = 1; $period <= $maxPeriods; $period++)
                    <option value="{{ $period }}" {{ $totalPeriods === $period ? 'selected' : '' }}>{{ $period }}</option>
                @endfor
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Target count
            <select id="target-count" name="target_count" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                @for($count = 1; $count <= $maxPeriods; $count++)
                    <option value="{{ $count }}" {{ $targetCount === $count ? 'selected' : '' }}>{{ $count }}</option>
                @endfor
            </select>
        </label>
        @if($fullAccess)
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Pattern filter
            <select name="smart_filter" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                <option value="" {{ $smartFilter === '' ? 'selected' : '' }}>All stocks</option>
                <option value="positive" {{ $smartFilter === 'positive' ? 'selected' : '' }}>Buying in target periods</option>
                <option value="negative" {{ $smartFilter === 'negative' ? 'selected' : '' }}>Selling in target periods</option>
            </select>
        </label>
        @endif
        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
            Search stock
            <input type="search" name="search" value="{{ $search }}" data-instrument-suggestions="stock" placeholder="Symbol or company name..." class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white placeholder-slate-400">
        </label>
        @unless($fullAccess)
            <p class="text-xs text-slate-600 dark:text-slate-300 sm:col-span-2 xl:col-span-4 2xl:col-span-6">
                🔒 Your plan shows the last {{ $maxPeriods }} months. <a href="{{ route('pricing.index', ['required_tier' => 'PRO']) }}" class="font-bold text-indigo-700 underline dark:text-indigo-300">{{ config('plans.plans.PRO.name') }}</a> adds 12 months of history and fund-house, scheme, market-cap, holding-change and buying/selling filters.
            </p>
        @endunless
        <div class="flex gap-2">
            <button type="submit" class="flex-1 px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-sm font-bold">Apply</button>
            <a href="{{ route('mutual-funds.index') }}" class="px-4 py-2 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 text-sm font-semibold">Reset</a>
        </div>
        @if($schemeCode !== null)
            <input type="hidden" name="scheme_code" value="{{ $schemeCode }}">
        @endif
        @error('target_count')
            <p class="text-xs text-rose-600 sm:col-span-2 xl:col-span-4 2xl:col-span-6">{{ $message }}</p>
        @enderror
        @foreach(['category', 'amc', 'sector', 'market_cap_min', 'market_cap_max', 'holding_change_min', 'holding_change_max'] as $filterError)
            @error($filterError)
                <p class="text-xs text-rose-600 sm:col-span-2 xl:col-span-4 2xl:col-span-6">{{ $message }}</p>
            @enderror
        @endforeach
    </form>
    </x-ui.filter-drawer>

    <div class="glass-panel rounded-2xl overflow-hidden shadow-xl">
        @if($months->count() < 2)
            <div class="p-8 text-center">
                <h2 class="text-lg font-bold text-slate-900 dark:text-white">Monthly holdings are not imported yet</h2>
                <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">Import the monthly CSV exports generated by MF2 to build the trend matrix.</p>
                <code class="inline-block mt-3 px-3 py-2 rounded-lg bg-slate-100 dark:bg-slate-800 text-xs text-slate-700 dark:text-slate-300">php artisan mutual-funds:import "E:\Projects\MF2\storage\monthly_exports"</code>
            </div>
        @elseif($matrix['stocks'] === [])
            <div class="p-8 text-center text-sm text-slate-500 dark:text-slate-400">No stock trends matched these filters.</div>
        @else
            @php
                $accumulationLabels = $matrix['transitions'];
                $accumulationBuying = [];
                $accumulationSelling = [];
                foreach ($matrix['transitions'] as $transitionLabel) {
                    $netValues = array_map(fn (array $row) => $row['net_values'][$transitionLabel] ?? 0, $matrix['stocks']);
                    $accumulationBuying[] = count(array_filter($netValues, fn ($value) => $value > 0));
                    $accumulationSelling[] = count(array_filter($netValues, fn ($value) => $value < 0));
                }
            @endphp
            <div class="border-b border-slate-200 p-4 dark:border-slate-800">
                <x-ui.chart-container
                    title="Accumulation vs reduction"
                    description="Stocks with net buying or net selling by mutual funds in each month-over-month transition."
                    label="Bar chart of stocks accumulated versus reduced per transition"
                    :chart="['type' => 'bar', 'data' => ['labels' => $accumulationLabels, 'datasets' => [['label' => 'Accumulated', 'data' => $accumulationBuying, 'backgroundColor' => '#10b981'], ['label' => 'Reduced', 'data' => $accumulationSelling, 'backgroundColor' => '#e11d48']]]]"
                />
            </div>
            <x-ui.data-table
                label="Mutual-fund holding trends"
                caption="Monthly changes in mutual-fund stock holdings"
                export-name="mutual-fund-holding-trends"
            >
                    <thead>
                        <tr class="bg-slate-50 dark:bg-slate-900/90 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:text-slate-400 border-b border-slate-200 dark:border-slate-800">
                            <th class="py-3 px-4 min-w-56">Stock</th>
                            @foreach($matrix['transitions'] as $transition)
                                <th class="py-3 px-4 text-center min-w-40">{{ $transition }}</th>
                            @endforeach
                            <th class="py-3 px-4 text-center min-w-28">Patterns</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                        @foreach($matrix['stocks'] as $stockRow)
                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                <td class="py-3 px-4" data-label="Stock">
                                    <button type="button" data-stock-activity data-stock-id="{{ $stockRow['stock_id'] }}" data-stock-name="{{ $stockRow['stock_name'] }}"
                                            aria-haspopup="dialog" aria-controls="mf-stock-activity"
                                            title="See which fund houses are buying or selling {{ $stockRow['stock_name'] }}"
                                            class="text-left font-bold text-slate-900 underline decoration-dotted decoration-slate-400 underline-offset-4 transition hover:text-emerald-700 hover:decoration-emerald-600 dark:text-white dark:hover:text-emerald-300">{{ $stockRow['stock_name'] }}</button>
                                    <x-ui.stock-badge :label="$stockRow['market_category']" class="mt-1" />
                                    <x-ui.sector-pill :label="$stockRow['sector']" class="mt-1" />
                                    <x-index-membership-hint :indices="$stockRow['index_names'] ?? []" />
                                    <div class="text-[11px] text-slate-500 dark:text-slate-400">{{ $stockRow['active_periods'] }} active periods</div>
                                </td>
                                @foreach($matrix['transitions'] as $transition)
                                    @php
                                        $change = $stockRow['values'][$transition];
                                        $buyingFunds = $stockRow['buying_funds'][$transition] ?? 0;
                                        $sellingFunds = $stockRow['selling_funds'][$transition] ?? 0;
                                        $fundCount = $stockRow['fund_counts'][$transition] ?? 0;
                                        $netChange = $stockRow['net_values'][$transition] ?? 0;
                                    @endphp
                                    <td class="py-3 px-4 text-center" data-label="{{ $transition }}">
                                        @if($change === null)
                                            <span class="text-slate-400">—</span>
                                        @else
                                            <button type="button" data-stock-activity data-stock-id="{{ $stockRow['stock_id'] }}" data-stock-name="{{ $stockRow['stock_name'] }}" data-transition="{{ $transition }}"
                                                  aria-haspopup="dialog" aria-controls="mf-stock-activity"
                                                  title="Buying funds: {{ $buyingFunds }}; selling funds: {{ $sellingFunds }}; active funds: {{ $fundCount }}; net change: {{ number_format($netChange, 2) }} percentage points. Click to see which fund houses."
                                                  class="inline-flex cursor-pointer flex-col px-2.5 py-1 rounded-lg font-mono font-bold transition hover:ring-2 hover:ring-emerald-500/60 {{ $change > 0.005 ? 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300' : ($change < -0.005 ? 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300') }}">
                                                {{ $change > 0 ? '+' : '' }}{{ number_format($change, 2) }}%
                                                <small class="font-sans font-medium text-[10px] opacity-75">{{ $buyingFunds }} buy / {{ $sellingFunds }} sell</small>
                                            </button>
                                        @endif
                                    </td>
                                @endforeach
                                <td class="py-3 px-4 text-center" data-label="Patterns">
                                    <span class="text-xs font-bold text-sky-700 dark:text-sky-300">{{ $stockRow['positive_periods'] }} buying</span>
                                    <span class="block text-xs font-bold text-rose-700 dark:text-rose-300">{{ $stockRow['negative_periods'] }} selling</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
            </x-ui.data-table>
        @endif
    </div>
</div>

<x-ui.modal id="mf-stock-activity" title="Fund house activity" size="max-w-4xl">
    <div id="mf-activity-header" class="mb-4"></div>
    <div id="mf-activity-tabs" class="mb-4 flex flex-wrap gap-1.5" role="tablist" aria-label="Month-to-month period"></div>
    <div id="mf-activity-status" class="space-y-3" aria-live="polite">
        <x-ui.skeleton-loader :lines="4" label="Loading fund house activity" />
    </div>
    <div id="mf-activity-content" class="hidden space-y-5"></div>
    <p class="mt-5 border-t border-slate-200 pt-3 text-[11px] leading-relaxed text-slate-500 dark:border-slate-800 dark:text-slate-400">
        <strong>How to read this:</strong> a scheme counts as <em>buying</em> or <em>selling</em> by the change in the stock's weight in its portfolio between the two months,
        exactly like the table. A weight can fall simply because the stock's price lagged the rest of the portfolio, so <em>Units</em> shows the shares actually added or sold.
        Filters you applied on this page (category, fund house, scheme) are applied here too.
    </p>
</x-ui.modal>
@endsection

@push('scripts')
<script>
    // Arriving from a stock's 360 report: open that stock's fund-house breakdown straight away.
    @if($focusStock)
        window.addEventListener('load', () => document.querySelector('[data-stock-activity]')?.click());
    @endif
    document.getElementById('total-periods')?.addEventListener('change', function () {
        const targetCount = document.getElementById('target-count');
        if (Number(targetCount.value) > Number(this.value)) {
            targetCount.value = this.value;
        }
    });
</script>

<script>
(() => {
    const endpoint = @json(route('mutual-funds.stock-activity'));
    const transitionMonths = @json($matrix['transition_months'] ?? []);
    const pageFilters = { category: @json($category), amc: @json($amc), scheme_code: @json($schemeCode) };
    const header = document.getElementById('mf-activity-header');
    const tabs = document.getElementById('mf-activity-tabs');
    const status = document.getElementById('mf-activity-status');
    const content = document.getElementById('mf-activity-content');
    if (!header || !Object.keys(transitionMonths).length) { return; }

    let current = null;
    let controller = null;

    const el = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    };
    const number = (value, digits = 2) => Number(value).toLocaleString('en-IN', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    const signed = (value, digits = 2, suffix = '') => `${value > 0 ? '+' : ''}${number(value, digits)}${suffix}`;
    const tone = (value) => value > 0.005 ? 'text-emerald-700 dark:text-emerald-300' : (value < -0.005 ? 'text-rose-700 dark:text-rose-300' : 'text-slate-500 dark:text-slate-400');
    const units = (value) => `${value > 0 ? '+' : ''}${Number(value).toLocaleString('en-IN')}`;

    const stat = (label, value, valueClass = '') => {
        const box = el('div', 'rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-800/50');
        box.append(el('div', 'text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400', label), el('div', `mt-1 font-mono text-xl font-extrabold tabular-nums ${valueClass}`, value));
        return box;
    };

    const badge = (status) => {
        const map = { new: ['NEW ENTRY', 'bg-emerald-500/15 text-emerald-800 dark:text-emerald-300'], exit: ['EXITED', 'bg-rose-500/15 text-rose-800 dark:text-rose-300'] };
        return map[status] ? el('span', `ml-1.5 rounded-full px-1.5 py-0.5 text-[9px] font-extrabold ${map[status][1]}`, map[status][0]) : null;
    };

    const schemeTable = (schemes) => {
        const wrap = el('div', 'overflow-x-auto border-t border-slate-200 dark:border-slate-800');
        const table = el('table', 'w-full min-w-[34rem] text-left text-xs');
        const head = el('tr', 'bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:bg-slate-900 dark:text-slate-400');
        ['Scheme', 'Weight', 'Change', 'Units'].forEach((title, index) => head.append(el('th', `px-3 py-2 ${index > 0 ? 'text-right' : ''}`, title)));
        table.append(el('thead').appendChild(head).parentNode);
        const body = el('tbody', 'divide-y divide-slate-100 dark:divide-slate-800');
        schemes.forEach((scheme) => {
            const row = el('tr');
            const name = el('td', 'px-3 py-2');
            name.append(el('span', 'font-semibold text-slate-800 dark:text-slate-200', scheme.scheme_name));
            const tag = badge(scheme.status);
            if (tag) { name.append(tag); }
            name.append(el('div', 'text-[10px] text-slate-500 dark:text-slate-400', scheme.category));
            row.append(
                name,
                el('td', 'px-3 py-2 text-right font-mono tabular-nums', `${number(scheme.old_weight)}% → ${number(scheme.new_weight)}%`),
                el('td', `px-3 py-2 text-right font-mono font-bold tabular-nums ${tone(scheme.delta)}`, signed(scheme.delta, 2, ' pp')),
                el('td', `px-3 py-2 text-right font-mono tabular-nums ${tone(scheme.shares_change)}`, units(scheme.shares_change)),
            );
            body.append(row);
        });
        table.append(body);
        wrap.append(table);
        return wrap;
    };

    const houseCard = (house) => {
        const card = el('details', 'group rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900/60');
        const summary = el('summary', 'flex cursor-pointer list-none items-center justify-between gap-3 px-3 py-2.5');
        const left = el('div', 'min-w-0');
        left.append(el('div', 'truncate text-sm font-bold text-slate-900 dark:text-white', house.amc));
        const parts = [];
        if (house.buying) { parts.push(`${house.buying} buying`); }
        if (house.selling) { parts.push(`${house.selling} selling`); }
        if (house.unchanged) { parts.push(`${house.unchanged} unchanged`); }
        left.append(el('div', 'text-[11px] text-slate-500 dark:text-slate-400', `${parts.join(' · ')} · ${house.schemes.length} ${house.schemes.length === 1 ? 'scheme' : 'schemes'}`));
        const right = el('div', 'shrink-0 text-right');
        right.append(el('div', `font-mono text-sm font-extrabold tabular-nums ${tone(house.net_delta)}`, signed(house.net_delta, 2, ' pp')));
        right.append(el('div', `font-mono text-[10px] tabular-nums ${tone(house.shares_change)}`, `Units ${units(house.shares_change)}`));
        summary.append(left, right);
        card.append(summary, schemeTable(house.schemes));

        return card;
    };

    const section = (title, description, houses, toneClass) => {
        const wrap = el('section');
        wrap.append(el('h3', `text-sm font-extrabold ${toneClass}`, `${title} (${houses.length})`), el('p', 'mb-2 text-[11px] text-slate-500 dark:text-slate-400', description));
        const list = el('div', 'space-y-2');
        if (houses.length === 0) {
            list.append(el('p', 'rounded-xl border border-dashed border-slate-300 p-3 text-xs text-slate-500 dark:border-slate-700 dark:text-slate-400', 'No fund houses in this group for the selected period.'));
        }
        houses.forEach((house) => list.append(houseCard(house)));
        wrap.append(list);

        return wrap;
    };

    const render = (data) => {
        header.replaceChildren();
        const title = el('h3', 'text-lg font-extrabold text-slate-900 dark:text-white', data.stock.name);
        const meta = el('div', 'mt-1 flex flex-wrap items-center gap-1.5 text-[11px] text-slate-500 dark:text-slate-400');
        [data.stock.symbol, data.stock.market_category, data.stock.sector].filter(Boolean).forEach((text) => meta.append(el('span', 'rounded-full border border-slate-200 px-2 py-0.5 dark:border-slate-700', text)));
        header.append(title, meta);

        const totals = data.totals;
        const buyers = data.amcs.filter((house) => house.net_delta > 0.005);
        const sellers = data.amcs.filter((house) => house.net_delta < -0.005);
        const neutral = data.amcs.filter((house) => Math.abs(house.net_delta) <= 0.005);

        content.replaceChildren();
        const grid = el('div', 'grid grid-cols-2 gap-2 sm:grid-cols-4');
        grid.append(
            stat('Schemes buying', String(totals.buying_funds), 'text-emerald-700 dark:text-emerald-300'),
            stat('Schemes selling', String(totals.selling_funds), 'text-rose-700 dark:text-rose-300'),
            stat('Fund houses', String(totals.fund_houses)),
            stat('Net weight change', signed(totals.net_delta, 2, ' pp'), tone(totals.net_delta)),
        );
        content.append(grid);
        if (totals.new_entries || totals.exits) {
            content.append(el('p', 'text-xs text-slate-600 dark:text-slate-300', `${totals.new_entries} new ${totals.new_entries === 1 ? 'entry' : 'entries'} and ${totals.exits} ${totals.exits === 1 ? 'exit' : 'exits'} between ${data.period.older} and ${data.period.newer}.`));
        }
        const columns = el('div', 'grid grid-cols-1 gap-5 lg:grid-cols-2');
        columns.append(
            section('Buying', 'Fund houses that raised their weight (largest first).', buyers, 'text-emerald-700 dark:text-emerald-300'),
            section('Selling', 'Fund houses that cut their weight (largest first).', sellers, 'text-rose-700 dark:text-rose-300'),
        );
        content.append(columns);
        if (neutral.length) {
            content.append(section('No net change', 'Fund houses whose buying and selling cancel out.', neutral, 'text-slate-700 dark:text-slate-300'));
        }
        status.classList.add('hidden');
        content.classList.remove('hidden');
    };

    const showMessage = (text, isError) => {
        content.classList.add('hidden');
        status.classList.remove('hidden');
        status.replaceChildren(el('p', `rounded-xl p-3 text-sm ${isError ? 'bg-rose-500/10 text-rose-800 dark:text-rose-300' : 'text-slate-600 dark:text-slate-300'}`, text));
    };

    const load = async () => {
        controller?.abort();
        controller = new AbortController();
        const months = transitionMonths[current.transition];
        content.classList.add('hidden');
        status.classList.remove('hidden');
        status.replaceChildren(el('p', 'text-sm text-slate-500 dark:text-slate-400', 'Loading fund house activity…'));

        const params = new URLSearchParams({ older: String(months.older).slice(0, 10), newer: String(months.newer).slice(0, 10), category: pageFilters.category ?? 'ALL' });
        params.set('stock_name', current.stockName);
        if (current.stockId) { params.set('stock_id', current.stockId); }
        if (pageFilters.amc) { params.set('amc', pageFilters.amc); }
        if (pageFilters.scheme_code) { params.set('scheme_code', pageFilters.scheme_code); }

        try {
            const response = await fetch(`${endpoint}?${params}`, { headers: { Accept: 'application/json' }, signal: controller.signal });
            const payload = await response.json();
            if (!response.ok || !payload.success) { throw new Error(payload.message ?? 'Request failed'); }
            render(payload.data);
        } catch (error) {
            if (error.name !== 'AbortError') { showMessage('Could not load fund house activity. Please try again.', true); }
        }
    };

    const renderTabs = () => {
        tabs.replaceChildren();
        Object.keys(transitionMonths).forEach((label) => {
            const active = label === current.transition;
            const tab = el('button', `rounded-lg border px-3 py-1.5 text-xs font-bold transition ${active ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-300 bg-white text-slate-700 hover:border-emerald-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200'}`, label.replace('->', '→'));
            tab.type = 'button';
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
            tab.addEventListener('click', () => { current.transition = label; renderTabs(); load(); });
            tabs.append(tab);
        });
    };

    document.addEventListener('click', (event) => {
        const trigger = event.target instanceof Element ? event.target.closest('[data-stock-activity]') : null;
        if (!trigger) { return; }

        current = {
            stockId: trigger.dataset.stockId || null,
            stockName: trigger.dataset.stockName,
            transition: trigger.dataset.transition && transitionMonths[trigger.dataset.transition] ? trigger.dataset.transition : Object.keys(transitionMonths)[0],
        };
        header.replaceChildren(el('h3', 'text-lg font-extrabold text-slate-900 dark:text-white', current.stockName));
        renderTabs();
        window.openUiModal('mf-stock-activity', trigger);
        load();
    });
})();
</script>
@endpush
