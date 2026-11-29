@props(['what' => 'Parts of this page are'])

{{-- Shown wherever artificial intelligence writes, summarises or classifies content. --}}
<div {{ $attributes->merge(['class' => 'flex gap-3 rounded-2xl border border-violet-400/40 bg-violet-50 px-4 py-3 text-xs text-violet-900 dark:bg-violet-500/10 dark:text-violet-200']) }} role="note">
    <span class="text-base leading-none" aria-hidden="true">🤖</span>
    <p>
        <strong>AI-generated content.</strong> {{ $what }} produced automatically by software and AI from third-party data and may contain errors or omissions.
        Verify important figures with the original filing or exchange data. For information only; not investment advice.
        <a href="{{ route('terms.show') }}" class="font-semibold underline">Terms</a>
    </p>
</div>
