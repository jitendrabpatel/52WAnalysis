@extends('layouts.app')

@section('title', 'Simulation Lab - InvestingIQ')

@section('content')
@php
    $field = 'mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-900 dark:text-white';
    $label = 'block text-xs font-semibold text-slate-600 dark:text-slate-300';
    $hint = 'mt-1 text-[11px] text-slate-500 dark:text-slate-400';
    $v = fn (string $key) => old($key, $values[$key] ?? '');
@endphp

<div class="space-y-6">
    <div class="glass-panel rounded-3xl border border-indigo-200 bg-gradient-to-r from-indigo-50/80 via-white to-white p-6 dark:border-indigo-500/30 dark:from-indigo-950/30 dark:via-slate-900 dark:to-slate-900">
        <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-center">
            <div>
                <div class="mb-2 inline-flex items-center gap-2 rounded-full border border-indigo-500/20 bg-indigo-500/10 px-2.5 py-1 text-xs font-bold uppercase tracking-wider text-indigo-700 dark:text-indigo-300">
                    <span aria-hidden="true">🧪</span> Pay-per-run backtesting
                </div>
                <h1 class="font-heading text-2xl font-black tracking-tight text-slate-900 dark:text-white">Simulation Lab</h1>
                <p class="mt-1 max-w-2xl text-sm text-slate-600 dark:text-slate-400">
                    Test your own entry filters, stop-loss, target and volume rules against every 52-week-high and volume-gainer signal in the archive.
                    Setting up and previewing a test is free; credits are spent only when you run it.
                </p>
            </div>
            <a href="{{ route('credits.index') }}" class="rounded-2xl border border-slate-200 bg-white/80 px-5 py-3 text-center transition hover:border-indigo-400 dark:border-slate-700 dark:bg-slate-900/70">
                <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Your credits</div>
                <div class="font-mono text-2xl font-extrabold tabular-nums text-slate-900 dark:text-white">{{ $isExempt ? '∞' : number_format($balance) }}</div>
                <div class="text-[11px] font-semibold text-indigo-600 dark:text-indigo-400">{{ $isExempt ? 'Admin: runs are free' : 'Add or view credits →' }}</div>
            </a>
        </div>
    </div>

    @if($errors->any())
        <div role="alert" class="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-800 dark:text-rose-300">
            <strong>Please fix the highlighted settings:</strong>
            <ul class="mt-1 list-inside list-disc text-xs">
                @foreach($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section aria-label="Presets" class="glass-panel rounded-2xl p-4">
        <div class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Start from a preset (free)</div>
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
            @foreach($presets as $key => $preset)
                <button type="button" data-preset="{{ json_encode($preset['values']) }}"
                        class="rounded-xl border border-slate-200 bg-white p-3 text-left transition hover:border-indigo-400 dark:border-slate-700 dark:bg-slate-900">
                    <span class="block text-sm font-bold text-slate-900 dark:text-white">{{ $preset['label'] }}</span>
                    <span class="mt-0.5 block text-[11px] text-slate-500 dark:text-slate-400">{{ $preset['description'] }}</span>
                </button>
            @endforeach
        </div>
    </section>

    <form id="lab-form" method="POST" action="{{ route('simulation-lab.run') }}" class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        @csrf

        <div class="space-y-5 lg:col-span-2">
            <fieldset class="glass-panel rounded-2xl p-5">
                <legend class="px-1 text-sm font-bold text-slate-900 dark:text-white">1 · Universe &amp; window</legend>
                <div class="mt-2 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <label class="{{ $label }}">Signal source
                        <select name="universe" class="{{ $field }}">
                            @foreach(['52WH' => '52-week highs', 'VG' => 'Volume gainers', 'BOTH' => 'Confluence (both on the same day)'] as $value => $text)
                                <option value="{{ $value }}" @selected($v('universe') === $value)>{{ $text }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="{{ $label }}">Market segment
                        <select name="market_category" class="{{ $field }}">
                            @foreach($marketCategories as $key => $text)
                                <option value="{{ $key }}" @selected($v('market_category') === $key)>{{ $text }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="{{ $label }}">From
                        <input type="date" name="from_date" min="{{ $minDate }}" max="{{ $maxDate }}" value="{{ $v('from_date') }}" class="{{ $field }}">
                    </label>
                    <label class="{{ $label }}">To
                        <input type="date" name="to_date" min="{{ $minDate }}" max="{{ $maxDate }}" value="{{ $v('to_date') }}" class="{{ $field }}">
                    </label>
                    <label class="{{ $label }}">Capital per trade (₹)
                        <input type="number" name="capital" min="1000" max="1000000" step="500" value="{{ $v('capital') }}" class="{{ $field }}">
                    </label>
                    <div class="flex flex-col justify-end gap-2 text-xs text-slate-700 dark:text-slate-300">
                        <label class="inline-flex items-center gap-2">
                            <input type="hidden" name="exclude_sme" value="0">
                            <input type="checkbox" name="exclude_sme" value="1" @checked((bool) $v('exclude_sme')) class="rounded border-slate-300 text-indigo-600">
                            Exclude SME stocks
                        </label>
                        <label class="inline-flex items-center gap-2">
                            <input type="hidden" name="exclude_uc" value="0">
                            <input type="checkbox" name="exclude_uc" value="1" @checked((bool) $v('exclude_uc')) class="rounded border-slate-300 text-indigo-600">
                            Exclude upper-circuit signals (+19.5%)
                        </label>
                    </div>
                </div>
                <p class="{{ $hint }}">Data available: {{ $minDate }} to {{ $maxDate }}.</p>
            </fieldset>

            <fieldset class="glass-panel rounded-2xl p-5">
                <legend class="px-1 text-sm font-bold text-slate-900 dark:text-white">2 · Entry rules</legend>
                <div class="mt-2 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <label class="{{ $label }}">Entry price
                        <select name="entry_mode" class="{{ $field }}">
                            <option value="signal_close" @selected($v('entry_mode') === 'signal_close')>Close of the signal day</option>
                            <option value="next_close" @selected($v('entry_mode') === 'next_close')>Close of the next session</option>
                        </select>
                    </label>
                    <label class="{{ $label }}">Min. consecutive 52W-high days
                        <input type="number" name="min_consecutive_days" min="0" max="30" value="{{ $v('min_consecutive_days') }}" class="{{ $field }}">
                        <span class="{{ $hint }} block">0 = off. Only applies to 52-week-high signals.</span>
                    </label>
                    <label class="{{ $label }}">Signal-day change at least (%)
                        <input type="number" step="0.1" name="min_p_change" value="{{ $v('min_p_change') }}" placeholder="No minimum" class="{{ $field }}">
                    </label>
                    <label class="{{ $label }}">Signal-day change at most (%)
                        <input type="number" step="0.1" name="max_p_change" value="{{ $v('max_p_change') }}" placeholder="No maximum" class="{{ $field }}">
                    </label>
                    <label class="{{ $label }}">Volume vs. average (× or more)
                        <input type="number" step="0.1" min="1" name="min_volume_ratio" value="{{ $v('min_volume_ratio') }}" placeholder="Off" class="{{ $field }}">
                        <span class="{{ $hint }} block">Signal-day volume must be this multiple of the average. +1 credit.</span>
                    </label>
                    <label class="{{ $label }}">Volume averaging window
                        <select name="volume_avg_sessions" class="{{ $field }}">
                            @foreach([5, 10, 20] as $sessions)
                                <option value="{{ $sessions }}" @selected((int) $v('volume_avg_sessions') === $sessions)>{{ $sessions }} sessions</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="{{ $label }} sm:col-span-2">Re-emergence filter
                        <select name="reemergence_min_gap" class="{{ $field }}">
                            <option value="0" @selected((int) $v('reemergence_min_gap') === 0)>Off — take every signal</option>
                            @foreach([5, 10, 15] as $gap)
                                <option value="{{ $gap }}" @selected((int) $v('reemergence_min_gap') === $gap)>Only stocks returning after {{ $gap }}+ quiet sessions</option>
                            @endforeach
                        </select>
                        <span class="{{ $hint }} block">+1 credit when on.</span>
                    </label>
                </div>
            </fieldset>

            <fieldset class="glass-panel rounded-2xl p-5">
                <legend class="px-1 text-sm font-bold text-slate-900 dark:text-white">3 · Exit rules</legend>
                <div class="mt-2 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <label class="{{ $label }}">Hold for (sessions)
                        <input type="number" name="hold_sessions" min="1" max="60" value="{{ $v('hold_sessions') }}" class="{{ $field }}">
                        <span class="{{ $hint }} block">Exit at this session's close if no stop or target is hit first.</span>
                    </label>
                    <label class="{{ $label }}">Stop-loss (% below entry)
                        <input type="number" step="0.1" min="0.5" max="50" name="stop_loss_pct" value="{{ $v('stop_loss_pct') }}" placeholder="Off" class="{{ $field }}">
                    </label>
                    <label class="{{ $label }}">Profit target (% above entry)
                        <input type="number" step="0.1" min="1" max="200" name="target_pct" value="{{ $v('target_pct') }}" placeholder="Off" class="{{ $field }}">
                    </label>
                    <label class="{{ $label }}">Trailing stop (% below peak)
                        <input type="number" step="0.1" min="0.5" max="50" name="trailing_stop_pct" value="{{ $v('trailing_stop_pct') }}" placeholder="Off" class="{{ $field }}">
                        <span class="{{ $hint }} block">+1 credit when on.</span>
                    </label>
                </div>
                <p class="{{ $hint }}">When one day could hit both a stop and the target, the stop is assumed to hit first. Gaps below a stop fill at the available price, not the stop.</p>
            </fieldset>

            <fieldset class="glass-panel rounded-2xl border border-dashed border-indigo-300 p-5 dark:border-indigo-500/40">
                <legend class="px-1 text-sm font-bold text-slate-900 dark:text-white">4 · Optimizer sweep <span class="ml-1 rounded-full bg-indigo-500/10 px-2 py-0.5 text-[10px] font-bold uppercase text-indigo-700 dark:text-indigo-300">Advanced</span></legend>
                <p class="{{ $hint }}">Test several values at once and rank every combination. Enter comma-separated values (up to 4 each, 20 combinations in total). Leave blank to use the single values above.</p>
                <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <label class="{{ $label }}">Hold sessions
                        <input type="text" name="sweep_hold" value="{{ $v('sweep_hold') }}" placeholder="3, 5, 10, 15" class="{{ $field }}">
                    </label>
                    <label class="{{ $label }}">Stop-loss %
                        <input type="text" name="sweep_stop_loss" value="{{ $v('sweep_stop_loss') }}" placeholder="3, 5, 8" class="{{ $field }}">
                    </label>
                    <label class="{{ $label }}">Target %
                        <input type="text" name="sweep_target" value="{{ $v('sweep_target') }}" placeholder="8, 12, 20" class="{{ $field }}">
                    </label>
                </div>
            </fieldset>
        </div>

        <aside class="lg:col-span-1">
            <div id="quote-panel" class="glass-panel space-y-4 rounded-2xl p-5 lg:sticky lg:top-24" aria-live="polite">
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">Run summary</h2>

                <div class="rounded-xl bg-slate-50 p-3 dark:bg-slate-800/60">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Signals matched (free preview)</div>
                    <div id="quote-signals" class="font-mono text-2xl font-extrabold tabular-nums text-slate-900 dark:text-white">—</div>
                    <div id="quote-filtered" class="mt-1 text-[11px] text-slate-500 dark:text-slate-400"></div>
                </div>

                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Cost</div>
                    <ul id="quote-lines" class="mt-1 space-y-1 text-xs text-slate-700 dark:text-slate-300">
                        <li class="flex justify-between"><span>Simulation run</span><span class="font-mono tabular-nums">{{ $baseCost }}</span></li>
                    </ul>
                    <div class="mt-2 flex items-baseline justify-between border-t border-slate-200 pt-2 dark:border-slate-700">
                        <span class="text-sm font-bold text-slate-900 dark:text-white">Total</span>
                        <span id="quote-total" class="font-mono text-xl font-extrabold tabular-nums text-indigo-600 dark:text-indigo-300">{{ $isExempt ? 0 : $baseCost }}</span>
                    </div>
                    <p id="quote-note" class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">
                        You have {{ $isExempt ? 'unlimited' : number_format($balance) }} credits.
                    </p>
                </div>

                <p id="quote-error" class="hidden rounded-lg bg-rose-500/10 p-2 text-xs text-rose-700 dark:text-rose-300" role="alert"></p>

                <button id="run-button" type="submit" data-loading-label="Running simulation…"
                        class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:bg-indigo-500 disabled:cursor-not-allowed disabled:opacity-60">
                    <span id="run-button-label">Run simulation</span>
                </button>
                <a id="buy-link" href="{{ route('credits.index') }}" class="hidden block text-center text-xs font-bold text-indigo-600 hover:underline dark:text-indigo-300">Not enough credits — add credits →</a>
                <p class="text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
                    Re-running identical settings on the same data is always free. Runs that match no signals are never charged.
                    Historical results do not guarantee future returns.
                </p>
            </div>
        </aside>
    </form>

    <section class="glass-panel rounded-2xl p-5" aria-label="Recent runs">
        <h2 class="mb-3 text-sm font-bold text-slate-900 dark:text-white">Your recent runs</h2>
        @if($recentRuns->isEmpty())
            <p class="text-sm text-slate-500 dark:text-slate-400">No runs yet. Pick a preset above and see what your idea would have done.</p>
        @else
            <x-ui.data-table :own-data="true" label="Recent simulation runs">
                <thead>
                    <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
                        <th class="px-4 py-3">Run</th>
                        <th class="px-4 py-3">Setup</th>
                        <th class="px-4 py-3 text-right">Trades</th>
                        <th class="px-4 py-3 text-right">ROI</th>
                        <th class="px-4 py-3 text-right">Win rate</th>
                        <th class="px-4 py-3 text-right">Credits</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                    @foreach($recentRuns as $recent)
                        @php($summary = $recent->result['summary'] ?? [])
                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                            <td class="px-4 py-3" data-label="Run">
                                <a href="{{ route('simulation-lab.show', $recent) }}" class="font-bold text-indigo-600 hover:underline dark:text-indigo-300">#{{ $recent->id }}</a>
                                <div class="text-[11px] text-slate-500">{{ $recent->created_at->format('d M Y, H:i') }}</div>
                            </td>
                            <td class="px-4 py-3 text-xs text-slate-600 dark:text-slate-300" data-label="Setup">
                                {{ $recent->parameters['universe'] }} · hold {{ $recent->parameters['hold_sessions'] }}
                                @if($recent->parameters['stop_loss_pct'] !== null) · SL {{ $recent->parameters['stop_loss_pct'] }}% @endif
                                @if($recent->parameters['target_pct'] !== null) · TP {{ $recent->parameters['target_pct'] }}% @endif
                            </td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Trades">{{ number_format($summary['closed_trades'] ?? 0) }}</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums {{ ($summary['roi_pct'] ?? 0) >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}" data-label="ROI">{{ ($summary['roi_pct'] ?? 0) >= 0 ? '+' : '' }}{{ $summary['roi_pct'] ?? 0 }}%</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Win rate">{{ $summary['win_rate'] ?? 0 }}%</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Credits">{{ $recent->credits_spent }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.data-table>
        @endif
    </section>
</div>

<script>
(() => {
    const form = document.getElementById('lab-form');
    const quoteUrl = @json(route('simulation-lab.quote'));
    const elements = {
        signals: document.getElementById('quote-signals'),
        filtered: document.getElementById('quote-filtered'),
        lines: document.getElementById('quote-lines'),
        total: document.getElementById('quote-total'),
        note: document.getElementById('quote-note'),
        error: document.getElementById('quote-error'),
        button: document.getElementById('run-button'),
        label: document.getElementById('run-button-label'),
        buy: document.getElementById('buy-link'),
    };
    const filterLabels = {
        sme_or_circuit: 'SME / upper circuit', consecutive_days: 'too few consecutive days', price_change: 'price-change range',
        reemergence: 're-emergence', volume: 'volume rule', no_entry_price: 'no entry price',
    };
    let timer; let controller; let sequence = 0;

    const render = (data) => {
        elements.error.classList.add('hidden');
        elements.signals.textContent = data.signal_count.toLocaleString('en-IN');
        const dropped = Object.entries(data.filtered).filter(([, count]) => count > 0)
            .map(([key, count]) => `${count.toLocaleString('en-IN')} ${filterLabels[key] ?? key}`);
        elements.filtered.textContent = dropped.length ? `Filtered out: ${dropped.join(', ')}` : 'No signals filtered out.';
        elements.lines.replaceChildren(...data.lines.map((line) => {
            const item = document.createElement('li');
            item.className = 'flex justify-between gap-2';
            const name = document.createElement('span'); name.textContent = line.label;
            const credits = document.createElement('span'); credits.className = 'font-mono tabular-nums'; credits.textContent = line.credits;
            item.append(name, credits);
            return item;
        }));
        elements.total.textContent = data.cost;
        elements.note.textContent = data.exempt ? 'Admin runs are free.'
            : data.already_run ? 'You already ran these exact settings, so reopening is free.'
            : `You have ${data.balance.toLocaleString('en-IN')} credits.`;
        const blocked = !data.affordable || data.signal_count === 0;
        elements.button.disabled = blocked;
        elements.buy.classList.toggle('hidden', data.affordable);
        elements.label.textContent = data.signal_count === 0 ? 'No signals match these filters'
            : !data.affordable ? 'Not enough credits'
            : data.cost > 0 ? `Run for ${data.cost} credits` : 'Run simulation (free)';
    };

    const refresh = async () => {
        controller?.abort();
        controller = new AbortController();
        const current = ++sequence;
        elements.label.textContent = 'Calculating…';
        try {
            const response = await fetch(quoteUrl, {
                method: 'POST', body: new FormData(form), signal: controller.signal,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const payload = await response.json();
            if (current !== sequence) { return; }
            if (!response.ok) {
                const messages = payload.errors ? Object.values(payload.errors).flat() : [payload.message ?? 'Could not price this run.'];
                elements.error.textContent = messages.join(' ');
                elements.error.classList.remove('hidden');
                elements.button.disabled = true;
                elements.label.textContent = 'Fix the settings to continue';
                return;
            }
            render(payload.data);
        } catch (error) {
            if (error.name !== 'AbortError') {
                elements.error.textContent = 'Could not reach the server to price this run.';
                elements.error.classList.remove('hidden');
            }
        }
    };
    const schedule = () => { window.clearTimeout(timer); timer = window.setTimeout(refresh, 400); };

    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);

    document.querySelectorAll('[data-preset]').forEach((button) => {
        button.addEventListener('click', () => {
            const preset = JSON.parse(button.dataset.preset);
            const reset = { min_volume_ratio: '', reemergence_min_gap: 0, stop_loss_pct: '', target_pct: '', trailing_stop_pct: '', min_consecutive_days: 0, sweep_hold: '', sweep_stop_loss: '', sweep_target: '' };
            Object.entries({ ...reset, ...preset }).forEach(([name, value]) => {
                const field = form.elements[name];
                if (field && !(field instanceof RadioNodeList)) { field.value = value; }
            });
            schedule();
        });
    });

    refresh();
})();
</script>
@endsection
