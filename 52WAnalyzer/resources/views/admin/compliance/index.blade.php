@extends('layouts.app')

@section('title', 'Compliance - InvestingIQ')

@section('content')
<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">SEBI compliance</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">What users may see under SEBI’s Research Analyst rules, and the records kept. The mode and registration details are set in the server’s .env file.</p>
    </header>

    <section class="glass-card space-y-3 rounded-2xl p-5" aria-labelledby="compliance-mode">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="compliance-mode" class="font-extrabold text-slate-900 dark:text-white">Mode in force</h2>
            @if($isRegistered)
                <span class="rounded-full bg-emerald-500/10 px-3 py-1 text-xs font-black text-emerald-700 ring-1 ring-emerald-500/30 dark:text-emerald-300">Registered Research Analyst</span>
            @else
                <span class="rounded-full bg-slate-500/10 px-3 py-1 text-xs font-black text-slate-700 ring-1 ring-slate-500/30 dark:text-slate-300">Analytics (not registered)</span>
            @endif
        </div>
        @if($isRegistered)
            <p class="text-sm text-slate-700 dark:text-slate-300">Onboarded clients see trade plans, grades, ratings and target prices with your disclosures. Each recommendation shown is logged below. Clients onboarded on the current terms: <strong>{{ $clientCount }}</strong>.</p>
        @else
            <p class="text-sm text-slate-700 dark:text-slate-300">
                Users see data, screeners and tools only: no trade plans, grades, ratings, target prices, valuation calls or track records. Trade plans appear only in education examples on data more than {{ config('compliance.education_data_age_days') }} days old. You see everything, marked “internal”.
                @if($mode === 'registered')
                    <strong class="text-rose-700 dark:text-rose-300">COMPLIANCE_MODE is “registered” but the SEBI registration number is missing, so analytics mode stays in force.</strong>
                @endif
            </p>
            <p class="text-xs text-slate-500 dark:text-slate-400">To switch after registration: fill in the details below in .env, then set <code class="font-mono">COMPLIANCE_MODE=registered</code>.</p>
        @endif

        <ul class="divide-y divide-slate-200 text-sm dark:divide-slate-800">
            @foreach($checks as $check)
                <li class="flex flex-wrap items-center justify-between gap-2 py-1.5">
                    <span class="text-slate-800 dark:text-slate-200">{{ $check['label'] }} <code class="ml-1 font-mono text-[11px] text-slate-500">{{ $check['env'] }}</code></span>
                    <span class="text-xs font-bold {{ $check['ok'] ? 'text-emerald-700 dark:text-emerald-300' : 'text-amber-700 dark:text-amber-300' }}">{{ $check['ok'] ? 'Set' : 'Missing' }}</span>
                </li>
            @endforeach
        </ul>
    </section>

    <form method="POST" action="{{ route('admin.compliance.holdings') }}" class="glass-card space-y-2 rounded-2xl p-5">
        @csrf
        @method('PUT')
        <label class="block space-y-1">
            <span class="block font-extrabold text-slate-900 dark:text-white">Stocks you or your associates hold</span>
            <span class="block text-xs text-slate-500 dark:text-slate-400">NSE symbols, separated by commas or spaces. In registered mode every recommendation on these stocks discloses the holding. Keep this current.</span>
            <textarea name="symbols" rows="3" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 font-mono text-sm uppercase dark:border-slate-700 dark:bg-slate-900 dark:text-white" placeholder="RELIANCE, TCS">{{ implode(', ', $heldSymbols) }}</textarea>
        </label>
        <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-bold text-white hover:bg-indigo-500">Save declaration</button>
    </form>

    <section class="glass-card rounded-2xl p-5" aria-labelledby="compliance-log">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="compliance-log" class="font-extrabold text-slate-900 dark:text-white">Recommendation log</h2>
            <a href="{{ route('admin.compliance.export') }}" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-bold text-slate-700 hover:border-indigo-400 dark:border-slate-700 dark:text-slate-200">Download CSV</a>
        </div>
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Every recommendation shown to clients in registered mode, added once and never changed; the hash proves the content. Keep these records for at least five years.</p>
        <div class="mt-3 overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                    <tr><th class="py-2 pr-3">Published</th><th class="py-2 pr-3">Kind</th><th class="py-2 pr-3">Stock</th><th class="py-2 pr-3">Reference</th><th class="py-2 pr-3">Details</th><th class="py-2">Hash</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                    @forelse($logs as $log)
                        @php($details = json_decode($log->payload, true) ?: [])
                        <tr>
                            <td class="py-2 pr-3 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($log->published_at)->timezone('Asia/Kolkata')->format('j M Y, g:i A') }}</td>
                            <td class="py-2 pr-3">{{ $log->kind === 'trade_plan' ? 'Trade plan' : 'Research report' }}</td>
                            <td class="py-2 pr-3 font-mono font-bold">{{ $log->symbol }}</td>
                            <td class="py-2 pr-3 font-mono">{{ $log->reference }}</td>
                            <td class="py-2 pr-3 text-slate-600 dark:text-slate-300">{{ collect($details)->except(['symbol', 'report_generated_at'])->map(fn ($value, $key) => str_replace('_', ' ', $key).': '.(is_scalar($value) ? $value : json_encode($value)))->implode(' · ') }}</td>
                            <td class="py-2 font-mono text-[10px] text-slate-400" title="{{ $log->content_hash }}">{{ substr($log->content_hash, 0, 10) }}…</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-6 text-center text-slate-500">Nothing logged yet. Recommendations are logged in registered mode only.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($logs->hasPages())
            <div class="mt-3">{{ $logs->links() }}</div>
        @endif
    </section>
</div>
@endsection
