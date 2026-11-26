@props(['title', 'subtitle' => null, 'badge' => null])

<div class="max-w-md mx-auto py-8">
    <div class="glass-panel p-6 sm:p-8 rounded-3xl border border-slate-200 dark:border-slate-800 shadow-xl space-y-6">
        <div class="text-center space-y-2">
            @if($badge)
                <span class="px-3 py-1 rounded-full text-xs font-extrabold bg-emerald-500/10 text-emerald-700 dark:text-emerald-400 border border-emerald-500/30 inline-flex items-center gap-1.5">{{ $badge }}</span>
            @endif
            <h1 class="text-2xl font-black text-slate-900 dark:text-white tracking-tight font-heading">{{ $title }}</h1>
            @if($subtitle)
                <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed">{{ $subtitle }}</p>
            @endif
        </div>

        {{ $slot }}
    </div>
</div>
