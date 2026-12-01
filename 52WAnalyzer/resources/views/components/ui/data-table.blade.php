@props([
    'label' => 'Financial data table',
    'caption' => null,
    'exportName' => null,
    // Market data is never downloadable for users (it is what they subscribe to see); their own data is.
    'ownData' => false,
])

@php
    $canExport = $exportName && ($ownData || (auth()->user()?->isAdmin() ?? false));
@endphp

<div data-data-table data-skeleton-region data-export-filename="{{ $exportName }}">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3" data-table-toolbar>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            @if($canExport)
                Export includes rows on this page after filters and sorting.
            @endif
        </p>
        <div class="flex flex-wrap items-end gap-2">
            <label class="flex items-center gap-2 text-xs font-semibold text-slate-600 dark:text-slate-300 md:hidden">
                <span>Sort</span>
                <select
                    data-table-mobile-sort
                    aria-label="Sort {{ $label }}"
                    class="max-w-52 rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-xs text-slate-800 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                >
                    <option value="">Choose a column</option>
                </select>
            </label>
            @if($canExport)
                <button
                    type="button"
                    data-table-export="csv"
                    aria-label="Export {{ $label }} on this page as CSV"
                    class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 shadow-sm transition hover:border-indigo-400 hover:text-indigo-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:border-indigo-500 dark:hover:text-indigo-300"
                >
                    Export CSV
                </button>
                <button
                    type="button"
                    data-table-export="excel"
                    aria-label="Export {{ $label }} on this page as Excel"
                    class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-indigo-500"
                >
                    Export Excel
                </button>
            @endif
        </div>
    </div>
    <div
        {{ $attributes->merge(['class' => 'data-table-region w-full overflow-x-auto rounded-2xl border border-slate-200 dark:border-slate-800 custom-scrollbar']) }}
        role="region"
        aria-label="{{ $label }}"
        tabindex="0"
    >
        <table class="financial-data-table w-full min-w-max text-left text-sm tabular-nums">
            @if($caption)
                <caption class="sr-only">{{ $caption }}</caption>
            @endif
            {{ $slot }}
        </table>
    </div>
</div>
