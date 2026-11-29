{{-- Terms of use pop-up: shown at the start of every visit until accepted (TermsController). It cannot be dismissed without a choice. --}}
@if(\App\Http\Controllers\TermsController::needsConsent(request()) && ! request()->routeIs('terms.show'))
    <div id="terms-consent" class="fixed inset-0 z-[90] flex items-center justify-center overflow-y-auto bg-slate-950/70 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="terms-consent-title" aria-describedby="terms-consent-summary">
        <section class="my-auto w-full max-w-2xl rounded-3xl border border-slate-200 bg-white shadow-2xl dark:border-slate-700 dark:bg-slate-900">
            <header class="border-b border-slate-200 px-6 py-5 dark:border-slate-800">
                <div class="text-[11px] font-bold uppercase tracking-wider text-indigo-600 dark:text-indigo-300">Before you continue</div>
                <h2 id="terms-consent-title" class="mt-1 text-xl font-black text-slate-900 dark:text-white">Terms of use &amp; disclaimer</h2>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Version {{ config('terms.version') }} · effective {{ config('terms.effective_date') }}</p>
            </header>
            <div class="max-h-[50vh] space-y-3 overflow-y-auto px-6 py-4 text-sm text-slate-700 dark:text-slate-300" id="terms-consent-summary" tabindex="0">
                <p class="font-semibold text-slate-900 dark:text-white">InvestingIQ is an AI-powered information portal. Please read and accept the following:</p>
                <ol class="list-decimal space-y-2 pl-5">
                    @foreach(config('terms.summary') as $point)
                        <li>{{ $point }}</li>
                    @endforeach
                </ol>
                <p class="text-xs text-slate-500 dark:text-slate-400">
                    Read the <a href="{{ route('terms.show') }}" target="_blank" rel="noopener" class="font-semibold text-indigo-600 underline dark:text-indigo-300">full terms of use</a>.
                    Your decision, with the date, time, IP address and browser, is recorded for legal purposes.
                </p>
            </div>
            <div class="flex flex-col gap-3 border-t border-slate-200 px-6 py-4 dark:border-slate-800">
                <form method="POST" action="{{ route('terms.accept') }}" class="space-y-3">
                    @csrf
                    <input type="hidden" name="return" value="{{ request()->getRequestUri() }}">
                    <label class="flex items-start gap-3 text-sm text-slate-800 dark:text-slate-200">
                        <input type="checkbox" name="agree" value="1" required autofocus class="mt-0.5 h-4 w-4 rounded accent-indigo-600">
                        <span>I have read and agree to the terms of use. I understand the content is for information only, may contain AI or data errors, and is not investment advice.</span>
                    </label>
                    @error('agree')<p class="text-xs font-semibold text-rose-600">{{ $message }}</p>@enderror
                    <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow hover:bg-indigo-500">I agree, continue</button>
                </form>
                <form method="POST" action="{{ route('terms.decline') }}">
                    @csrf
                    <button type="submit" class="w-full rounded-xl border border-slate-300 px-4 py-2.5 text-xs font-bold text-slate-600 hover:border-slate-500 dark:border-slate-700 dark:text-slate-300">I do not agree{{ auth()->check() ? ' (sign me out)' : '' }}</button>
                </form>
                @if(session('terms_declined'))
                    <p class="text-center text-xs text-slate-500 dark:text-slate-400">You need to accept the terms to use InvestingIQ.</p>
                @endif
            </div>
        </section>
    </div>
    <script>document.documentElement.classList.add('overflow-hidden');</script>
@endif
