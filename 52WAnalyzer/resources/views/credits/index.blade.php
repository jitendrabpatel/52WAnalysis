@extends('layouts.app')

@section('title', 'Credits - InvestingIQ')

@section('content')
<div class="space-y-6">
    <div class="glass-panel rounded-3xl p-6">
        <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-center">
            <div>
                <h1 class="font-heading text-2xl font-black tracking-tight text-slate-900 dark:text-white">Credits</h1>
                <p class="mt-1 max-w-2xl text-sm text-slate-600 dark:text-slate-400">
                    Credits pay for Simulation Lab runs. Your plan includes a fresh allowance every month; top up any time if you need more.
                </p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white/80 px-6 py-3 text-center dark:border-slate-700 dark:bg-slate-900/70">
                <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Balance</div>
                <div class="font-mono text-3xl font-extrabold tabular-nums text-slate-900 dark:text-white">{{ $isExempt ? '∞' : number_format($balance) }}</div>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <section class="glass-panel rounded-2xl p-5 lg:col-span-1" aria-label="How credits work">
            <h2 class="text-sm font-bold text-slate-900 dark:text-white">How credits work</h2>
            <ul class="mt-3 space-y-2 text-xs text-slate-600 dark:text-slate-300">
                <li><strong>Monthly allowance:</strong>
                    @foreach($allowances as $tier => $amount) {{ ucfirst(strtolower($tier)) }} {{ $amount }}{{ ! $loop->last ? ' · ' : '' }} @endforeach
                </li>
                <li><strong>A run costs {{ config('credits.cost.base') }}+ credits.</strong> Long date ranges, confluence signals, volume and re-emergence filters, trailing stops and optimizer sweeps add to the price. The exact cost is shown before you run.</li>
                <li><strong>Free:</strong> presets, the live signal preview, re-opening a past run, and re-running identical settings on the same data.</li>
                <li><strong>Never charged:</strong> runs that match no signals.</li>
            </ul>
            <a href="{{ route('simulation-lab.index') }}" class="mt-4 inline-block rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white hover:bg-indigo-500">Open the Simulation Lab</a>
        </section>

        <section class="lg:col-span-2" aria-label="Credit packs">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                @foreach($packs as $key => $pack)
                    <form method="POST" action="{{ route('credits.purchase') }}" class="glass-panel flex flex-col justify-between rounded-2xl p-5">
                        @csrf
                        <input type="hidden" name="pack" value="{{ $key }}">
                        <div>
                            <div class="text-xs font-bold uppercase tracking-wider text-indigo-600 dark:text-indigo-300">{{ $pack['label'] }}</div>
                            <div class="mt-2 font-mono text-3xl font-extrabold tabular-nums text-slate-900 dark:text-white">{{ number_format($pack['credits']) }}</div>
                            <div class="text-xs text-slate-500 dark:text-slate-400">credits · ₹{{ number_format($pack['price'] / $pack['credits'], 2) }} each</div>
                        </div>
                        <button type="submit" @disabled(! $canPurchase)
                                class="mt-4 rounded-xl bg-slate-900 px-4 py-2 text-sm font-bold text-white transition hover:bg-slate-700 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-white dark:text-slate-900">
                            Buy for ₹{{ number_format($pack['price']) }}
                        </button>
                    </form>
                @endforeach
            </div>
            @unless($canPurchase)
                <p class="mt-3 rounded-xl bg-amber-500/10 p-3 text-xs text-amber-900 dark:text-amber-200">
                    Online purchases are not switched on yet. Contact support to add credits to your account.
                </p>
            @endunless
        </section>
    </div>

    <section class="glass-panel rounded-2xl p-5" aria-label="Credit history">
        <h2 class="mb-3 text-sm font-bold text-slate-900 dark:text-white">History</h2>
        @if($ledger->isEmpty())
            <p class="text-sm text-slate-500 dark:text-slate-400">No credit activity yet.</p>
        @else
            <x-ui.data-table :own-data="true" label="Credit history">
                <thead>
                    <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
                        <th class="px-4 py-3">Date</th>
                        <th class="px-4 py-3">Description</th>
                        <th class="px-4 py-3 text-right">Credits</th>
                        <th class="px-4 py-3 text-right">Balance</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                    @foreach($ledger as $entry)
                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                            <td class="px-4 py-3 text-xs" data-label="Date">{{ $entry->created_at->format('d M Y, H:i') }}</td>
                            <td class="px-4 py-3" data-label="Description">{{ $entry->description }}</td>
                            <td class="px-4 py-3 text-right font-mono font-bold tabular-nums {{ $entry->amount >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}" data-label="Credits">{{ $entry->amount >= 0 ? '+' : '' }}{{ $entry->amount }}</td>
                            <td class="px-4 py-3 text-right font-mono tabular-nums" data-label="Balance">{{ number_format($entry->balance_after) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.data-table>
        @endif
    </section>
</div>
@endsection
