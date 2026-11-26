@props(['modules' => [], 'variant' => 'sidebar'])

@php
    $visibleModules = collect($modules)
        ->filter(function (array $module): bool {
            if (($module['auth_only'] ?? false) && ! auth()->check()) {
                return false;
            }

            $user = auth()->user();
            $isAdmin = $user?->isAdmin() ?? false;
            $featureHidden = isset($module['feature']) && app(\App\Services\FeatureAccess::class)->isHiddenFor($module['feature'], $user);

            return $isAdmin || (! ($module['admin_only'] ?? false) && ! $featureHidden);
        })
        ->values();
@endphp

@if($variant === 'mobile')
    <nav aria-label="Primary navigation" class="flex min-w-max items-stretch justify-around gap-1 px-2">
        @foreach($visibleModules->where('mobile', true) as $module)
            @php
                $isActive = request()->routeIs(...$module['active']);
            @endphp
            <a
                href="{{ route($module['route']) }}"
                @if($isActive) aria-current="page" @endif
                class="flex min-w-[4.25rem] shrink-0 flex-col items-center justify-center gap-1 rounded-xl px-2 py-2 text-[10px] font-semibold transition-colors {{ $isActive ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' : 'text-slate-500 hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-slate-800' }}"
            >
                <span aria-hidden="true" class="font-mono text-xs font-bold">{{ $module['icon'] }}</span>
                <span class="whitespace-nowrap">{{ $module['label'] }}</span>
            </a>
        @endforeach
    </nav>
@else
    <nav aria-label="Primary navigation" class="space-y-5">
        @php
            $currentSection = null;
        @endphp
        @foreach($visibleModules as $module)
            @if($currentSection !== $module['section'])
                @php
                    $currentSection = $module['section'];
                @endphp
                <h2 class="app-sidebar-section px-3 text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400 dark:text-slate-500">
                    {{ $currentSection }}
                </h2>
            @endif

            @php
                $isActive = request()->routeIs(...$module['active']);
            @endphp
            <a
                href="{{ route($module['route']) }}"
                title="{{ $module['label'] }}"
                @if($isActive) aria-current="page" @endif
                class="app-sidebar-link group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-semibold transition-colors {{ $isActive ? 'bg-emerald-50 text-emerald-800 ring-1 ring-emerald-200 dark:bg-emerald-500/15 dark:text-emerald-300 dark:ring-emerald-500/25' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-950 dark:text-slate-300 dark:hover:bg-slate-800 dark:hover:text-white' }}"
            >
                <span aria-hidden="true" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-white/70 font-mono text-[10px] font-bold text-slate-500 ring-1 ring-slate-200 group-hover:text-emerald-700 dark:bg-slate-900/70 dark:text-slate-400 dark:ring-slate-700 dark:group-hover:text-emerald-300 {{ $isActive ? 'text-emerald-700 ring-emerald-300 dark:text-emerald-300 dark:ring-emerald-500/40' : '' }}">
                    {{ $module['icon'] }}
                </span>
                <span class="app-sidebar-label min-w-0 truncate">{{ $module['label'] }}</span>
            </a>
        @endforeach
    </nav>
@endif
