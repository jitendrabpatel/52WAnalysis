@props(['lines' => 1, 'label' => 'Loading data'])

<div
    {{ $attributes->merge(['class' => 'space-y-3']) }}
    role="status"
    aria-label="{{ $label }}"
    aria-busy="true"
>
    @for($line = 0; $line < max(1, (int) $lines); $line++)
        <span class="block h-4 animate-pulse rounded-md bg-slate-200 dark:bg-slate-700 {{ $line === (int) $lines - 1 && (int) $lines > 1 ? 'w-3/4' : 'w-full' }}"></span>
    @endfor
    <span class="sr-only">{{ $label }}</span>
</div>
