@php
    $signalClasses = [
        'Rotating in' => 'bg-emerald-600 text-white',
        'Steady buying' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
        'Buying picking up' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
        'Rotating out' => 'bg-rose-600 text-white',
        'Steady selling' => 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
        'Selling picking up' => 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
        'Mixed' => 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
    ];
    $largestMonthlyFlow = max(1, ...array_map(fn (array $row): float => max(array_map('abs', $row['series']) ?: [0]), $result['rows']));
    // Drilling into a sector's stocks is an advanced-tier view; others see the sector figures only.
    $sectorTrigger = fn (string $sector): string => $advanced
        ? 'data-sector-stocks data-sector="'.e($sector).'" aria-haspopup="dialog" aria-controls="sector-stocks" title="See the stocks behind this"'
        : 'disabled title="The stocks behind each sector come with the '.e(config('plans.plans.ELITE.name')).' plan"';
@endphp

<x-ui.kpi-card
    label="Held by {{ $selectedAmcs === [] ? 'active funds' : 'your chosen fund houses' }}"
    :value="'₹'.number_format($result['total_value_cr']).' cr'"
    :description="'Across '.count($result['rows']).' sectors, '.implode(' → ', $result['months'])"
    class="max-w-md"
/>

<x-ui.data-table label="Sector shifts" :caption="'Sector shifts – '.$sides[$side]" :export-name="'fund-flow-sectors-'.$side">
    <thead>
        <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
            <th class="min-w-52 px-4 py-3">Sector</th>
            <th class="px-4 py-3">Signal</th>
            @foreach($result['months'] as $label)
                <th class="px-3 py-3 text-right">Net buying {{ $label }}</th>
            @endforeach
            <th class="px-4 py-3 text-right">Total</th>
            <th class="px-4 py-3 text-right" title="Net buying as a share of what these funds already held in the sector">vs holdings</th>
            <th class="px-4 py-3 text-center" title="The sector's share of these funds' equity portfolios">Portfolio share</th>
            <th class="px-4 py-3 text-center">Stocks bought / sold</th>
            <th class="px-4 py-3 text-center">Fund houses buying / selling</th>
            <th class="px-4 py-3 text-center">Scheme buys / sells</th>
        </tr>
    </thead>
    <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
        @foreach($result['rows'] as $row)
            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                <td class="px-4 py-3" data-label="Sector">
                    <button type="button" {!! $sectorTrigger($row['sector']) !!} class="text-left font-bold text-slate-900 underline decoration-dotted decoration-slate-400 underline-offset-4 hover:text-indigo-700 dark:text-white dark:hover:text-indigo-300">{{ $row['sector'] }}</button>
                    <div class="text-[11px] text-slate-500 dark:text-slate-400">₹{{ number_format($row['held_value_cr']) }} cr held</div>
                </td>
                <td class="px-4 py-3" data-label="Signal"><span class="inline-block whitespace-nowrap rounded-lg px-2 py-1 text-[11px] font-bold {{ $signalClasses[$row['signal']] ?? $signalClasses['Mixed'] }}">{{ $row['signal'] }}</span></td>
                @foreach($row['series'] as $index => $flow)
                    @php($strength = min(1, abs($flow) / $largestMonthlyFlow))
                    <td class="px-3 py-3 text-right font-mono text-xs font-bold {{ $tone($flow) }}" data-label="Net buying {{ $result['months'][$index] }}">
                        {{ $crore($flow) }}
                        <span class="mt-1 block h-1.5 rounded-full {{ $flow >= 0 ? 'ml-auto bg-emerald-500/70' : 'ml-auto bg-rose-500/70' }}" style="width: {{ max(4, round($strength * 100)) }}%" aria-hidden="true"></span>
                    </td>
                @endforeach
                <td class="px-4 py-3 text-right font-mono text-sm font-extrabold {{ $tone($row['net_flow_cr']) }}" data-label="Total">{{ $crore($row['net_flow_cr']) }}</td>
                <td class="px-4 py-3 text-right font-mono text-xs font-bold {{ $tone((float) $row['intensity_pct']) }}" data-label="vs holdings">{{ $percent($row['intensity_pct']) }}</td>
                <td class="px-4 py-3 text-center font-mono text-xs" data-label="Portfolio share">
                    {{ number_format($row['share_start'], 2) }}% → {{ number_format($row['share_end'], 2) }}%
                    <span class="block font-bold {{ $tone($row['share_change']) }}">{{ $row['share_change'] > 0 ? '+' : '' }}{{ number_format($row['share_change'], 2) }} pts</span>
                </td>
                <td class="px-4 py-3 text-center font-mono text-xs" data-label="Stocks bought / sold"><button type="button" {!! $sectorTrigger($row['sector']) !!} class="{{ $countButton }}"><span class="font-bold text-emerald-700 dark:text-emerald-400">{{ $row['stocks_bought'] }}</span> / <span class="font-bold text-rose-700 dark:text-rose-400">{{ $row['stocks_sold'] }}</span></button></td>
                <td class="px-4 py-3 text-center font-mono text-xs" data-label="Fund houses buying / selling"><span class="font-bold text-emerald-700 dark:text-emerald-400">{{ $row['houses_buying'] }}</span> / <span class="font-bold text-rose-700 dark:text-rose-400">{{ $row['houses_selling'] }}</span></td>
                <td class="px-4 py-3 text-center font-mono text-xs" data-label="Scheme buys / sells"><span class="font-bold text-emerald-700 dark:text-emerald-400">{{ number_format($row['schemes_buying']) }}</span> / <span class="font-bold text-rose-700 dark:text-rose-400">{{ number_format($row['schemes_selling']) }}</span></td>
            </tr>
        @endforeach
    </tbody>
</x-ui.data-table>

<div class="glass-card rounded-2xl p-4 text-[11px] leading-relaxed text-slate-600 dark:text-slate-300">
    <strong>Reading the signals:</strong>
    <em>Rotating in</em>: funds were net sellers earlier in the period and turned buyers in the latest month.
    <em>Rotating out</em>: the reverse. <em>Steady buying/selling</em>: the same direction every month.
    <em>Picking up</em>: the latest month is the strongest of the period.
    <em>vs holdings</em> compares net buying with what funds already held in the sector, so small and large sectors can be compared.
    <em>Portfolio share</em> also moves with prices: a sector can gain share while funds sell it, if its shares rose faster than the market.
    Moves smaller than 0.25% of a sector's holdings are treated as no change.
</div>

<x-ui.modal id="sector-stocks" title="Stocks behind this sector" size="max-w-4xl">
    <div id="sst-header" class="mb-3"></div>
    <div id="sst-status" aria-live="polite"><x-ui.skeleton-loader :lines="4" label="Loading stocks" /></div>
    <div id="sst-content" class="hidden"></div>
</x-ui.modal>

@push('scripts')
<script>
(() => {
    const endpoint = @json(route('mutual-funds.signals.sector'));
    const insightsBase = @json(url('stocks'));
    const filters = { periods: @json($periods), category: @json($category), passive: @json($includePassive), amcs: @json($selectedAmcs) };
    const schemeWindow = { from: @json($windowFrom), to: @json($latestDate) };
    const header = document.getElementById('sst-header');
    const status = document.getElementById('sst-status');
    const content = document.getElementById('sst-content');
    let controller = null;

    const el = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    };
    const crore = (value) => `${value > 0 ? '+' : (value < 0 ? '−' : '')}₹${Math.abs(value).toLocaleString('en-IN', { maximumFractionDigits: Math.abs(value) >= 100 ? 0 : 1 })} cr`;
    const tone = (value) => value > 0 ? 'text-emerald-700 dark:text-emerald-400' : (value < 0 ? 'text-rose-700 dark:text-rose-400' : 'text-slate-500');
    // Opens the scheme-by-scheme window for one stock (same handler as the rest of the page).
    const schemesButton = (stock, show, text, className) => {
        const button = el('button', `rounded px-1 underline decoration-dotted underline-offset-4 hover:bg-indigo-50 dark:hover:bg-indigo-500/10 ${className}`, text);
        button.type = 'button';
        Object.assign(button.dataset, { schemes: '', stockKey: stock.stock_key, stockName: stock.stock_name, show, from: schemeWindow.from, to: schemeWindow.to, category: filters.category, amcs: JSON.stringify(filters.amcs) });
        return button;
    };

    const render = (data) => {
        header.replaceChildren(
            el('h3', 'text-lg font-extrabold text-slate-900 dark:text-white', data.sector),
            el('p', 'mt-1 text-xs text-slate-500 dark:text-slate-400', `${data.period.from} → ${data.period.to} · ${data.stocks.length} stocks with buying or selling · largest moves first`),
        );
        const wrap = el('div', 'max-h-[60vh] overflow-auto rounded-xl border border-slate-200 dark:border-slate-800');
        const table = el('table', 'w-full min-w-[38rem] text-left text-xs');
        const head = el('tr', 'sticky top-0 bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:bg-slate-900 dark:text-slate-400');
        ['Stock', 'Schemes bought / sold', 'New / exited', 'Net buying', 'Held now'].forEach((title, index) => head.append(el('th', `px-3 py-2 ${index > 0 ? 'text-right' : ''}`, title)));
        const thead = el('thead');
        thead.append(head);
        const body = el('tbody', 'divide-y divide-slate-100 dark:divide-slate-800');
        data.stocks.forEach((stock) => {
            const row = el('tr', 'hover:bg-slate-50 dark:hover:bg-slate-800/40');
            const name = el('td', 'px-3 py-2');
            if (stock.symbol) {
                const link = el('a', 'font-semibold text-slate-800 underline decoration-dotted underline-offset-4 hover:text-indigo-700 dark:text-slate-100', stock.stock_name);
                link.href = `${insightsBase}/${encodeURIComponent(stock.symbol)}/insights`;
                name.append(link, el('div', 'font-mono text-[10px] text-slate-500', stock.symbol));
            } else {
                name.append(el('span', 'font-semibold text-slate-800 dark:text-slate-100', stock.stock_name));
            }
            const counts = el('td', 'px-3 py-2 text-right font-mono');
            counts.append(schemesButton(stock, 'bought', String(stock.buyers), 'font-bold text-emerald-700 dark:text-emerald-400'), document.createTextNode(' / '), schemesButton(stock, 'sold', String(stock.sellers), 'font-bold text-rose-700 dark:text-rose-400'));
            row.append(
                name,
                counts,
                el('td', 'px-3 py-2 text-right font-mono text-slate-600 dark:text-slate-300', `${stock.opened} / ${stock.exited}`),
                el('td', `whitespace-nowrap px-3 py-2 text-right font-mono font-bold ${tone(stock.flow_value_cr)}`, crore(stock.flow_value_cr)),
                el('td', 'whitespace-nowrap px-3 py-2 text-right font-mono text-slate-600 dark:text-slate-300', `₹${Math.round(stock.held_value_cr).toLocaleString('en-IN')} cr`),
            );
            body.append(row);
        });
        table.append(thead, body);
        wrap.append(table);
        content.replaceChildren(wrap);
        status.classList.add('hidden');
        content.classList.remove('hidden');
    };

    document.addEventListener('click', async (event) => {
        const trigger = event.target instanceof Element ? event.target.closest('[data-sector-stocks]') : null;
        if (!trigger) { return; }
        controller?.abort();
        controller = new AbortController();
        header.replaceChildren(el('h3', 'text-lg font-extrabold text-slate-900 dark:text-white', trigger.dataset.sector));
        content.classList.add('hidden');
        status.classList.remove('hidden');
        status.replaceChildren(el('p', 'text-sm text-slate-500 dark:text-slate-400', 'Loading stocks…'));
        window.openUiModal('sector-stocks', trigger);

        const params = new URLSearchParams({ sector: trigger.dataset.sector, periods: filters.periods, category: filters.category || 'ALL' });
        if (filters.passive) { params.set('passive', '1'); }
        filters.amcs.forEach((amc) => params.append('amcs[]', amc));
        try {
            const response = await fetch(`${endpoint}?${params}`, { headers: { Accept: 'application/json' }, signal: controller.signal });
            const payload = await response.json();
            if (!response.ok || !payload.success) { throw new Error(payload.message ?? 'Request failed'); }
            render(payload.data);
        } catch (error) {
            if (error.name !== 'AbortError') {
                status.replaceChildren(el('p', 'rounded-xl bg-rose-500/10 p-3 text-sm text-rose-800 dark:text-rose-300', 'Could not load the stocks. Please try again.'));
            }
        }
    });
})();
</script>
@endpush
