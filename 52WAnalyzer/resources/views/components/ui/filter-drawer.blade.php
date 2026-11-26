@props(['id', 'label' => 'Filters'])

<section {{ $attributes->merge(['class' => 'relative']) }} data-filter-drawer>
    <button
        type="button"
        class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 md:hidden"
        aria-controls="{{ $id }}"
        aria-expanded="false"
        data-filter-toggle
    >
        <span aria-hidden="true">☷</span>
        {{ $label }}
    </button>
    <div class="fixed inset-0 z-40 hidden bg-slate-950/50 backdrop-blur-sm md:hidden" data-filter-backdrop></div>
    <div
        id="{{ $id }}"
        data-filter-panel
        class="fixed inset-x-0 bottom-0 z-50 hidden max-h-[85vh] overflow-y-auto rounded-t-3xl border border-slate-200 bg-white p-5 shadow-2xl dark:border-slate-800 dark:bg-slate-900 md:static md:block md:max-h-none md:rounded-2xl md:shadow-none"
        role="region"
        aria-label="{{ $label }}"
    >
        <div class="mb-4 flex items-center justify-between md:hidden">
            <h2 class="text-base font-bold text-slate-900 dark:text-white">{{ $label }}</h2>
            <button type="button" class="rounded-lg px-3 py-2 text-sm font-semibold text-slate-600 dark:text-slate-300" data-filter-close>
                Close
            </button>
        </div>
        {{ $slot }}
    </div>
</section>
