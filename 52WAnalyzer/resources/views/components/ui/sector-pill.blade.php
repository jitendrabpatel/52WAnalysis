@props(['label' => null])

{{-- Always shown next to a stock, so every list looks the same; stocks without an official sector say so. --}}
@if(filled($label) && $label !== 'Unclassified')
    <span {{ $attributes->merge(['class' => 'inline-flex max-w-full items-center rounded-full bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-indigo-700 dark:bg-indigo-500/10 dark:text-indigo-300']) }}>
        <span class="truncate">{{ $label }}</span>
    </span>
@else
    <span {{ $attributes->merge(['class' => 'inline-flex max-w-full items-center rounded-full border border-dashed border-slate-300 px-2.5 py-1 text-[11px] font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400']) }} title="This stock's sector has not been classified yet">
        <span class="truncate">Unclassified</span>
    </span>
@endif
