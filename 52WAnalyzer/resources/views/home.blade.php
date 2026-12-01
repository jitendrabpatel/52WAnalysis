@extends('layouts.app')

@section('title', 'InvestingIQ - Stock momentum, fund activity and portfolio insight')

@php
    $tiles = [
        ['📈', 'Daily 52-week highs and volume spikes', 'See which stocks made new 52-week highs and which are attracting unusual volume, refreshed from NSE every trading day.'],
        ['🏦', 'What fund houses are buying and selling', 'Click any stock to see which mutual funds added or trimmed it, month by month.'],
        ['🧭', '360° portfolio analyser', 'Trend, deals, filings and news for the stocks you hold, in one report, scanned for you every day.'],
        ['🧮', 'Position sizing and trade journal', 'Work out how much to risk, log your trades and learn from the results.'],
        ['🧪', 'Strategy simulator', 'Test entry, exit and stop-loss ideas on past data before risking real money.'],
        ['🔔', 'Built for busy people', 'Sign in with a fingerprint, Google or a one-time code. Nothing to remember.'],
    ];
    $steps = [
        ['1', 'Create your account', 'Verify your email and mobile number. It takes about a minute.'],
        ['2', "Try everything free for {$trialDays} days", 'Full Pro access. No card needed.'],
        ['3', 'Choose a plan when you are ready', 'Pay online by UPI, card or net banking. Cancel any time.'],
    ];
@endphp

@section('content')
<div class="mx-auto max-w-6xl space-y-16 py-4">

    {{-- Hero --}}
    <section class="space-y-5 text-center">
        <span class="inline-flex items-center gap-1.5 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-3 py-1 text-xs font-extrabold text-emerald-700 dark:text-emerald-400">🎁 {{ $trialDays }}-DAY FREE TRIAL · NO CARD REQUIRED</span>
        <h1 class="mx-auto max-w-4xl text-3xl font-black tracking-tight text-slate-900 dark:text-white sm:text-5xl">
            Know what the market, the funds and your portfolio are <span class="bg-gradient-to-r from-indigo-600 to-emerald-500 bg-clip-text text-transparent">really doing</span>
        </h1>
        <p class="mx-auto max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400 sm:text-base">
            InvestingIQ turns NSE data, mutual-fund holdings, exchange filings and news into clear, factual analytics for Indian investors and traders.
        </p>
        <div class="flex flex-col items-center justify-center gap-3 sm:flex-row">
            <a href="{{ route('register') }}" class="w-full rounded-xl bg-gradient-to-r from-indigo-600 to-emerald-600 px-6 py-3 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:opacity-95 sm:w-auto">🚀 Start my free trial</a>
            <a href="#plans" class="w-full rounded-xl border border-slate-300 bg-white px-6 py-3 text-sm font-bold text-slate-800 shadow-sm transition hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:hover:bg-slate-800 sm:w-auto">See plans and prices</a>
        </div>
        <p class="text-[11px] text-slate-500 dark:text-slate-400">Already a member? <a href="{{ route('login') }}" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">Sign in</a></p>
    </section>

    {{-- What you get --}}
    <section class="space-y-6" aria-labelledby="what-you-get">
        <h2 id="what-you-get" class="text-center text-2xl font-black tracking-tight text-slate-900 dark:text-white">Everything in one place</h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach($tiles as [$icon, $title, $text])
                <div class="glass-panel rounded-2xl border border-slate-200 p-5 dark:border-slate-800">
                    <div class="text-2xl" aria-hidden="true">{{ $icon }}</div>
                    <h3 class="mt-2 text-sm font-extrabold text-slate-900 dark:text-white">{{ $title }}</h3>
                    <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-400">{{ $text }}</p>
                </div>
            @endforeach
        </div>
    </section>

    {{-- How it works --}}
    <section class="space-y-6" aria-labelledby="how-it-works">
        <h2 id="how-it-works" class="text-center text-2xl font-black tracking-tight text-slate-900 dark:text-white">How it works</h2>
        <ol class="grid grid-cols-1 gap-4 md:grid-cols-3">
            @foreach($steps as [$number, $title, $text])
                <li class="glass-panel flex gap-3 rounded-2xl border border-slate-200 p-5 dark:border-slate-800">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-sm font-black text-white">{{ $number }}</span>
                    <div>
                        <h3 class="text-sm font-extrabold text-slate-900 dark:text-white">{{ $title }}</h3>
                        <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-400">{{ $text }}</p>
                    </div>
                </li>
            @endforeach
        </ol>
    </section>

    {{-- Plans --}}
    <section id="plans" class="scroll-mt-24 space-y-8" aria-labelledby="plans-heading">
        <div class="space-y-3 text-center">
            <h2 id="plans-heading" class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">Simple plans, priced in rupees</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">Prices exclude GST. Start free, upgrade when it earns its place.</p>
            <div class="flex items-center justify-center gap-3 pt-1 text-xs font-bold">
                <a href="{{ route('home', ['billing' => 'MONTHLY']) }}#plans" class="rounded-full px-3 py-1 {{ $billing === 'MONTHLY' ? 'bg-indigo-600 text-white' : 'text-slate-500 hover:text-slate-800 dark:hover:text-white' }}">Monthly</a>
                <a href="{{ route('home', ['billing' => 'ANNUAL']) }}#plans" class="rounded-full px-3 py-1 {{ $billing === 'ANNUAL' ? 'bg-indigo-600 text-white' : 'text-slate-500 hover:text-slate-800 dark:hover:text-white' }}">Yearly <span class="ml-1 rounded-full bg-emerald-500 px-1.5 py-0.5 text-[10px] text-white">Save 33%</span></a>
            </div>
        </div>

        <div class="grid grid-cols-1 items-stretch gap-6 lg:grid-cols-3">
            @foreach($plans as $key => $plan)
                @php($price = $billing === 'ANNUAL' ? $plan['annual'] : $plan['monthly'])
                <article class="glass-panel relative flex flex-col justify-between rounded-3xl border p-7 {{ $plan['popular'] ? 'border-2 border-indigo-500 bg-indigo-50/20 shadow-2xl ring-4 ring-indigo-500/10 dark:bg-indigo-950/20' : 'border-slate-200 dark:border-slate-800' }}">
                    @if($plan['popular'])
                        <span class="absolute -top-3.5 left-1/2 -translate-x-1/2 rounded-full bg-gradient-to-r from-indigo-600 to-emerald-500 px-4 py-1 text-xs font-black uppercase tracking-wider text-white shadow-md">⭐ Most popular</span>
                    @endif
                    <div class="space-y-4">
                        <div>
                            <h3 class="text-lg font-black text-slate-900 dark:text-white">{{ $plan['name'] }}</h3>
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $plan['tagline'] }}</p>
                        </div>
                        <div>
                            <span class="text-4xl font-black tracking-tight text-slate-900 dark:text-white">₹{{ number_format($price) }}</span>
                            <span class="text-xs font-semibold text-slate-500">/ {{ $billing === 'ANNUAL' ? 'year' : 'month' }}</span>
                            @if($billing === 'ANNUAL')
                                <div class="text-[11px] font-semibold text-emerald-600 dark:text-emerald-400">About ₹{{ number_format($plan['annual_monthly_equivalent']) }} a month</div>
                            @endif
                        </div>
                        <ul class="space-y-2 text-xs text-slate-700 dark:text-slate-300">
                            @foreach($plan['highlights'] as $line)
                                <li class="flex gap-2"><span class="text-emerald-500" aria-hidden="true">✓</span><span>{{ $line }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                    <div class="mt-6 space-y-2">
                        <a href="{{ route('pricing.checkout', ['tier' => $key, 'billing' => $billing]) }}"
                           class="block rounded-xl px-4 py-3 text-center text-sm font-bold shadow-md transition {{ $plan['popular'] ? 'bg-indigo-600 text-white hover:bg-indigo-500' : 'bg-slate-900 text-white hover:bg-slate-800 dark:bg-white dark:text-slate-900 dark:hover:bg-slate-200' }}">
                            Choose {{ explode(' ', $plan['name'])[0] }}
                        </a>
                    </div>
                </article>
            @endforeach
        </div>
        <p class="text-center text-xs text-slate-500 dark:text-slate-400">
            Not sure yet? <a href="{{ route('register') }}" class="font-bold text-indigo-600 hover:underline dark:text-indigo-400">Start the {{ $trialDays }}-day free trial</a>, then pick a plan.
            <a href="{{ route('pricing.index') }}" class="ml-1 font-bold text-indigo-600 hover:underline dark:text-indigo-400">Compare every feature →</a>
        </p>
    </section>

    {{-- FAQ --}}
    <section class="mx-auto max-w-3xl space-y-3" aria-labelledby="faq">
        <h2 id="faq" class="text-center text-2xl font-black tracking-tight text-slate-900 dark:text-white">Questions</h2>
        @foreach([
            ['Do I need a card for the free trial?', 'No. You only verify your email and mobile number. You are asked to pay only if you decide to continue.'],
            ['What happens when the trial or my plan ends?', 'Your account and portfolio stay safe. Paid tools lock until you renew, and we remind you before that happens.'],
            ['How do I pay?', 'UPI, cards and net banking, through a secure payment gateway. A GST invoice is available for every payment.'],
            ['Is this investment advice?', 'No. InvestingIQ shows data, analytics and summaries for information and education only. It does not tell you to buy or sell, and it is not registered with SEBI as an Investment Adviser or Research Analyst. Please consult a SEBI-registered adviser before investing.'],
        ] as [$question, $answer])
            <details class="glass-panel rounded-2xl border border-slate-200 px-4 py-3 dark:border-slate-800">
                <summary class="cursor-pointer text-sm font-bold text-slate-900 dark:text-white">{{ $question }}</summary>
                <p class="mt-2 text-xs leading-relaxed text-slate-600 dark:text-slate-400">{{ $answer }}</p>
            </details>
        @endforeach
    </section>
</div>
@endsection
