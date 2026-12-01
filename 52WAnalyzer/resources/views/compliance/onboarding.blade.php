@extends('layouts.app')

@section('title', 'Client onboarding - InvestingIQ')

@section('content')
<div class="mx-auto max-w-2xl space-y-5">
    <header>
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">Client onboarding</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">
            Research recommendations are provided by {{ $researchAnalyst['name'] }}, a SEBI Registered Research Analyst (Reg. No. {{ $researchAnalyst['registration_number'] }}). SEBI rules require us to know our clients and to have you accept the terms below before you see recommendations.
        </p>
    </header>

    <section class="glass-card space-y-2 rounded-2xl p-5 text-sm text-slate-700 dark:text-slate-300" aria-labelledby="mitc-title">
        <h2 id="mitc-title" class="font-extrabold text-slate-900 dark:text-white">Most important terms and conditions <span class="text-xs font-semibold text-slate-500">(version {{ $termsVersion }})</span></h2>
        <ol class="list-decimal space-y-1.5 pl-5">
            <li>We provide research and recommendations on listed securities. We do not manage your money, place trades for you or offer portfolio management.</li>
            <li>Investing in the securities market carries risk, including the loss of your capital. Every decision to buy, sell or hold is yours.</li>
            <li>No returns are assured or guaranteed. Report anyone who promises assured returns in our name.</li>
            <li>We will never ask for your trading or bank login details, passwords or OTPs. Never share them.</li>
            <li>Fees follow SEBI’s limits for Research Analysts and the plan you choose; they are not linked to returns or profits.</li>
            <li>Each recommendation states any position we or our associates hold in that security, and other conflicts of interest.</li>
            <li>Parts of our research are prepared with AI tools (language models and rule-based calculations) and are reviewed under the Research Analyst’s responsibility.</li>
            <li>Complaints: write to {{ $researchAnalyst['grievance_email'] ?: $researchAnalyst['compliance_officer']['email'] }}. If not resolved, use SEBI SCORES (<a href="{{ config('compliance.scores_url') }}" target="_blank" rel="noopener" class="underline">{{ config('compliance.scores_url') }}</a>) or online dispute resolution (<a href="{{ config('compliance.odr_url') }}" target="_blank" rel="noopener" class="underline">{{ config('compliance.odr_url') }}</a>).</li>
            <li>The details you give here are used for KYC and regulatory records only, and kept securely.</li>
        </ol>
        <p class="text-xs text-slate-500 dark:text-slate-400">The full <a href="{{ route('terms.show') }}" class="underline">terms of use</a> also apply.</p>
    </section>

    <form method="POST" action="{{ route('client-onboarding.store') }}" class="glass-card space-y-4 rounded-2xl p-5">
        @csrf
        <input type="hidden" name="return" value="{{ $return }}">
        <label class="block space-y-1">
            <span class="block text-xs font-bold text-slate-700 dark:text-slate-300">Full name (as on PAN)</span>
            <input type="text" name="full_name" value="{{ old('full_name', auth()->user()->name) }}" required maxlength="120" autocomplete="name" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            @error('full_name')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
        </label>
        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block space-y-1">
                <span class="block text-xs font-bold text-slate-700 dark:text-slate-300">PAN</span>
                <input type="text" name="pan" value="{{ old('pan') }}" required maxlength="10" placeholder="ABCDE1234F" autocomplete="off" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 font-mono text-sm uppercase dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                @error('pan')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
            </label>
            <label class="block space-y-1">
                <span class="block text-xs font-bold text-slate-700 dark:text-slate-300">Date of birth</span>
                <input type="date" name="date_of_birth" value="{{ old('date_of_birth') }}" required autocomplete="bday" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                @error('date_of_birth')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
            </label>
        </div>
        <label class="flex items-start gap-2 text-sm text-slate-700 dark:text-slate-300">
            <input type="checkbox" name="accept_terms" value="1" required class="mt-1 rounded border-slate-300">
            <span>I have read and accept the most important terms and conditions above.</span>
        </label>
        @error('accept_terms')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
        <label class="flex items-start gap-2 text-sm text-slate-700 dark:text-slate-300">
            <input type="checkbox" name="acknowledge_ai" value="1" required class="mt-1 rounded border-slate-300">
            <span>I understand that parts of the research are prepared with AI tools.</span>
        </label>
        @error('acknowledge_ai')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
        <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-bold text-white shadow hover:bg-indigo-500">Complete onboarding</button>
    </form>
</div>
@endsection
