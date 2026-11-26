@props(['label', 'value', 'description' => null, 'change' => null, 'trend' => 'neutral'])

@php
    $trendClasses = match ($trend) {
        'positive' => 'text-emerald-700 dark:text-emerald-300',
        'negative' => 'text-rose-700 dark:text-rose-300',
        default => 'text-slate-600 dark:text-slate-300',
    };
@endphp

<article {{ $attributes->merge(['class' => 'glass-card min-w-0 rounded-2xl p-4']) }}>
    <p class="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">{{ $label }}</p>
    <div class="mt-2 flex flex-wrap items-baseline gap-x-2 gap-y-1">
        <p class="font-mono text-2xl font-extrabold tabular-nums text-slate-950 dark:text-white">{{ $value }}</p>
        @if($change !== null)
            <span class="text-xs font-bold {{ $trendClasses }}">{{ $change }}</span>
        @endif
    </div>
    @if($description)
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $description }}</p>
    @endif
    {{ $slot }}
</article>
