@extends('layouts.app')

@section('title', 'Data Archives Manager - InvestingIQ')

@section('content')
<div class="space-y-6">

    <!-- Header Banner -->
    <div class="glass-panel p-6 rounded-3xl bg-gradient-to-r from-cyan-50/80 via-white to-white dark:from-cyan-950/40 dark:via-slate-900 dark:to-slate-900 border border-cyan-200 dark:border-cyan-500/30 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
        <div>
            <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-cyan-500/10 border border-cyan-500/20 text-cyan-700 dark:text-cyan-400 text-xs font-bold uppercase tracking-wider mb-2">
                <span>🗂️</span> Raw Snapshot Vault
            </div>
            <h1 class="text-2xl font-black text-slate-900 dark:text-white tracking-tight">Date-Wise Data Archives</h1>
            <p class="text-sm text-slate-600 dark:text-slate-400 mt-1 max-w-2xl">
                Inspect date-wise downloaded snapshots, view raw JSON feeds from NSE, check historical data integrity, or trigger on-demand algorithmic re-analysis for any trading day.
            </p>
        </div>

        <div class="flex flex-col items-start sm:items-end gap-2">
            <span class="px-3 py-1.5 rounded-xl bg-cyan-500/10 border border-cyan-500/20 text-cyan-700 dark:text-cyan-300 text-xs font-bold font-mono">
                📁 storage/app/archives/
            </span>
            @feature('live_data_triggers')
                <button id="btn-cumulative-archive-update"
                        type="button"
                        onclick="captureCumulativeIntradaySnapshot()"
                        class="px-3 py-2 rounded-xl bg-cyan-600 hover:bg-cyan-500 disabled:opacity-60 text-white text-xs font-bold shadow-sm transition">
                    <span id="text-cumulative-archive-update">Update 52W + Volume (Cumulative)</span>
                </button>
                <span class="text-[11px] text-slate-500 dark:text-slate-400 text-right">
                    Keeps earlier symbols; available once every five minutes.
                </span>
            @else
                <a href="{{ route('pricing.index', ['required_tier' => 'ELITE']) }}"
                   class="text-[11px] font-semibold text-indigo-600 dark:text-indigo-400 hover:underline">
                    Cumulative intraday updates require Elite
                </a>
            @endif
        </div>
    </div>

    <!-- Summary Metric Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="glass-card p-4 rounded-2xl">
            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Total Archived Days</span>
            <div class="mt-2 text-3xl font-extrabold text-slate-900 dark:text-white font-mono">{{ $totalArchives }}</div>
            <div class="text-[11px] text-cyan-600 dark:text-cyan-400 mt-1">Trading session snapshots</div>
        </div>

        <div class="glass-card p-4 rounded-2xl">
            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Verified Complete</span>
            <div class="mt-2 text-3xl font-extrabold text-emerald-600 dark:text-emerald-400 font-mono">{{ $completeArchives }}</div>
            <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">All datasets intact</div>
        </div>

        <div class="glass-card p-4 rounded-2xl">
            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Total 52WH Entries</span>
            <div class="mt-2 text-3xl font-extrabold text-indigo-600 dark:text-indigo-400 font-mono">{{ number_format($totalArchived52wh) }}</div>
            <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">Historical appearance rows</div>
        </div>

        <div class="glass-card p-4 rounded-2xl">
            <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">Total VG Entries</span>
            <div class="mt-2 text-3xl font-extrabold text-amber-600 dark:text-amber-400 font-mono">{{ number_format($totalArchivedVg) }}</div>
            <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">Volume breakout records</div>
        </div>
    </div>

    <!-- Import a missed day from NSE files (admin only) -->
    <details class="glass-card rounded-2xl p-4" @if($errors->hasAny(['trade_date', 'file_52wh', 'file_vg'])) open @endif>
        <summary class="cursor-pointer text-sm font-extrabold text-slate-900 dark:text-white">⬆️ Import a missed day from NSE files</summary>
        <p class="mt-2 text-xs text-slate-600 dark:text-slate-400">
            Forgot to download or sync a day? Upload the NSE 52-week-high and/or volume-gainer file for that date: the JSON the NSE site serves, or its CSV or Excel download. You will see a preview first. Stocks already stored for that date are kept; only missing ones are added, and streaks on later days are recounted.
        </p>
        <form method="POST" action="{{ route('archives.import.preview') }}" enctype="multipart/form-data" class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-4 md:items-end">
            @csrf
            <label class="space-y-1 text-xs font-bold text-slate-600 dark:text-slate-300">
                <span class="block">Trading date</span>
                <input type="date" name="trade_date" value="{{ old('trade_date', now()->subWeekday()->toDateString()) }}" max="{{ now()->toDateString() }}" required class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                @error('trade_date')<span class="block text-rose-600">{{ $message }}</span>@enderror
            </label>
            <label class="space-y-1 text-xs font-bold text-slate-600 dark:text-slate-300">
                <span class="block">52-week highs file</span>
                <input type="file" name="file_52wh" accept=".json,.txt,.csv,.xlsx" class="block w-full text-xs">
                @error('file_52wh')<span class="block text-rose-600">{{ $message }}</span>@enderror
            </label>
            <label class="space-y-1 text-xs font-bold text-slate-600 dark:text-slate-300">
                <span class="block">Volume gainers file</span>
                <input type="file" name="file_vg" accept=".json,.txt,.csv,.xlsx" class="block w-full text-xs">
                @error('file_vg')<span class="block text-rose-600">{{ $message }}</span>@enderror
            </label>
            <button type="submit" data-loading-label="Reading…" class="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow hover:bg-indigo-500">Preview import</button>
        </form>
    </details>

    <!-- Filters, page size and bulk download (admin only) -->
    <div class="glass-card space-y-4 rounded-2xl p-4">
        <form method="GET" action="{{ route('archives.index') }}" class="flex flex-wrap items-end gap-3">
            <label class="space-y-1 text-xs font-bold text-slate-600 dark:text-slate-300">
                <span class="block">From</span>
                <input type="date" name="from" value="{{ $filters['from'] }}" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            </label>
            <label class="space-y-1 text-xs font-bold text-slate-600 dark:text-slate-300">
                <span class="block">To</span>
                <input type="date" name="to" value="{{ $filters['to'] }}" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            </label>
            <label class="space-y-1 text-xs font-bold text-slate-600 dark:text-slate-300">
                <span class="block">Status</span>
                <select name="status" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                    @foreach(['ALL' => 'All', ...$statuses->mapWithKeys(fn ($status) => [$status => ucwords(strtolower(str_replace('_', ' ', $status)))])->all()] as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="space-y-1 text-xs font-bold text-slate-600 dark:text-slate-300">
                <span class="block">Rows per page</span>
                <select name="per_page" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                    @foreach(\App\Http\Controllers\ArchiveController::PAGE_SIZES as $size)
                        <option value="{{ $size }}" @selected($filters['per_page'] === $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow hover:bg-indigo-500">Apply</button>
            <a href="{{ route('archives.index') }}" class="rounded-lg px-3 py-2 text-xs font-bold text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800">Clear</a>
        </form>

        <form id="archives-bulk-form" method="GET" action="{{ route('archives.bulk-download') }}" class="flex flex-wrap items-center gap-3 border-t border-slate-200 pt-4 dark:border-slate-800">
            <span class="text-xs font-black uppercase tracking-wider text-slate-500 dark:text-slate-400">Bulk download (ZIP)</span>
            @foreach(['52wh' => '52W highs', 'vg' => 'Volume gainers', 'bhavcopy' => 'Bhavcopy'] as $type => $label)
                <label class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-700 dark:text-slate-300">
                    <input type="checkbox" name="types[]" value="{{ $type }}" checked class="rounded border-slate-300"> {{ $label }}
                </label>
            @endforeach
            <button type="submit" data-archives-selected disabled class="rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-2 text-xs font-bold text-indigo-700 hover:bg-indigo-100 disabled:cursor-not-allowed disabled:opacity-50 dark:border-indigo-500/40 dark:bg-indigo-500/10 dark:text-indigo-300">
                Download selected (<span data-archives-selected-count>0</span>)
            </button>
            @foreach(array_filter(['status' => $filters['status'], 'from' => $filters['from'], 'to' => $filters['to']]) as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <button type="submit" data-archives-all
                    class="rounded-lg bg-cyan-600 px-3 py-2 text-xs font-bold text-white shadow hover:bg-cyan-500">
                Download all {{ number_format($archives->total()) }} matching day{{ $archives->total() === 1 ? '' : 's' }}
            </button>
        </form>
    </div>

    <!-- Archives Table -->
    <div class="glass-panel rounded-2xl overflow-hidden shadow-xl">
        <x-ui.data-table label="Archived market data" export-name="archives-archived-market-data">
                <thead>
                    <tr class="bg-slate-50 dark:bg-slate-900/90 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:text-slate-400 border-b border-slate-200 dark:border-slate-800">
                        <th class="py-3.5 px-4 w-10">
                            <input type="checkbox" data-archives-check-all aria-label="Select every date on this page" class="rounded border-slate-300">
                        </th>
                        <th class="py-3.5 px-4">Trade Date</th>
                        <th class="py-3.5 px-4">Source</th>
                        <th class="py-3.5 px-4 text-center">52W Highs</th>
                        <th class="py-3.5 px-4 text-center">Volume Gainers</th>
                        <th class="py-3.5 px-4 text-center">Status</th>
                        <th class="py-3.5 px-4">Notes</th>
                        <th class="py-3.5 px-4 text-center">Raw Data Inspector</th>
                        <th class="py-3.5 px-4 text-center">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                    @forelse($archives as $a)
                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40 transition-colors">
                            <td class="py-3 px-4">
                                <input type="checkbox" form="archives-bulk-form" name="dates[]" value="{{ date('Y-m-d', strtotime($a->trade_date)) }}" data-archives-row aria-label="Select {{ date('d M Y', strtotime($a->trade_date)) }}" class="rounded border-slate-300">
                            </td>
                            <td class="py-3 px-4 font-mono font-extrabold text-slate-900 dark:text-white text-base">
                                {{ date('D, d M Y', strtotime($a->trade_date)) }}
                            </td>

                            <td class="py-3 px-4">
                                <span class="px-2 py-0.5 rounded text-xs font-semibold {{ $a->source === 'NSE' ? 'bg-indigo-50 dark:bg-indigo-500/10 text-indigo-700 dark:text-indigo-400 border border-indigo-200 dark:border-indigo-500/20' : 'bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300' }}">
                                    {{ $a->source }}
                                </span>
                            </td>

                            <td class="py-3 px-4 text-center font-mono font-bold text-slate-900 dark:text-white">
                                {{ number_format($a->total_52wh) }}
                            </td>

                            <td class="py-3 px-4 text-center font-mono font-bold text-amber-600 dark:text-amber-400">
                                {{ number_format($a->total_vg) }}
                            </td>

                            <td class="py-3 px-4 text-center">
                                @if($a->status === 'COMPLETE')
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-extrabold bg-emerald-500/10 text-emerald-700 dark:text-emerald-400 border border-emerald-500/20">
                                        COMPLETE
                                    </span>
                                @else
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-amber-500/10 text-amber-700 dark:text-amber-400 border border-amber-500/20">
                                        {{ $a->status }}
                                    </span>
                                @endif
                            </td>

                            <td class="py-3 px-4 text-xs text-slate-500 dark:text-slate-400 max-w-xs truncate">
                                {{ $a->notes ?: 'Archived dataset.' }}
                            </td>

                            <!-- Raw Inspector Buttons -->
                            <td class="py-3 px-4 text-center">
                                <div class="flex flex-col items-center gap-1.5">
                                    <div class="inline-flex items-center gap-1.5">
                                    <button onclick="inspectArchive('{{ date('Y-m-d', strtotime($a->trade_date)) }}', '52wh')" 
                                            class="px-2.5 py-1 rounded text-xs font-bold bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-600/10 dark:hover:bg-indigo-600/30 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-500/20 transition shadow-sm">
                                        52WH JSON
                                    </button>
                                    <button onclick="inspectArchive('{{ date('Y-m-d', strtotime($a->trade_date)) }}', 'vg')" 
                                            class="px-2.5 py-1 rounded text-xs font-bold bg-amber-50 hover:bg-amber-100 dark:bg-amber-600/10 dark:hover:bg-amber-600/30 text-amber-700 dark:text-amber-300 border border-amber-200 dark:border-amber-500/20 transition shadow-sm">
                                        VG JSON
                                    </button>
                                    </div>
                                    <div class="inline-flex flex-wrap justify-center gap-1.5">
                                        <a href="{{ route('archives.download', ['date' => date('Y-m-d', strtotime($a->trade_date)), 'type' => '52wh']) }}"
                                           class="px-2 py-1 rounded text-[10px] font-bold bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-600/10 dark:hover:bg-indigo-600/30 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-500/20 transition">
                                            Download 52WH
                                        </a>
                                        <a href="{{ route('archives.download', ['date' => date('Y-m-d', strtotime($a->trade_date)), 'type' => 'vg']) }}"
                                           class="px-2 py-1 rounded text-[10px] font-bold bg-amber-50 hover:bg-amber-100 dark:bg-amber-600/10 dark:hover:bg-amber-600/30 text-amber-700 dark:text-amber-300 border border-amber-200 dark:border-amber-500/20 transition">
                                            Download VG
                                        </a>
                                        @if($a->raw_file_bhavcopy)
                                            <a href="{{ route('archives.download', ['date' => date('Y-m-d', strtotime($a->trade_date)), 'type' => 'bhavcopy']) }}"
                                               class="px-2 py-1 rounded text-[10px] font-bold bg-slate-100 hover:bg-slate-200 dark:bg-slate-700 dark:hover:bg-slate-600 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-600 transition">
                                                Download Bhavcopy
                                            </a>
                                        @endif
                                    </div>
                                </div>
                            </td>

                            <!-- Action: Re-Analyze -->
                            <td class="py-3 px-4 text-center">
                                <form method="POST" action="{{ route('archives.reanalyze', date('Y-m-d', strtotime($a->trade_date))) }}" class="inline">
                                    @csrf
                                    <button type="submit" class="p-1.5 rounded-lg text-slate-400 hover:text-slate-900 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-slate-700 transition" title="Re-run analysis pipeline">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                        </svg>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="py-12 text-center text-slate-500 dark:text-slate-400">
                                No archives recorded yet. Click "Download NSE" in the top bar to archive today's session!
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.data-table>

        <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 bg-slate-50 dark:bg-slate-900/60 border-t border-slate-200 dark:border-slate-800">
            <p class="text-xs text-slate-600 dark:text-slate-400">
                @if($archives->total() > 0)
                    Showing {{ $archives->firstItem() }}–{{ $archives->lastItem() }} of {{ number_format($archives->total()) }} archived days · page {{ $archives->currentPage() }} of {{ $archives->lastPage() }}
                @else
                    No archived days match these filters.
                @endif
            </p>
            @if($archives->hasPages())
                <div>{{ $archives->onEachSide(1)->links() }}</div>
            @endif
        </div>
    </div>

</div>

<script>
    (() => {
        const rows = () => Array.from(document.querySelectorAll('[data-archives-row]'));
        const all = document.querySelector('[data-archives-check-all]');
        const selectedButton = document.querySelector('[data-archives-selected]');
        const count = document.querySelector('[data-archives-selected-count]');
        const refresh = () => {
            const checked = rows().filter((box) => box.checked).length;
            count.textContent = checked;
            selectedButton.disabled = checked === 0;
            all.checked = checked > 0 && checked === rows().length;
            all.indeterminate = checked > 0 && checked < rows().length;
        };
        all?.addEventListener('change', () => {
            rows().forEach((box) => { box.checked = all.checked; });
            refresh();
        });
        rows().forEach((box) => box.addEventListener('change', refresh));
        // "Download all" sends the filters, not the ticked dates.
        document.querySelector('[data-archives-all]')?.addEventListener('click', () => {
            rows().forEach((box) => { box.disabled = true; });
            window.setTimeout(() => rows().forEach((box) => { box.disabled = false; }), 0);
        });
    })();
</script>

<!-- Modal: Raw JSON / CSV Inspector -->
<div id="modal-inspector" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm p-4 hidden">
    <div class="glass-panel p-6 rounded-3xl max-w-3xl w-full border border-cyan-200 dark:border-cyan-500/30 shadow-2xl flex flex-col max-h-[85vh] bg-white dark:bg-slate-900">
        <div class="flex items-center justify-between pb-3 border-b border-slate-200 dark:border-slate-800">
            <div>
                <h3 id="inspector-title" class="text-base font-bold text-slate-900 dark:text-white font-mono">Raw File Inspector</h3>
                <span id="inspector-subtitle" class="text-xs text-slate-500 dark:text-slate-400">Viewing archived snapshot payload</span>
            </div>
            <div class="flex items-center space-x-2">
                <button onclick="copyInspectorContent()" class="px-3 py-1 bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 text-xs font-bold rounded-lg transition">
                    Copy
                </button>
                <button onclick="document.getElementById('modal-inspector').classList.add('hidden')" class="text-slate-400 hover:text-slate-700 dark:hover:text-white font-bold text-xl px-2">&times;</button>
            </div>
        </div>

        <div class="flex-1 overflow-y-auto mt-4 custom-scrollbar bg-slate-900 dark:bg-slate-950 p-4 rounded-xl border border-slate-700 dark:border-slate-800">
            <pre id="inspector-content" class="text-xs font-mono text-emerald-400 whitespace-pre-wrap">Loading...</pre>
        </div>
    </div>
</div>

@push('scripts')
<script>
    async function inspectArchive(date, type) {
        const modal = document.getElementById('modal-inspector');
        const title = document.getElementById('inspector-title');
        const content = document.getElementById('inspector-content');

        title.innerText = `${type.toUpperCase()} Payload — ${date}`;
        content.innerText = 'Fetching raw archive from disk / DB...';
        modal.classList.remove('hidden');

        try {
            const res = await fetch(`/archives/${date}/raw/${type}`);
            const text = await res.text();
            content.innerText = text;
        } catch (e) {
            content.innerText = 'Error loading file: ' + e.message;
        }
    }

    function copyInspectorContent() {
        const content = document.getElementById('inspector-content').innerText;
        navigator.clipboard.writeText(content);
        showToast('Raw file content copied to clipboard!', 'success');
    }

    async function captureCumulativeIntradaySnapshot() {
        const button = document.getElementById('btn-cumulative-archive-update');
        const buttonText = document.getElementById('text-cumulative-archive-update');
        if (!button || !buttonText) {
            return;
        }

        button.disabled = true;
        buttonText.innerText = 'Capturing NSE snapshots...';

        try {
            const response = await fetch('{{ route('api.archives.intraday-update') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                },
                body: JSON.stringify({}),
            });
            const result = await response.json();

            if (result.success) {
                showToast(result.message, 'success');
                setTimeout(() => window.location.reload(), 1200);
            } else {
                showToast(result.message || 'Intraday snapshot failed.', 'error');
            }
        } catch (error) {
            showToast('Unable to capture the intraday snapshot: ' + error.message, 'error');
        } finally {
            button.disabled = false;
            buttonText.innerText = 'Update 52W + Volume (Cumulative)';
        }
    }
</script>
@endpush
@endsection
