@props(['category' => null, 'sector' => null, 'compact' => false])

{{-- The same two labels next to every stock in the app: its board/market-cap group and its sector. --}}
@if($compact)
    <div {{ $attributes->merge(['class' => 'truncate text-[9px] font-sans font-semibold text-slate-500 dark:text-slate-400']) }}>
        {{ collect([$category, filled($sector) && $sector !== 'Unclassified' ? $sector : 'Unclassified'])->filter()->join(' · ') }}
    </div>
@else
    <div {{ $attributes->merge(['class' => 'flex flex-wrap items-center gap-1']) }}>
        @if(filled($category))
            <x-ui.stock-badge :label="$category" />
        @endif
        <x-ui.sector-pill :label="$sector" />
    </div>
@endif
