@extends('layouts.app')

@section('title', 'Review your holdings - InvestingIQ')

@section('content')
@php
    $brand = \Illuminate\Support\Str::before($provider->label(), ' (');
    $money = fn (float $value): string => '₹'.number_format($value, 2);
    $statusLabels = ['ready' => ['Ready', 'bg-emerald-500/15 text-emerald-800 dark:text-emerald-300'], 'missing_stock' => ['Not in our database', 'bg-amber-500/15 text-amber-800 dark:text-amber-300'], 'no_price' => ['No price', 'bg-amber-500/15 text-amber-800 dark:text-amber-300']];
@endphp
<div class="mx-auto max-w-5xl space-y-6">
    <div>
        <h1 class="font-heading text-2xl font-black tracking-tight text-slate-900 dark:text-white">Review your {{ $brand }} holdings</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">
            Logged in as <strong>{{ $connection->broker_user_name ?: 'your account' }}</strong> ({{ $connection->broker_user_id }}). Nothing has been added yet.
        </p>
    </div>

    <x-broker-steps :current="4" />

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <x-ui.kpi-card label="Holdings found" :value="count($preview['rows'])" />
        <x-ui.kpi-card label="Ready to import" :value="$preview['importable']" trend="positive" />
        <x-ui.kpi-card label="Cannot import" :value="$preview['unmatched']" :trend="$preview['unmatched'] > 0 ? 'negative' : 'neutral'" />
        <x-ui.kpi-card label="Cost of holdings" :value="$money($preview['invested'])" description="At your average buy price" />
    </div>

    @if($preview['unmatched'] > 0)
        <div role="note" class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs leading-relaxed text-amber-900 dark:text-amber-200">
            <strong>{{ $preview['unmatched'] }} {{ $preview['unmatched'] === 1 ? 'holding is' : 'holdings are' }} not in our stock database</strong> (for example bonds, gold bonds or very new listings), so they will be left out.
            You can add them by hand in the Portfolio page afterwards.
        </div>
    @endif

    @if($preview['importable'] === 0)
        <div class="glass-panel rounded-2xl p-6 text-center text-sm text-slate-600 dark:text-slate-300">
            There is nothing we can import from this account right now.
            <form method="POST" action="{{ route('brokers.destroy', $connection) }}" class="mt-4">
                @csrf
                @method('DELETE')
                <button type="submit" class="rounded-xl border border-slate-300 px-4 py-2 text-sm font-bold text-slate-700 dark:border-slate-700 dark:text-slate-200">Disconnect and go back</button>
            </form>
        </div>
    @else
        <section class="glass-panel rounded-2xl p-5" aria-label="Holdings to import">
            <x-ui.data-table :own-data="true" label="Holdings found at {{ $brand }}">
                <thead>
                    <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
                        <th class="px-4 py-3">Stock</th>
                        <th class="px-4 py-3 text-right">Quantity</th>
                        <th class="px-4 py-3 text-right">Avg. buy price</th>
                        <th class="px-4 py-3 text-right">Cost</th>
                        <th class="px-4 py-3 text-right">Broker price</th>
                        <th class="px-4 py-3 text-center">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                    @foreach($preview['rows'] as $row)
                        <tr class="{{ $row['status'] === 'ready' ? '' : 'opacity-60' }}">
                            <td class="px-4 py-3" data-label="Stock">
                                <div class="font-bold text-slate-900 dark:text-white">{{ $row['name'] }}</div>
                                <div class="font-mono text-[11px] text-slate-500">{{ $row['symbol'] }}</div>
                            </td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Quantity">{{ rtrim(rtrim(number_format($row['quantity'], 4), '0'), '.') }}</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Avg. buy price">{{ $money($row['price']) }}</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Cost">{{ $money($row['invested']) }}</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Broker price">{{ $row['last_price'] > 0 ? $money($row['last_price']) : '—' }}</td>
                            <td class="px-4 py-3 text-center" data-label="Status">
                                <span class="rounded-full px-2 py-0.5 text-[10px] font-extrabold {{ $statusLabels[$row['status']][1] }}">{{ $statusLabels[$row['status']][0] }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.data-table>
        </section>

        <section class="glass-panel flex flex-col gap-4 rounded-2xl p-5 sm:flex-row sm:items-center sm:justify-between">
            <p class="max-w-xl text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                These holdings will be saved in a portfolio called <strong>{{ $preview['portfolio_name'] }}</strong>, one purchase per stock at your average buy price,
                so your gains are measured against what you actually paid.
            </p>
            <div class="flex flex-wrap items-center gap-3">
                <form method="POST" action="{{ route('brokers.sync', $connection) }}">
                    @csrf
                    <button type="submit" data-loading-label="Importing…" class="rounded-xl bg-emerald-600 px-5 py-3 text-sm font-bold text-white shadow-lg shadow-emerald-500/25 transition hover:bg-emerald-500">
                        Import {{ $preview['importable'] }} {{ $preview['importable'] === 1 ? 'holding' : 'holdings' }}
                    </button>
                </form>
                <form method="POST" action="{{ route('brokers.destroy', $connection) }}" onsubmit="return confirm('Cancel? Your broker access will be removed and nothing will be imported.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rounded-xl px-4 py-3 text-sm font-bold text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800">Cancel</button>
                </form>
            </div>
        </section>
    @endif
</div>
@endsection
