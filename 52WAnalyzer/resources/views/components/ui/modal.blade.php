@props(['id', 'title', 'description' => null, 'size' => 'max-w-lg'])

@php
    $sizeClasses = match ($size) {
        'max-w-2xl' => 'max-w-2xl',
        'max-w-4xl' => 'max-w-4xl',
        default => 'max-w-lg',
    };
@endphp

<div
    id="{{ $id }}"
    data-ui-modal
    class="fixed inset-0 z-[70] hidden items-center justify-center overflow-y-auto p-4"
    role="dialog"
    aria-modal="true"
    aria-hidden="true"
    aria-labelledby="{{ $id }}-title"
    tabindex="-1"
>
    <button type="button" class="absolute inset-0 h-full w-full bg-slate-950/60 backdrop-blur-sm" aria-label="Close dialog" data-modal-close></button>
    <section {{ $attributes->merge(['class' => 'relative my-auto w-full '.$sizeClasses.' rounded-3xl border border-slate-200 bg-white shadow-2xl dark:border-slate-800 dark:bg-slate-900']) }}>
        <header class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-4 dark:border-slate-800">
            <div>
                <h2 id="{{ $id }}-title" class="text-base font-bold text-slate-900 dark:text-white">{{ $title }}</h2>
                @if($description)
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ $description }}</p>
                @endif
            </div>
            <button type="button" class="rounded-lg p-2 text-slate-500 hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-slate-800" aria-label="Close dialog" data-modal-close>
                <span aria-hidden="true">&times;</span>
            </button>
        </header>
        <div class="p-5">
            {{ $slot }}
        </div>
    </section>
</div>
