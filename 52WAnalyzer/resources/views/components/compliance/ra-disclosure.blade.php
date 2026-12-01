@props(['symbols' => []])

@php
    $ra = config('compliance.research_analyst');
    $held = array_values(array_intersect(array_map('strtoupper', $symbols), app(\App\Services\Compliance::class)->heldSymbols()));
@endphp

{{-- Mandatory disclosures shown with recommendations in registered (SEBI Research Analyst) mode. --}}
<aside class="rounded-2xl border border-slate-200 bg-slate-50 p-4 text-[11px] leading-relaxed text-slate-600 dark:border-slate-700 dark:bg-slate-900/70 dark:text-slate-300" aria-label="Research Analyst disclosures">
    <p class="font-bold text-slate-800 dark:text-slate-100">
        {{ $ra['name'] }} · SEBI Registered Research Analyst · Reg. No. {{ $ra['registration_number'] }}
        @if($ra['bse_enlistment_number']) · BSE Enlistment No. {{ $ra['bse_enlistment_number'] }} @endif
        @if($ra['registration_valid_until']) · Valid until {{ $ra['registration_valid_until'] }} @endif
    </p>
    @if($ra['address'])
        <p>{{ $ra['address'] }}</p>
    @endif
    <p class="mt-1">
        Compliance officer: {{ $ra['compliance_officer']['name'] }}
        @if($ra['compliance_officer']['email']) · {{ $ra['compliance_officer']['email'] }} @endif
        @if($ra['compliance_officer']['phone']) · {{ $ra['compliance_officer']['phone'] }} @endif
        @if($ra['grievance_email']) · Grievances: {{ $ra['grievance_email'] }} @endif
    </p>
    <p class="mt-1">
        Not resolved? Complain on SEBI SCORES (<a href="{{ config('compliance.scores_url') }}" class="underline" rel="noopener" target="_blank">{{ config('compliance.scores_url') }}</a>) or through online dispute resolution (<a href="{{ config('compliance.odr_url') }}" class="underline" rel="noopener" target="_blank">{{ config('compliance.odr_url') }}</a>).
    </p>
    <p class="mt-1">
        <strong>Holdings:</strong>
        @if($held === [])
            The Research Analyst and associates hold no position in the securities shown here.
        @else
            The Research Analyst or associates hold a position in {{ implode(', ', $held) }}.
        @endif
    </p>
    <p class="mt-1"><strong>Use of AI:</strong> parts of this research are prepared with AI tools (language models and rule-based calculations) and reviewed under the Research Analyst’s responsibility. Past performance is not indicative of future results.</p>
    <p class="mt-1 font-semibold">{{ config('compliance.standard_disclaimer') }}</p>
</aside>
