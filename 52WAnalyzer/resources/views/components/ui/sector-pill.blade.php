@props(['label'])

<span {{ $attributes->merge(['class' => 'inline-flex max-w-full items-center rounded-full bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-indigo-700 dark:bg-indigo-500/10 dark:text-indigo-300']) }}>
    <span class="truncate">{{ $label }}</span>
</span>
