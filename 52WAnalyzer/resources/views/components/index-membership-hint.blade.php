@props(['indices' => []])

@php
    $indexNames = collect($indices)
        ->map(fn ($index) => is_string($index) ? $index : ($index->name ?? null))
        ->filter()
        ->unique()
        ->sort()
        ->values();
@endphp

@if($indexNames->isNotEmpty())
    <span class="block text-[10px] text-slate-500 dark:text-slate-400" title="Nifty Indices: {{ $indexNames->implode(', ') }}">
        Indices: {{ $indexNames->take(3)->implode(', ') }}@if($indexNames->count() > 3) +{{ $indexNames->count() - 3 }}@endif
    </span>
@endif
