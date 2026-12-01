@feature('portfolio_insights')
@if($insightOverview)
@php
    $pulse = $insightOverview['pulse'];
    $labelStyles = [
        'Strengthening' => 'bg-emerald-500/15 text-emerald-800 dark:text-emerald-300',
        'Neutral' => 'bg-slate-500/15 text-slate-700 dark:text-slate-300',
        'Weakening' => 'bg-rose-500/15 text-rose-800 dark:text-rose-300',
        'Not analysed' => 'bg-amber-500/15 text-amber-800 dark:text-amber-300',
        'Not enough data' => 'bg-slate-500/10 text-slate-500',
    ];
    $barColors = ['Strengthening' => 'bg-emerald-500', 'Neutral' => 'bg-slate-400', 'Weakening' => 'bg-rose-500', 'Not analysed' => 'bg-amber-300'];
@endphp
<section id="portfolio-insights" class="glass-panel rounded-2xl p-5" aria-label="360 degree portfolio insights">
    <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
        <div>
            <div class="mb-1 inline-flex items-center gap-2 rounded-full border border-indigo-500/20 bg-indigo-500/10 px-2.5 py-1 text-[11px] font-bold uppercase tracking-wider text-indigo-700 dark:text-indigo-300">
                <span aria-hidden="true">🧭</span> 360° portfolio analyser
            </div>
            <h2 class="text-base font-extrabold text-slate-900 dark:text-white">How are your holdings looking right now?</h2>
            <p class="mt-1 max-w-3xl text-xs leading-relaxed text-slate-600 dark:text-slate-400">
                Each stock is read from four angles: its <strong>price trend</strong>, what <strong>fund houses</strong> are doing, <strong>large bulk and block deals</strong>, and the tone of recent <strong>news</strong> about it and its sector.
                Click a stock for its full report.
            </p>
        </div>
        <div class="flex shrink-0 flex-col items-start gap-1 lg:items-end">
            <button type="button" id="insights-refresh" data-url="{{ route('insights.refresh', $selectedPortfolio) }}" data-status-url="{{ route('insights.status', $selectedPortfolio) }}" data-daily-status-url="{{ route('insights.daily.status') }}" data-daily-state="{{ $dailyScan['state'] ?? 'idle' }}"
                    class="rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:bg-indigo-500 disabled:cursor-progress disabled:opacity-70">
                <span id="insights-refresh-label">↻ Refresh 360°</span>
            </button>
            <span class="text-[11px] text-slate-500 dark:text-slate-400">
                @if($insightOverview['oldest'])
                    Oldest reading: {{ $insightOverview['oldest'] }}
                @else
                    Not analysed yet
                @endif
            </span>
        </div>
    </div>

    <p class="mt-3 text-[11px] text-slate-500 dark:text-slate-400">
        Your holdings are scanned automatically once a day when you sign in, across NSE and BSE filings, large deals, Google News, Moneycontrol and other business press, and Yahoo Finance.
        @if(($dailyScan['state'] ?? '') === 'done')
            <strong class="text-emerald-700 dark:text-emerald-300">Today's scan finished: {{ $dailyScan['result']['new_filings'] ?? 0 }} new filings and {{ $dailyScan['result']['new_headlines'] ?? 0 }} new headlines.</strong>
        @elseif(($dailyScan['state'] ?? '') === 'failed')
            <strong class="text-amber-700 dark:text-amber-300">{{ $dailyScan['message'] ?? "Today's scan did not finish." }}</strong>
        @endif
    </p>

    @if($trackingSummary)
        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-700 dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-300" role="status">
            <span><strong class="font-mono tabular-nums">{{ $trackingSummary['tracked'] }} of {{ $trackingSummary['limit'] }}</strong> stocks tracked on your plan. Tracked stocks are updated every day you sign in.</span>
            @if($trackingSummary['held'] > $trackingSummary['limit'])
                <span class="font-semibold text-amber-800 dark:text-amber-300">
                    You hold {{ $trackingSummary['held'] }} stocks.
                    @if($trackingSummary['upgrade'])
                        <a href="{{ route('pricing.index', ['required_tier' => $trackingSummary['upgrade']]) }}" class="underline">Upgrade to {{ ucfirst(strtolower($trackingSummary['upgrade'])) }}</a> to track more, or choose which ones below.
                    @else
                        Choose which ones to track below.
                    @endif
                </span>
            @endif
        </div>
    @endif

    <div id="insights-progress" class="mt-4 hidden" role="status" aria-live="polite">
        <div class="flex items-center justify-between text-xs font-semibold text-slate-700 dark:text-slate-300">
            <span id="insights-stage">Starting…</span>
            <span id="insights-count" class="font-mono tabular-nums"></span>
        </div>
        <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-800">
            <div id="insights-bar" class="h-2 rounded-full bg-indigo-500 transition-all" style="width: 5%"></div>
        </div>
    </div>
    <p id="insights-message" class="mt-3 hidden rounded-lg px-3 py-2 text-xs" role="alert"></p>

    @if($insightOverview['analysed'] > 0)
        <div class="mt-5">
            <div class="flex h-3 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-800" role="img"
                 aria-label="Portfolio value by reading: {{ $pulse['Strengthening'] }}% strengthening, {{ $pulse['Neutral'] }}% neutral, {{ $pulse['Weakening'] }}% weakening, {{ $pulse['Not analysed'] }}% not analysed">
                @foreach($barColors as $label => $color)
                    @if($pulse[$label] > 0)
                        <div class="{{ $color }}" style="width: {{ $pulse[$label] }}%" title="{{ $label }}: {{ $pulse[$label] }}%"></div>
                    @endif
                @endforeach
            </div>
            <div class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-[11px] text-slate-600 dark:text-slate-300">
                @foreach($barColors as $label => $color)
                    @if($pulse[$label] > 0)
                        <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full {{ $color }}"></span>{{ $label }} <strong class="font-mono tabular-nums">{{ $pulse[$label] }}%</strong></span>
                    @endif
                @endforeach
                <span class="text-slate-400">of portfolio value</span>
            </div>
        </div>
    @endif

    @if($insightOverview['flags'] !== [])
        <ul class="mt-4 space-y-2" aria-label="Worth a look">
            @foreach($insightOverview['flags'] as $flag)
                <li class="flex gap-2 rounded-xl border p-3 text-xs leading-relaxed {{ $flag['level'] === 'review' ? 'border-amber-500/30 bg-amber-500/10 text-amber-900 dark:text-amber-200' : 'border-slate-200 bg-slate-50 text-slate-700 dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-300' }}">
                    <span aria-hidden="true">{{ $flag['level'] === 'review' ? '⚑' : 'ℹ' }}</span>
                    <span>{{ $flag['text'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif

    <div class="mt-5">
        <x-ui.data-table :own-data="true" label="360 readings for your holdings" export-name="portfolio-360-readings">
            <thead>
                <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
                    <th class="px-4 py-3">Stock</th>
                    <th class="px-4 py-3 text-right">Weight</th>
                    <th class="px-4 py-3 text-right">Return</th>
                    <th class="px-4 py-3 text-center">Reading</th>
                    <th class="px-4 py-3">What stands out</th>
                    <th class="px-4 py-3 text-center">Tracking</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                @foreach($insightOverview['rows'] as $row)
                    <tr class="align-top hover:bg-slate-50 dark:hover:bg-slate-800/40 {{ $row['tracked'] ? '' : 'opacity-70' }}">
                        <td class="px-4 py-3" data-label="Stock">
                            <a href="{{ route('insights.stock', ['stock' => $row['symbol'], 'portfolio' => $selectedPortfolio->id]) }}" class="font-extrabold text-slate-900 hover:text-indigo-700 hover:underline dark:text-white dark:hover:text-indigo-300">{{ $row['symbol'] }}</a>
                            <div class="text-[11px] text-slate-500 dark:text-slate-400">{{ $row['name'] }}</div>
                        </td>
                        <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Weight">{{ number_format($row['weight_pct'], 1) }}%</td>
                        <td class="px-4 py-3 text-right font-mono tabular-nums {{ ($row['pnl_pct'] ?? 0) >= 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}" data-label="Return">{{ $row['pnl_pct'] !== null ? (($row['pnl_pct'] >= 0 ? '+' : '').number_format($row['pnl_pct'], 1).'%') : '—' }}</td>
                        <td class="px-4 py-3 text-center" data-label="Reading">
                            <span class="rounded-full px-2.5 py-1 text-[10px] font-extrabold {{ $labelStyles[$row['label']] ?? $labelStyles['Not analysed'] }}">{{ strtoupper($row['label']) }}</span>
                            @if($row['score'] !== null)
                                <div class="mt-1 font-mono text-[10px] tabular-nums text-slate-500">{{ $row['score'] > 0 ? '+' : '' }}{{ number_format($row['score'], 2) }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-xs {{ $row['top_highlight_tone'] === 'positive' ? 'text-emerald-800 dark:text-emerald-300' : ($row['top_highlight_tone'] === 'negative' ? 'text-rose-800 dark:text-rose-300' : 'text-slate-600 dark:text-slate-300') }}" data-label="What stands out">
                            {{ $row['top_highlight'] ?? ($row['tracked'] ? 'Press Refresh 360° to analyse this stock.' : 'Not tracked, so it is not scanned. Track it to include it in your daily update.') }}
                            @if(($row['week_count'] ?? null) !== null)
                                <a href="{{ route('insights.stock', ['stock' => $row['symbol'], 'portfolio' => $selectedPortfolio->id]) }}#this-week" class="mt-1 block text-[10px] font-bold uppercase tracking-wide text-indigo-600 hover:underline dark:text-indigo-300">{{ $row['week_count'] }} {{ $row['week_count'] === 1 ? 'item' : 'items' }} this week →</a>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-center" data-label="Tracking">
                            <form method="POST" action="{{ route('insights.stock.track', $row['symbol']) }}">
                                @csrf
                                <button type="submit" class="rounded-lg border px-2.5 py-1 text-[11px] font-bold transition {{ $row['tracked'] ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-800 hover:bg-emerald-500/20 dark:text-emerald-300' : 'border-slate-300 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800' }}"
                                        aria-pressed="{{ $row['tracked'] ? 'true' : 'false' }}" title="{{ $row['tracked'] ? 'Stop tracking ' : 'Track ' }}{{ $row['symbol'] }}">
                                    {{ $row['tracked'] ? '✓ Tracked' : '+ Track' }}
                                </button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-ui.data-table>
    </div>

    <p class="mt-4 text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
        <strong>For information only, not investment advice.</strong> Readings summarise public price, fund and news data and can be wrong or out of date.
        They do not know your goals, taxes or risk appetite. Please consider your own circumstances, or speak to a SEBI-registered adviser, before changing your portfolio.
    </p>
</section>

<script>
(() => {
    const button = document.getElementById('insights-refresh');
    if (!button) { return; }
    const label = document.getElementById('insights-refresh-label');
    const progress = document.getElementById('insights-progress');
    const stage = document.getElementById('insights-stage');
    const count = document.getElementById('insights-count');
    const bar = document.getElementById('insights-bar');
    const message = document.getElementById('insights-message');
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    let timer = null;
    let statusUrl = button.dataset.statusUrl;

    const show = (text, kind) => {
        message.textContent = text;
        message.className = `mt-3 rounded-lg px-3 py-2 text-xs ${kind === 'error' ? 'bg-rose-500/10 text-rose-800 dark:text-rose-300' : kind === 'warn' ? 'bg-amber-500/10 text-amber-900 dark:text-amber-200' : 'bg-emerald-500/10 text-emerald-800 dark:text-emerald-300'}`;
    };

    const render = (state) => {
        progress.classList.remove('hidden');
        stage.textContent = `${state.stage ?? 'Working'}…`;
        const total = Number(state.total ?? 0);
        const done = Number(state.done ?? 0);
        count.textContent = total > 0 ? `${done} / ${total} stocks` : '';
        bar.style.width = `${total > 0 ? Math.max(5, Math.round((done / total) * 100)) : 5}%`;
    };

    const finish = (state) => {
        window.clearInterval(timer);
        button.disabled = false;
        label.textContent = '↻ Refresh 360°';
        progress.classList.add('hidden');
        if (state.state === 'failed') { show(state.message ?? 'The refresh failed. Please try again.', 'error'); return; }
        const warnings = state.result?.warnings ?? [];
        sessionStorage.setItem('insightsMessage', JSON.stringify({ text: `Updated ${state.result?.stocks ?? 0} stocks with ${state.result?.new_headlines ?? 0} new headlines.${warnings.length ? ' ' + warnings.join(' ') : ''}`, kind: warnings.length ? 'warn' : 'ok' }));
        window.location.reload();
    };

    const poll = async () => {
        try {
            const response = await fetch(statusUrl, { headers: { Accept: 'application/json' } });
            const state = await response.json();
            if (state.state === 'running') { render(state); } else if (state.state === 'done' || state.state === 'failed') { finish(state); } else { window.clearInterval(timer); button.disabled = false; label.textContent = '↻ Refresh 360°'; progress.classList.add('hidden'); }
        } catch (error) { /* keep polling: a single failed check should not stop the refresh */ }
    };

    button.addEventListener('click', async () => {
        button.disabled = true;
        label.textContent = 'Refreshing…';
        message.classList.add('hidden');
        message.className = 'hidden';
        try {
            const response = await fetch(button.dataset.url, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token } });
            const state = await response.json();
            if (!response.ok) { throw new Error(state.message ?? 'Could not start the refresh.'); }
            render(state);
            timer = window.setInterval(poll, 2000);
        } catch (error) {
            button.disabled = false;
            label.textContent = '↻ Refresh 360°';
            show(error.message, 'error');
        }
    });

    // The automatic daily scan may already be running (started when the user signed in).
    if (button.dataset.dailyState === 'running') {
        statusUrl = button.dataset.dailyStatusUrl;
        button.disabled = true;
        label.textContent = 'Scanning your holdings…';
        render({ stage: 'Scanning your holdings', done: 0, total: 0 });
        poll();
        timer = window.setInterval(poll, 2000);
    }

    const saved = sessionStorage.getItem('insightsMessage');
    if (saved) { sessionStorage.removeItem('insightsMessage'); const { text, kind } = JSON.parse(saved); show(text, kind); }
})();
</script>
@endif
@endfeature
