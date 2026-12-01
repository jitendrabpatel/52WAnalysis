@extends('layouts.app')

@section('title', 'Research report: '.($stock->company_name ?: $stock->symbol).' - InvestingIQ')

@php
    $statusChip = [
        'data' => ['Full data', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'],
        'partial' => ['Partly from data', 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300'],
        'awaiting' => ['Awaiting disclosure', 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'],
    ];
    $checkClasses = [
        'Pass' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
        'Watch' => 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
        'Flag' => 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
    ];
    $calloutClasses = [
        'gold' => 'border-amber-400 bg-amber-50 dark:border-amber-500/50 dark:bg-amber-500/10',
        'positive' => 'border-emerald-400 bg-emerald-50 dark:border-emerald-500/40 dark:bg-emerald-500/10',
        'negative' => 'border-rose-400 bg-rose-50 dark:border-rose-500/40 dark:bg-rose-500/10',
        'neutral' => 'border-slate-300 bg-slate-50 dark:border-slate-700 dark:bg-slate-800/50',
    ];
@endphp

@section('content')
<div class="mx-auto max-w-6xl space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3">
            <a href="{{ route('insights.stock', $stock->symbol) }}" class="text-xs font-bold text-indigo-700 hover:underline dark:text-indigo-300">← 360° report</a>
            @if(($reportsLimit ?? null) !== null)
                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-semibold text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ $reportsRemaining }} of {{ $reportsLimit }} company reports left in {{ now()->format('F') }}</span>
            @endif
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if($report)
                <a href="{{ route('research.download', $stock->symbol) }}" class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-bold text-slate-800 shadow-sm hover:border-indigo-400 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100">⬇ Download Word (.docx)</a>
            @endif
            <form method="POST" action="{{ route('research.generate', $stock->symbol) }}" class="flex items-center gap-2" data-generate-form>
                @csrf
                <label class="flex items-center gap-1.5 text-xs text-slate-600 dark:text-slate-300"><input type="checkbox" name="refresh" value="1" class="rounded"> Re-download financials</label>
                <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow hover:bg-indigo-500 disabled:cursor-progress disabled:opacity-70">{{ $report ? '↻ Regenerate' : 'Generate report' }}</button>
            </form>
        </div>
    </div>

    <x-ui.ai-notice what="This report's summaries, document readings, scores and scenarios are" />

    @if(session('status'))
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm font-semibold text-emerald-800 dark:text-emerald-300" role="status">{{ session('status') }}</div>
    @endif

    @if(! $report)
        <div class="glass-panel rounded-3xl p-8 text-center">
            <h1 class="text-2xl font-black text-slate-900 dark:text-white">{{ $stock->company_name ?: $stock->symbol }}: research report</h1>
            <p class="mx-auto mt-2 max-w-2xl text-sm text-slate-600 dark:text-slate-300">
                A 20-section institutional-style report: financial history, forensic checks, capital allocation, valuation, peers, technicals, scenarios and a scorecard.
                It takes about 10–30 seconds to collect the published financials and prices.
            </p>
            <p class="mt-4 text-xs text-slate-500 dark:text-slate-400">Press <strong>Generate report</strong> above.</p>
        </div>
    @else
        @php
            $cover = $report['cover'];
        @endphp
        <header class="overflow-hidden rounded-3xl border border-amber-400/40 bg-[#1B2A4A] text-white shadow-xl">
            <div class="space-y-2 px-6 pt-6 text-center">
                <div class="text-[11px] font-bold uppercase tracking-[0.3em] text-[#C9A84C]">◆ Equity Research Report ◆</div>
                <h1 class="text-3xl font-black tracking-tight">{{ $report['stock']['name'] }}</h1>
                <div class="text-xs text-slate-300">{{ implode('  ·  ', array_filter(['NSE: '.$report['stock']['symbol'], $report['stock']['isin'] ? 'ISIN '.$report['stock']['isin'] : null, $report['stock']['sector'], $report['stock']['board']])) }}</div>
            </div>
            <div class="mt-5 grid grid-cols-2 border-t border-white/10 sm:grid-cols-3 {{ $report['shows_admin'] && $cover['rating'] ? 'lg:grid-cols-8' : 'lg:grid-cols-5' }}">
                @php
                    $tiles = [['Price', $cover['price'] ? '₹'.number_format($cover['price']) : '—'], ['Market cap', $cover['market_cap_cr'] ? '₹'.number_format($cover['market_cap_cr']).' cr' : '—'], ['P/E', $cover['pe'] ? number_format($cover['pe'], 1).'x' : '—'], ['Score', $cover['overall_score'] !== null ? $cover['overall_score'].' / 10' : '—'], ['Technical', $cover['technical'] ?? '—']];
                    if ($report['shows_admin'] && $cover['rating']) {
                        array_unshift($tiles, ['Rating (admin)', $cover['rating']], ['Fair value (admin)', '₹'.number_format($cover['target'])], ['Upside (admin)', sprintf('%+.1f%%', $cover['upside_pct'])]);
                    }
                @endphp
                @foreach($tiles as [$label, $value])
                    <div class="border-b border-r border-white/10 px-4 py-3 text-center {{ str_contains($label, 'admin') ? 'bg-[#C9A84C]/15' : '' }}">
                        <div class="text-[10px] font-bold uppercase tracking-wider text-[#C9A84C]">{{ $label }}</div>
                        <div class="mt-1 font-mono text-lg font-extrabold">{{ $value }}</div>
                    </div>
                @endforeach
            </div>
            <div class="px-6 py-3 text-center text-[11px] text-slate-300">
                Generated {{ $generatedAt->timezone('Asia/Kolkata')->format('d M Y, H:i') }} · Horizon {{ $cover['horizon'] }} · Risk profile {{ $cover['risk'] }}
                @if($stale) · <span class="font-bold text-amber-300">Older than a week: regenerate for the latest figures</span>@endif
            </div>
        </header>

        @if($reading['reading'])
            <div class="flex items-center gap-3 rounded-2xl border border-indigo-400/40 bg-indigo-50 px-4 py-3 text-sm text-indigo-900 dark:bg-indigo-500/10 dark:text-indigo-200" role="status" data-reading-status data-status-url="{{ route('research.status', $stock->symbol) }}">
                <span class="h-3 w-3 shrink-0 animate-pulse rounded-full bg-indigo-500" aria-hidden="true"></span>
                <span><strong>The AI analyst is at work:</strong> reading the annual report and call transcripts ({{ $reading['done'] }} of {{ $reading['total'] }} done){{ $reading['analysing'] ? ', then writing its analysis' : '' }}. This takes a few minutes; the page updates by itself when it finishes.</span>
            </div>
        @elseif($reading['failed'] !== [])
            <div class="rounded-2xl border border-amber-400/50 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200" role="note">
                Some documents could not be read: {{ implode('; ', $reading['failed']) }}. Those sections link to the documents instead. Regenerate later to try again.
            </div>
        @elseif(! $documentsReadable)
            <div class="rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-xs text-slate-700 dark:border-slate-700 dark:bg-slate-800/50 dark:text-slate-300" role="note">
                Reading annual reports and transcripts needs a language-model key (GROQ_API_KEY). Without it, those sections link to the documents.
            </div>
        @endif

        @if(! empty($report['analyst']))
            <div class="rounded-2xl border border-violet-400/40 bg-violet-50 px-4 py-3 text-xs text-violet-900 dark:bg-violet-500/10 dark:text-violet-200" role="note">
                Sections with a <strong>violet bar</strong> are the AI analyst's view ({{ $report['analyst']['provider'] }}, {{ \Carbon\Carbon::parse($report['analyst']['created_at'])->format('d M Y') }}). Outside facts are tagged <strong>AI knowledge</strong> (from the model's training, may be outdated) or <strong>Web</strong> (found by web search; sources listed at the end). Company figures elsewhere come from published filings.
            </div>
        @endif

        @if($report['is_admin_view'] ?? $report['shows_admin'])
            <div class="rounded-2xl border border-amber-400/50 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200" role="note">
                @if($report['registered'] ?? false)
                    <strong>Admin view.</strong> Gold-marked items (rating, fair value, entry range, position size) are shown to onboarded clients with your Research Analyst disclosures, and logged.
                @else
                    <strong>Internal view.</strong> Gold-marked items (rating, fair value, entry range, position size) and parts marked “Hidden from users” (valuation calls, scenario values, thesis, verdict) are visible to you only: InvestingIQ runs in analytics mode, and giving them to users needs SEBI Research Analyst registration.
                @endif
            </div>
        @endif

        <nav class="glass-panel rounded-2xl p-4" aria-label="Report sections">
            <div class="grid grid-cols-1 gap-1.5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach($report['sections'] as $section)
                    <a href="#section-{{ $section['number'] }}" class="flex items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-xs hover:bg-slate-100 dark:hover:bg-slate-800">
                        <span class="truncate font-semibold text-slate-800 dark:text-slate-200"><span class="font-mono text-[#C9A84C]">{{ $section['number'] }}.</span> {{ $section['title'] }}</span>
                        <span class="shrink-0 rounded-full px-1.5 py-0.5 text-[9px] font-bold {{ $statusChip[$section['status']][1] }}" title="{{ $statusChip[$section['status']][0] }}">{{ $section['status'] === 'data' ? '●' : ($section['status'] === 'partial' ? '◐' : '○') }}</span>
                    </a>
                @endforeach
            </div>
            <p class="mt-2 text-[10px] text-slate-500 dark:text-slate-400">● full data · ◐ partly from data · ○ needs annual reports or call transcripts (linked inside)</p>
        </nav>

        @foreach($report['sections'] as $section)
            <section id="section-{{ $section['number'] }}" class="glass-panel scroll-mt-24 rounded-2xl p-5" aria-labelledby="section-{{ $section['number'] }}-title">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b-2 border-[#C9A84C] pb-2">
                    <h2 id="section-{{ $section['number'] }}-title" class="text-base font-black uppercase tracking-wide text-[#1B2A4A] dark:text-white"><span class="text-[#C9A84C]">{{ $section['number'] }}.</span> {{ $section['title'] }}</h2>
                    <span class="rounded-full px-2 py-0.5 text-[10px] font-bold {{ $statusChip[$section['status']][1] }}">{{ $statusChip[$section['status']][0] }}</span>
                </div>
                <div class="space-y-3">
                    @foreach($section['blocks'] as $block)
                        @php
                            $admin = $block['admin'] ?? false;
                        @endphp
                        <div @class(['rounded-xl border-2 border-dashed border-amber-400/70 p-2' => $admin, 'border-l-4 border-violet-400 pl-3' => ($block['ai'] ?? false) && ! $admin])>
                            @if($admin)<div class="mb-1 text-[10px] font-bold uppercase tracking-wider text-amber-700 dark:text-amber-300">Admin only</div>@endif
                            @if(($block['opinion'] ?? false) && ($report['is_admin_view'] ?? false) && ! ($report['registered'] ?? false))<div class="mb-1 text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Hidden from users (opinion)</div>@endif
                            @if(($block['ai'] ?? false) && $block['type'] === 'heading')<div class="text-[10px] font-bold uppercase tracking-wider text-violet-600 dark:text-violet-300">🤖 Written by the AI analyst: judgement, check before relying on it</div>@endif
                            @switch($block['type'])
                                @case('paragraph')
                                    <p class="text-sm leading-relaxed text-slate-700 dark:text-slate-300">{{ $block['text'] }}</p>
                                    @if(! empty($block['source']))<p class="text-[11px] italic text-slate-500">Source: {{ $block['source'] }}</p>@endif
                                    @break
                                @case('heading')
                                    <h3 class="pt-1 text-sm font-extrabold text-[#1B2A4A] dark:text-slate-100">{{ $block['text'] }}</h3>
                                    @break
                                @case('bullets')
                                    <ul class="space-y-1 text-sm text-slate-700 dark:text-slate-300">
                                        @foreach($block['items'] as $item)<li class="flex gap-2"><span class="text-[#C9A84C]" aria-hidden="true">▸</span><span>{{ $item }}</span></li>@endforeach
                                    </ul>
                                    @break
                                @case('metrics')
                                    <dl class="grid grid-cols-1 gap-x-6 gap-y-1.5 sm:grid-cols-2 lg:grid-cols-3">
                                        @foreach($block['items'] as $item)
                                            <div class="flex items-baseline justify-between gap-3 border-b border-slate-100 py-1 text-xs dark:border-slate-800">
                                                <dt class="text-slate-500 dark:text-slate-400">{{ $item[0] }}</dt>
                                                <dd class="text-right font-mono font-bold text-slate-900 dark:text-white">{{ $item[1] }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                    @break
                                @case('table')
                                    <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-800">
                                        <table class="w-full text-left text-xs tabular-nums">
                                            <thead><tr class="bg-[#1B2A4A] text-[10px] font-bold uppercase tracking-wider text-white">@foreach($block['headers'] as $heading)<th class="whitespace-nowrap px-3 py-2 {{ $loop->first ? '' : 'text-right' }}">{{ $heading }}</th>@endforeach</tr></thead>
                                            <tbody>
                                                @foreach($block['rows'] as $row)
                                                    <tr class="{{ $loop->odd ? '' : 'bg-[#F8F6F0] dark:bg-slate-800/40' }}">
                                                        @foreach($row as $cell)<td class="whitespace-nowrap px-3 py-1.5 {{ $loop->first ? 'font-semibold text-slate-800 dark:text-slate-200' : 'text-right font-mono text-slate-700 dark:text-slate-300' }}">{{ $cell }}</td>@endforeach
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @if(! empty($block['note']))<p class="text-[11px] italic text-slate-500">{{ $block['note'] }}</p>@endif
                                    @break
                                @case('checks')
                                    <ul class="divide-y divide-slate-100 rounded-xl border border-slate-200 dark:divide-slate-800 dark:border-slate-800">
                                        @foreach($block['items'] as $check)
                                            <li class="flex flex-col gap-1 px-3 py-2 text-xs sm:flex-row sm:items-center sm:gap-3">
                                                <span class="w-32 shrink-0 rounded-md px-2 py-0.5 text-center text-[10px] font-bold {{ $checkClasses[$check['status']] ?? 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300' }}">{{ $check['status'] }}</span>
                                                <span class="w-64 shrink-0 font-semibold text-slate-800 dark:text-slate-200">{{ $check['check'] }}</span>
                                                <span class="text-slate-600 dark:text-slate-300">{{ $check['detail'] }} @if(! empty($check['link']))<a href="{{ $check['link'] }}" target="_blank" rel="noopener noreferrer" class="font-semibold text-indigo-600 underline dark:text-indigo-300">Annual report ↗</a>@endif</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                    @break
                                @case('columns')
                                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                        @foreach($block['columns'] as $column)
                                            <div>
                                                <h4 class="text-xs font-extrabold {{ $column['tone'] === 'positive' ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}">{{ $column['title'] }}</h4>
                                                <ul class="mt-1 space-y-1 text-xs text-slate-700 dark:text-slate-300">@foreach($column['items'] as $item)<li>▸ {{ $item }}</li>@endforeach</ul>
                                            </div>
                                        @endforeach
                                    </div>
                                    @if(! empty($block['note']))<p class="text-[11px] italic text-slate-500">{{ $block['note'] }}</p>@endif
                                    @break
                                @case('callout')
                                    <div class="rounded-xl border-l-4 p-3 {{ $calloutClasses[$block['tone']] ?? $calloutClasses['neutral'] }}">
                                        <div class="text-sm font-extrabold text-slate-900 dark:text-white">{{ $block['title'] }}</div>
                                        <p class="mt-1 text-xs text-slate-700 dark:text-slate-300">{{ $block['text'] }}</p>
                                    </div>
                                    @break
                                @case('tagged')
                                    <ul class="space-y-1 text-sm text-slate-700 dark:text-slate-300">
                                        @foreach($block['items'] as $item)
                                            <li class="flex gap-2"><span class="text-[#C9A84C]" aria-hidden="true">▸</span><span>{{ $item['text'] }}
                                                <span class="ml-1 whitespace-nowrap rounded-full px-1.5 py-0.5 text-[9px] font-bold {{ $item['source'] === 'company' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' : ($item['source'] === 'web' ? 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300' : 'bg-violet-100 text-violet-800 dark:bg-violet-500/15 dark:text-violet-300') }}">{{ ['company' => 'Company data', 'web' => 'Web'][$item['source']] ?? 'AI knowledge' }}</span></span></li>
                                        @endforeach
                                    </ul>
                                    @break
                                @case('source')
                                    <p class="text-[11px] italic text-slate-500 dark:text-slate-400">{{ $block['text'] }} @if(! empty($block['url']))<a href="{{ $block['url'] }}" target="_blank" rel="noopener noreferrer" class="font-semibold not-italic text-indigo-600 underline dark:text-indigo-300">Open document ↗</a>@endif</p>
                                    @break
                                @case('awaiting')
                                    <div class="rounded-xl border border-dashed border-slate-300 p-3 text-xs dark:border-slate-700">
                                        <p class="text-slate-600 dark:text-slate-300"><strong class="text-slate-700 dark:text-slate-200">{{ \App\Services\Research\ResearchReportBuilder::AWAITING }}:</strong> {{ $block['text'] }}</p>
                                        @if(! empty($block['links']))
                                            <ul class="mt-2 space-y-1">
                                                @foreach($block['links'] as $link)<li><a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 underline decoration-dotted underline-offset-4 dark:text-indigo-300">↗ {{ \Illuminate\Support\Str::limit($link['title'], 110) }}</a></li>@endforeach
                                            </ul>
                                        @endif
                                    </div>
                                    @break
                            @endswitch
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach

        <section class="glass-panel rounded-2xl p-5 text-xs text-slate-600 dark:text-slate-300" aria-label="Sources and disclosures">
            <h2 class="text-sm font-black uppercase text-[#1B2A4A] dark:text-white">Sources &amp; disclosures</h2>
            <ul class="mt-2 space-y-1">
                @foreach($report['sources'] as $source)
                    <li>▸ {{ $source['name'] }}@if($source['url']) – <a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 underline dark:text-indigo-300">{{ $source['url'] }}</a>@endif</li>
                @endforeach
            </ul>
            @if(($report['registered'] ?? false) && $report['shows_admin'])
                <p class="mt-3 italic">Items marked “{{ \App\Services\Research\ResearchReportBuilder::AWAITING }}” must be checked in the linked primary documents.</p>
            @else
                <p class="mt-3 italic">This report presents published data, calculations and model illustrations for information only. It is not investment advice or a research recommendation. InvestingIQ is not registered with SEBI as a Research Analyst or Investment Adviser. Items marked “{{ \App\Services\Research\ResearchReportBuilder::AWAITING }}” must be checked in the linked primary documents.</p>
            @endif
        </section>
        @if(($report['registered'] ?? false) && $report['shows_admin'])
            <x-compliance.ra-disclosure :symbols="[$stock->symbol]" />
        @endif
    @endif
</div>
@endsection

@push('scripts')
<script>
    // While documents are read in the background, check every 15 seconds and reload when done.
    (() => {
        const banner = document.querySelector('[data-reading-status]');
        if (!banner) { return; }
        const check = async () => {
            try {
                const response = await fetch(banner.dataset.statusUrl, { headers: { Accept: 'application/json' } });
                const payload = await response.json();
                if (payload.data && !payload.data.reading) { window.location.reload(); return; }
            } catch (error) { /* try again next time */ }
            setTimeout(check, 15000);
        };
        setTimeout(check, 15000);
    })();
    document.querySelector('[data-generate-form]')?.addEventListener('submit', (event) => {
        const button = event.target.querySelector('button[type="submit"]');
        button.disabled = true;
        button.textContent = 'Collecting financials and prices… (up to 30 s)';
    });
</script>
@endpush
