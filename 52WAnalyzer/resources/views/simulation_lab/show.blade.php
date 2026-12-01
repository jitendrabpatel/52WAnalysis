@extends('layouts.app')

@section('title', 'Simulation Run #'.$run->id.' - InvestingIQ')

@section('content')
@php
    $summary = $result['summary'];
    $money = fn ($value) => ($value < 0 ? '-' : '').'₹'.number_format(abs($value), 0);
    $signed = fn ($value, $suffix = '') => ($value >= 0 ? '+' : '').$value.$suffix;
    $trend = fn ($value) => $value > 0 ? 'positive' : ($value < 0 ? 'negative' : 'neutral');
    $sweep = $result['sweep'] ?? null;
    $best = $result['best_combination'] ?? null;
    $chips = collect([
        $parameters['universe'].' signals',
        $parameters['from_date'].' → '.$parameters['to_date'],
        'Hold '.$parameters['hold_sessions'].' sessions',
        $parameters['stop_loss_pct'] !== null ? 'SL '.$parameters['stop_loss_pct'].'%' : null,
        $parameters['target_pct'] !== null ? 'Target '.$parameters['target_pct'].'%' : null,
        $parameters['trailing_stop_pct'] !== null ? 'Trailing '.$parameters['trailing_stop_pct'].'%' : null,
        $parameters['min_volume_ratio'] !== null ? 'Volume ≥ '.$parameters['min_volume_ratio'].'× '.$parameters['volume_avg_sessions'].'-session avg' : null,
        $parameters['reemergence_min_gap'] > 0 ? 'Re-emergence ≥ '.$parameters['reemergence_min_gap'].' sessions' : null,
        $parameters['entry_mode'] === 'next_close' ? 'Enter next close' : null,
        '₹'.number_format($parameters['capital']).' per trade',
    ])->filter();
@endphp

<div class="space-y-6">
    <div class="glass-panel rounded-3xl p-6">
        <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-start">
            <div>
                <a href="{{ route('simulation-lab.index') }}" class="text-xs font-semibold text-indigo-600 hover:underline dark:text-indigo-300">← Simulation Lab</a>
                <h1 class="mt-1 font-heading text-2xl font-black tracking-tight text-slate-900 dark:text-white">Simulation run #{{ $run->id }}</h1>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    Run {{ $run->created_at->format('d M Y, H:i') }} · data through {{ $run->data_through?->format('d M Y') ?? 'n/a' }} ·
                    {{ $run->credits_spent > 0 ? $run->credits_spent.' credits used' : 'no credits used' }}
                </p>
                <div class="mt-3 flex flex-wrap gap-1.5">
                    @foreach($chips as $chip)
                        <span class="rounded-full border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300">{{ $chip }}</span>
                    @endforeach
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('simulation-lab.index', $rerunQuery) }}" class="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow hover:bg-indigo-500">Tweak &amp; re-run</a>
                <a href="{{ route('simulation-lab.export', $run) }}" class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-bold text-slate-700 hover:border-indigo-400 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">Export CSV</a>
            </div>
        </div>
    </div>

    @if(($summary['estimated_exits'] ?? 0) > 0 && ($summary['exact_exit_pct'] ?? 100) < 90)
        <div role="note" class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs leading-relaxed text-amber-900 dark:text-amber-200">
            <strong>{{ number_format($summary['estimated_exits']) }} exits used a last-known price</strong> because the stock had no closing price on its exit session. Treat these results with caution.
        </div>
    @endif

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-6">
        <x-ui.kpi-card label="Net P&L" :value="$money($summary['total_pnl'])" :trend="$trend($summary['total_pnl'])" />
        <x-ui.kpi-card label="Return on capital" :value="$signed($summary['roi_pct'], '%')" :trend="$trend($summary['roi_pct'])" description="On capital deployed" />
        <x-ui.kpi-card label="Win rate" :value="$summary['win_rate'].'%'" :description="$summary['wins'].' wins · '.$summary['losses'].' losses'" />
        <x-ui.kpi-card label="Profit factor" :value="$summary['profit_factor']" description="Gross profit ÷ gross loss" />
        <x-ui.kpi-card label="Max drawdown" :value="$money($summary['max_drawdown_amount'])" trend="negative" description="Sum of all trades" />
        <x-ui.kpi-card label="Trades" :value="number_format($summary['closed_trades'])" :description="number_format($summary['open_trades']).' open · '.number_format($summary['no_data_trades']).' no price'" />
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <x-ui.chart-container class="lg:col-span-2" title="Cumulative P&L" description="Realised profit and loss by exit date, summed across every trade." label="Line chart of cumulative profit and loss" height="h-64"
            :chart="['type' => 'line', 'data' => ['labels' => array_column($result['equity_curve'], 0), 'datasets' => [['label' => 'Cumulative P&L (₹)', 'data' => array_column($result['equity_curve'], 1), 'borderColor' => '#6366f1', 'backgroundColor' => '#6366f1', 'pointRadius' => 0, 'borderWidth' => 2, 'tension' => 0.25]]], 'options' => ['plugins' => ['legend' => ['display' => false]]]]" />
        <x-ui.chart-container title="How trades ended" description="Share of closed trades by exit reason." label="Doughnut chart of exit reasons" height="h-64"
            :chart="['type' => 'doughnut', 'data' => ['labels' => array_keys($result['exit_reasons']), 'datasets' => [['data' => array_values($result['exit_reasons']), 'backgroundColor' => ['#6366f1', '#e11d48', '#10b981', '#f59e0b', '#06b6d4']]]]]" />
    </div>

    @if(count($result['monthly']) > 1)
        <x-ui.chart-container title="P&L by month" description="Realised profit and loss grouped by month of exit." label="Bar chart of monthly profit and loss" height="h-52"
            :chart="['type' => 'bar', 'data' => ['labels' => array_keys($result['monthly']), 'datasets' => [['label' => 'P&L (₹)', 'data' => array_column($result['monthly'], 'pnl'), 'backgroundColor' => array_map(fn ($month) => $month['pnl'] >= 0 ? '#10b981' : '#e11d48', array_values($result['monthly']))]]], 'options' => ['plugins' => ['legend' => ['display' => false]]]]" />
    @endif

    @if($sweep)
        <section class="glass-panel rounded-2xl p-5" aria-label="Optimizer results">
            <h2 class="text-sm font-bold text-slate-900 dark:text-white">Optimizer ranking</h2>
            <p class="mb-3 mt-1 text-xs text-slate-500 dark:text-slate-400">
                {{ count($sweep) }} combinations ranked by reward score (return × profit factor × win-rate edge). The best one is shown above.
                A winner here is a hypothesis, not a promise: tuning many settings on one period can overfit.
            </p>
            <x-ui.data-table :own-data="true" label="Optimizer combinations" export-name="simulation-optimizer-{{ $run->id }}">
                <thead>
                    <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
                        <th class="px-4 py-3">Hold</th>
                        <th class="px-4 py-3 text-right">Stop-loss</th>
                        <th class="px-4 py-3 text-right">Target</th>
                        <th class="px-4 py-3 text-right">ROI</th>
                        <th class="px-4 py-3 text-right">Win rate</th>
                        <th class="px-4 py-3 text-right">Profit factor</th>
                        <th class="px-4 py-3 text-right">Max drawdown</th>
                        <th class="px-4 py-3 text-right">Score</th>
                        <th class="px-4 py-3 text-center">Use</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                    @foreach($sweep as $row)
                        @php($isBest = $best && $row['hold'] === $best['hold'] && $row['stop_loss'] === $best['stop_loss'] && $row['target'] === $best['target'])
                        <tr class="{{ $isBest ? 'bg-emerald-500/5' : '' }} hover:bg-slate-50 dark:hover:bg-slate-800/40">
                            <td class="px-4 py-3 font-bold" data-label="Hold">{{ $row['hold'] }} sessions @if($isBest)<span class="ml-1 rounded-full bg-emerald-500/10 px-1.5 py-0.5 text-[10px] font-bold text-emerald-700 dark:text-emerald-300">BEST</span>@endif</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Stop-loss">{{ $row['stop_loss'] !== null ? $row['stop_loss'].'%' : '—' }}</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Target">{{ $row['target'] !== null ? $row['target'].'%' : '—' }}</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums {{ $row['summary']['roi_pct'] >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}" data-label="ROI">{{ $signed($row['summary']['roi_pct'], '%') }}</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Win rate">{{ $row['summary']['win_rate'] }}%</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Profit factor">{{ $row['summary']['profit_factor'] }}</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Max drawdown">{{ $money($row['summary']['max_drawdown_amount']) }}</td>
                            <td class="px-4 py-3 text-right font-mono font-bold tabular-nums" data-label="Score">{{ $row['summary']['reward_score'] }}</td>
                            <td class="px-4 py-3 text-center" data-label="Use">
                                <a class="text-xs font-bold text-indigo-600 hover:underline dark:text-indigo-300"
                                   href="{{ route('simulation-lab.index', array_merge($rerunQuery, ['hold_sessions' => $row['hold'], 'stop_loss_pct' => $row['stop_loss'], 'target_pct' => $row['target'], 'sweep_hold' => '', 'sweep_stop_loss' => '', 'sweep_target' => ''])) }}">Load</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.data-table>
        </section>
    @endif

    <section class="glass-panel rounded-2xl p-5" aria-label="Trade log">
        <h2 class="text-sm font-bold text-slate-900 dark:text-white">Trade log</h2>
        <p class="mb-3 mt-1 text-xs text-slate-500 dark:text-slate-400">
            {{ number_format($result['signal_count']) }} signals traded.
            @if($result['trades_truncated']) Showing the first {{ number_format(count($result['trades'])) }}; statistics above cover all of them. @endif
        </p>
        <x-ui.data-table :own-data="true" label="Simulated trades" export-name="simulation-run-{{ $run->id }}-trades">
            <thead>
                <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
                    <th class="px-4 py-3">Symbol</th>
                    <th class="px-4 py-3">Entry</th>
                    <th class="px-4 py-3 text-right">Entry price</th>
                    <th class="px-4 py-3">Exit</th>
                    <th class="px-4 py-3 text-right">Exit price</th>
                    <th class="px-4 py-3">Reason</th>
                    <th class="px-4 py-3 text-right">P&amp;L (₹)</th>
                    <th class="px-4 py-3 text-right">P&amp;L (%)</th>
                    <th class="px-4 py-3 text-center">Status</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                @foreach($result['trades'] as $trade)
                    @php($pnlClass = ($trade['pnl'] ?? 0) > 0 ? 'text-emerald-600 dark:text-emerald-400' : (($trade['pnl'] ?? 0) < 0 ? 'text-rose-600 dark:text-rose-400' : 'text-slate-500'))
                    <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                        <td class="px-4 py-3 font-bold text-slate-900 dark:text-white" data-label="Symbol">{{ $trade['symbol'] }}</td>
                        <td class="px-4 py-3 text-xs" data-label="Entry">{{ $trade['entry_date'] }}</td>
                        <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Entry price">₹{{ number_format($trade['entry_price'], 2) }}</td>
                        <td class="px-4 py-3 text-xs" data-label="Exit">{{ $trade['exit_date'] ?? '—' }}@if($trade['price_basis'] === 'last_known') <span class="text-amber-600" title="No close on the exit session; last known price used.">≈</span>@endif</td>
                        <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Exit price">{{ $trade['exit_price'] !== null ? '₹'.number_format($trade['exit_price'], 2) : '—' }}</td>
                        <td class="px-4 py-3 text-xs text-slate-500 dark:text-slate-400" data-label="Reason">{{ $trade['exit_reason'] }}</td>
                        <td class="px-4 py-3 text-right font-mono font-bold tabular-nums {{ $pnlClass }}" data-label="P&L (₹)">{{ $trade['pnl'] !== null ? $signed(number_format($trade['pnl'], 2, '.', '')) : '—' }}</td>
                        <td class="px-4 py-3 text-right font-mono font-bold tabular-nums {{ $pnlClass }}" data-label="P&L (%)">{{ $trade['pnl_pct'] !== null ? $signed($trade['pnl_pct'], '%') : '—' }}</td>
                        <td class="px-4 py-3 text-center text-[10px] font-extrabold" data-label="Status">{{ str_replace('_', ' ', $trade['status']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-ui.data-table>
    </section>
</div>
@endsection
