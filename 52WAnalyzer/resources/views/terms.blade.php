@extends('layouts.app')

@section('title', 'Terms of use & disclaimer - InvestingIQ')

@section('content')
<article class="mx-auto max-w-3xl space-y-6">
    <header>
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">Terms of use &amp; disclaimer</h1>
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Version {{ $terms['version'] }} · effective {{ $terms['effective_date'] }}</p>
    </header>

    <div class="rounded-2xl border border-amber-400/50 bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-500/10 dark:text-amber-200" role="note">
        <strong>In short:</strong> InvestingIQ is an AI-powered information portal. Its content is for information and education only, may contain errors, and is not investment advice. We are not SEBI-registered advisers. You are responsible for your own investment decisions.
    </div>

    @foreach($terms['sections'] as $title => $paragraphs)
        <section class="glass-panel rounded-2xl p-5">
            <h2 class="text-base font-extrabold text-slate-900 dark:text-white">{{ $loop->iteration }}. {{ $title }}</h2>
            <div class="mt-2 space-y-2 text-sm leading-relaxed text-slate-700 dark:text-slate-300">
                @foreach($paragraphs as $paragraph)
                    <p>{{ $paragraph }}</p>
                @endforeach
            </div>
        </section>
    @endforeach

    @if(\App\Http\Controllers\TermsController::needsConsent(request()))
        <form method="POST" action="{{ route('terms.accept') }}" class="glass-card space-y-3 rounded-2xl p-5">
            @csrf
            <input type="hidden" name="return" value="{{ route('home') }}">
            <label class="flex items-start gap-3 text-sm text-slate-800 dark:text-slate-200">
                <input type="checkbox" name="agree" value="1" required class="mt-0.5 h-4 w-4 rounded accent-indigo-600">
                <span>I have read and agree to these terms of use.</span>
            </label>
            @error('agree')<p class="text-xs font-semibold text-rose-600">{{ $message }}</p>@enderror
            <button type="submit" class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white shadow hover:bg-indigo-500">I agree, continue</button>
        </form>
    @else
        <p class="text-sm text-emerald-700 dark:text-emerald-300">✓ You have accepted these terms for this visit.</p>
    @endif
</article>
@endsection
