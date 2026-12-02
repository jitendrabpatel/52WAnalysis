@extends('layouts.app')

@section('title', 'Import preview - Data Archives - InvestingIQ')

@section('content')
<div class="mx-auto max-w-4xl space-y-5">
    <a href="{{ route('archives.index') }}" class="text-xs font-bold text-indigo-700 hover:underline dark:text-indigo-300">← Data Archives</a>
    <header>
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">Import preview: {{ \Illuminate\Support\Carbon::parse($date)->format('D, j M Y') }}</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">Nothing has been saved yet. Stocks already stored for this date are kept as they are; only the new ones below are added.</p>
    </header>

    @foreach($parts as $type => $part)
        <section class="glass-card space-y-3 rounded-2xl p-5" aria-labelledby="preview-{{ $type }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="preview-{{ $type }}" class="font-extrabold text-slate-900 dark:text-white">{{ $part['label'] }}</h2>
                <span class="font-mono text-xs text-slate-500">{{ $part['file'] }}</span>
            </div>
            <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                <div><dt class="text-xs text-slate-500">Rows in file</dt><dd class="font-mono text-lg font-black text-slate-900 dark:text-white">{{ $part['total'] }}</dd></div>
                <div><dt class="text-xs text-slate-500">Will be added</dt><dd class="font-mono text-lg font-black text-emerald-700 dark:text-emerald-400">{{ $part['new'] }}</dd></div>
                <div><dt class="text-xs text-slate-500">Already stored (kept)</dt><dd class="font-mono text-lg font-black text-slate-600 dark:text-slate-300">{{ $part['kept'] }}</dd></div>
                <div><dt class="text-xs text-slate-500">Stored for the date now</dt><dd class="font-mono text-lg font-black text-slate-600 dark:text-slate-300">{{ $part['already_stored'] }}</dd></div>
            </dl>

            @if($part['file_date'] && $part['file_date'] !== $date)
                <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900 dark:bg-amber-500/10 dark:text-amber-200" role="alert">
                    ⚠️ The file says it was captured on {{ \Illuminate\Support\Carbon::parse($part['file_date'])->format('j M Y') }}, but you chose {{ \Illuminate\Support\Carbon::parse($date)->format('j M Y') }}. Go back and fix the date if that is wrong.
                </p>
            @endif
            @if($part['unknown'] > 0)
                <p class="text-xs text-slate-600 dark:text-slate-300">{{ $part['unknown'] }} {{ $part['unknown'] === 1 ? 'symbol is' : 'symbols are' }} new to the database and will be added to the stock list.</p>
            @endif
            @if($part['unreadable'] > 0)
                <p class="text-xs text-slate-600 dark:text-slate-300">{{ $part['unreadable'] }} {{ $part['unreadable'] === 1 ? 'row was' : 'rows were' }} skipped (no symbol or no price).</p>
            @endif

            @if($part['sample'] !== [])
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="py-1.5 pr-3">Symbol</th>
                                <th class="py-1.5 pr-3 text-right">Price (₹)</th>
                                <th class="py-1.5 pr-3 text-right">Day change</th>
                                @if($type === '52wh')
                                    <th class="py-1.5 pr-3 text-right">New 52W high (₹)</th>
                                @else
                                    <th class="py-1.5 pr-3 text-right">Volume (shares)</th>
                                    <th class="py-1.5 pr-3 text-right">× 1-week avg</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                            @foreach($part['sample'] as $row)
                                <tr>
                                    <td class="py-1.5 pr-3 font-mono font-bold">{{ $row['symbol'] }}</td>
                                    <td class="py-1.5 pr-3 text-right font-mono">{{ isset($row['ltp']) ? number_format((float) $row['ltp'], 2) : '—' }}</td>
                                    <td class="py-1.5 pr-3 text-right font-mono">{{ isset($row['pChange']) ? sprintf('%+.2f%%', $row['pChange']) : '—' }}</td>
                                    @if($type === '52wh')
                                        <td class="py-1.5 pr-3 text-right font-mono">{{ isset($row['new52WHL']) ? number_format((float) $row['new52WHL'], 2) : '—' }}</td>
                                    @else
                                        <td class="py-1.5 pr-3 text-right font-mono">{{ isset($row['volume']) ? number_format((float) $row['volume']) : '—' }}</td>
                                        <td class="py-1.5 pr-3 text-right font-mono">{{ isset($row['week1volChange']) ? number_format((float) $row['week1volChange'], 2).'×' : '—' }}</td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if($part['new'] > count($part['sample']))
                        <p class="mt-1 text-[11px] text-slate-500">First {{ count($part['sample']) }} of {{ $part['new'] }} new rows.</p>
                    @endif
                </div>
            @endif
        </section>
    @endforeach

    @php($adding = array_sum(array_column($parts, 'new')))
    <div class="flex flex-wrap items-center gap-3">
        @if($adding > 0)
            <form method="POST" action="{{ route('archives.import.store') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <button type="submit" data-loading-label="Importing…" class="rounded-xl bg-emerald-600 px-5 py-2.5 text-sm font-bold text-white shadow hover:bg-emerald-500">Add {{ $adding }} {{ $adding === 1 ? 'row' : 'rows' }} to {{ \Illuminate\Support\Carbon::parse($date)->format('j M Y') }}</button>
            </form>
        @else
            <p class="text-sm font-semibold text-slate-700 dark:text-slate-300">Every stock in the file is already stored for this date, so there is nothing to add.</p>
        @endif
        <a href="{{ route('archives.index') }}" class="rounded-xl px-4 py-2.5 text-sm font-bold text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800">Cancel</a>
    </div>
    <p class="text-[11px] text-slate-500 dark:text-slate-400">This preview is kept for {{ 30 }} minutes.</p>
</div>
@endsection
