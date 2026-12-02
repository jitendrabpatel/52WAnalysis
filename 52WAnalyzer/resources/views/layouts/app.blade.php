<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'InvestingIQ - Intelligent Stock Momentum & Analytics')</title>
    
    <!-- Prevent a theme flash while the application stylesheet loads. -->
    <!-- Display settings (config/display.php): saved on the account when signed in, in this browser otherwise. Light by default. -->
    <script>
        (() => {
            const root = document.documentElement;
            const saved = @json(auth()->user()?->displaySettings());
            let local = {};
            try { local = JSON.parse(localStorage.getItem('display') || '{}') || {}; } catch (error) { local = {}; }
            const prefs = saved ?? { ...local, theme: local.theme ?? (localStorage.getItem('theme') === 'dark' ? 'dark' : 'light') };
            const systemDark = window.matchMedia('(prefers-color-scheme: dark)');
            const applyTheme = () => root.classList.toggle('dark', prefs.theme === 'dark' || (prefs.theme === 'system' && systemDark.matches));

            applyTheme();
            systemDark.addEventListener?.('change', applyTheme);
            Object.entries(prefs).forEach(([key, value]) => root.setAttribute(`data-${key.replace('_', '-')}`, value));
            if (prefs.font === 'readable') {
                const font = document.createElement('link');
                font.rel = 'stylesheet';
                font.href = 'https://fonts.googleapis.com/css2?family=Atkinson+Hyperlegible:wght@400;700&display=swap';
                document.head.append(font);
            }

            window.displayPrefs = prefs;
            window.displayThemeUrl = @json(auth()->check() ? route('settings.display.theme') : null);
        })();
    </script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700&family=Outfit:wght@500;600;700;800;900&family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen flex flex-col antialiased selection:bg-indigo-500 selection:text-white">
    @php
        $modules = config('modules');
    @endphp

    <header class="sticky top-0 z-50 glass-panel border-b border-slate-200 dark:border-slate-800">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex h-16 items-center gap-2 sm:gap-4">
                <button
                    type="button"
                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 lg:hidden"
                    aria-label="Open navigation menu"
                    aria-controls="mobile-nav-drawer"
                    aria-expanded="false"
                    data-drawer-open
                >
                    <span aria-hidden="true" class="text-lg">☰</span>
                </button>
                <button
                    type="button"
                    class="hidden h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 lg:inline-flex"
                    aria-label="Collapse sidebar"
                    aria-expanded="true"
                    data-sidebar-toggle
                >
                    <span aria-hidden="true" class="text-lg">☰</span>
                </button>
                <div class="flex min-w-0 items-center gap-3">
                    <a href="{{ route('dashboard') }}" class="flex items-center space-x-3 group">
                        <div class="relative h-10 w-10 shrink-0 rounded-xl bg-gradient-to-tr from-indigo-600 via-purple-600 to-cyan-400 p-[1.5px] shadow-lg shadow-indigo-500/25 transition-all duration-200 group-hover:scale-105 group-hover:shadow-indigo-500/40">
                            <div class="w-full h-full bg-slate-900 rounded-[10px] flex items-center justify-center overflow-hidden relative">
                                <div class="absolute inset-0 bg-gradient-to-br from-indigo-500/20 to-cyan-500/10"></div>
                                <svg class="w-6 h-6 relative z-10" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <rect x="3" y="14" width="2.5" height="6" rx="1.25" fill="#6366f1" fill-opacity="0.6"/>
                                    <rect x="8.5" y="10" width="2.5" height="10" rx="1.25" fill="#818cf8" fill-opacity="0.8"/>
                                    <rect x="14" y="6" width="2.5" height="14" rx="1.25" fill="#06b6d4" fill-opacity="0.9"/>
                                    <path d="M4 14.5L9.7 10.5L15.2 6.5L20 2" stroke="url(#nav-iq-grad)" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                                    <circle cx="20" cy="2.5" r="2" fill="#22d3ee"/>
                                    <circle cx="20" cy="2.5" r="3.8" stroke="#22d3ee" stroke-opacity="0.5" stroke-width="1"/>
                                    <defs>
                                        <linearGradient id="nav-iq-grad" x1="4" y1="14.5" x2="20" y2="2" gradientUnits="userSpaceOnUse">
                                            <stop stop-color="#818cf8"/>
                                            <stop offset="0.5" stop-color="#a855f7"/>
                                            <stop offset="1" stop-color="#22d3ee"/>
                                        </linearGradient>
                                    </defs>
                                </svg>
                            </div>
                        </div>
                        <div>
                            <span class="text-lg font-extrabold tracking-tight text-slate-900 dark:text-white flex items-center gap-2 font-heading">
                                Investing<span class="text-transparent bg-clip-text bg-gradient-to-r from-indigo-600 via-purple-600 to-cyan-500 dark:from-indigo-400 dark:via-purple-400 dark:to-cyan-400">IQ</span>
                                <span class="hidden rounded-full border border-emerald-500/20 bg-emerald-500/10 px-2 py-0.5 text-[9px] font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-400 sm:inline-flex">NSE Real-Time</span>
                            </span>
                            <span class="hidden text-[11px] font-medium text-slate-500 dark:text-slate-400 sm:block">Algorithmic Momentum &amp; Intelligence</span>
                        </div>
                    </a>
                </div>

                <button
                    type="button"
                    data-modal-open="global-search-dialog"
                    data-global-search-open
                    aria-haspopup="dialog"
                    aria-controls="global-search-dialog"
                    aria-expanded="false"
                    aria-keyshortcuts="Control+K Meta+K"
                    class="mx-4 hidden min-w-0 max-w-sm flex-1 items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-2.5 text-left text-sm text-slate-500 transition hover:border-indigo-400 hover:bg-white dark:border-slate-700 dark:bg-slate-900 dark:text-slate-400 dark:hover:bg-slate-950 lg:flex"
                >
                    <span class="truncate">Search stocks, sectors, and funds...</span>
                    <kbd class="shrink-0 rounded-md border border-slate-200 bg-white px-1.5 py-0.5 text-[10px] font-semibold text-slate-400 dark:border-slate-700 dark:bg-slate-800">Ctrl K</kbd>
                </button>

                <div class="ml-auto flex shrink-0 items-center gap-2">
                    <button
                        id="theme-toggle"
                        type="button"
                        onclick="toggleTheme()"
                        class="rounded-xl border border-slate-200 bg-white/80 p-2 text-slate-600 shadow-sm transition-colors hover:bg-slate-100 dark:border-slate-700/60 dark:bg-slate-800/80 dark:text-amber-400 dark:hover:bg-slate-700/60"
                        title="Toggle Light / Dark Mode"
                        aria-label="Toggle light or dark mode"
                    >
                        <svg id="theme-toggle-light-icon" class="w-4 h-4 hidden dark:block text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z" />
                        </svg>
                        <svg id="theme-toggle-dark-icon" class="w-4 h-4 block dark:hidden text-slate-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z" />
                        </svg>
                    </button>

                    @auth
                        <a href="{{ route('settings.display') }}" class="rounded-xl border border-slate-200 bg-white/80 p-2 text-slate-600 shadow-sm transition-colors hover:bg-slate-100 dark:border-slate-700/60 dark:bg-slate-800/80 dark:text-slate-300 dark:hover:bg-slate-700/60" title="Display settings: text size, font, theme" aria-label="Display settings">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7h16M4 12h10M4 17h7m9-1v4m-2-2h4" /></svg>
                        </a>
                    @endauth
                    <a href="{{ route('pricing.index') }}" class="hidden rounded-lg px-2.5 py-1.5 text-xs font-bold text-slate-700 transition hover:text-indigo-600 dark:text-slate-300 dark:hover:text-indigo-300 sm:inline-block">Plans</a>
                    @auth
                        @php
                            $userBadge = auth()->user()->getTierBadge();
                        @endphp
                        @unless(auth()->user()->isElite())
                            <a href="{{ route('pricing.index') }}" class="hidden items-center gap-1 rounded-xl bg-gradient-to-r from-indigo-600 to-purple-600 px-3 py-1.5 text-xs font-bold text-white shadow-md shadow-indigo-500/20 transition hover:opacity-95 sm:flex">⚡ Upgrade</a>
                        @endunless
                        <a href="{{ route('profile') }}" class="flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-2.5 py-1 shadow-sm transition hover:border-indigo-400 dark:border-slate-700/80 dark:bg-slate-800">
                            <span class="text-[10px] font-black px-1.5 py-0.5 rounded-lg {{ $userBadge['bg'] }}">
                                {{ $userBadge['icon'] }} {{ $userBadge['name'] }}
                            </span>
                            <span class="hidden max-w-[100px] truncate text-xs font-bold text-slate-800 dark:text-slate-200 sm:inline">
                                {{ auth()->user()->name }}
                            </span>
                        </a>
                    @else
                        <a href="{{ route('login') }}" class="px-3 py-1.5 text-xs font-bold text-slate-700 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white rounded-lg transition">
                            Sign In
                        </a>
                        <a href="{{ route('register') }}" class="hidden items-center gap-1 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 px-3.5 py-1.5 text-xs font-bold text-white shadow-md shadow-emerald-500/20 transition hover:from-emerald-500 hover:to-teal-500 sm:flex">
                            <span>🎁</span> Free Trial
                        </a>
                    @endauth

                    @php
                        $sysCalendar = app(\App\Services\TradingCalendarService::class);
                        $sysMarket = $sysCalendar->getMarketStatus();
                        $sysLatestSync = \App\Models\SystemSyncLog::latestSuccessful();
                    @endphp
                    <button
                        type="button"
                        onclick="openSystemSyncModal()"
                        class="hidden items-center gap-1.5 rounded-xl border border-slate-200 bg-white/90 px-3 py-1.5 text-xs font-semibold text-slate-700 shadow-sm transition hover:border-indigo-400 dark:border-slate-700/80 dark:bg-slate-800/90 dark:text-slate-200 dark:hover:border-indigo-500/50 sm:inline-flex"
                        title="View Centralized NSE Data Sync Status"
                    >
                        @if($sysMarket['is_trading_day'])
                            <span class="w-2 h-2 rounded-full {{ $sysMarket['is_open'] ? 'bg-emerald-500 animate-pulse' : 'bg-slate-400' }}"></span>
                        @else
                            <span class="w-2 h-2 rounded-full bg-rose-500"></span>
                        @endif
                        <span class="text-[11px] font-mono text-slate-500 dark:text-slate-400">NSE:</span>
                        <span class="text-xs font-bold text-slate-800 dark:text-slate-200">
                            {{ $sysLatestSync ? $sysLatestSync->trade_date->format('d M') : 'Pending' }}
                        </span>
                        <span class="text-[10px] px-1.5 py-0.5 rounded-md {{ $sysMarket['is_trading_day'] ? ($sysMarket['is_open'] ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300') : 'bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-400' }}">
                            {{ $sysMarket['is_trading_day'] ? ($sysMarket['is_open'] ? 'Live' : 'Closed') : 'Weekend' }}
                        </span>
                    </button>
                </div>
            </div>
            <div class="pb-3 lg:hidden">
                <button
                    type="button"
                    data-modal-open="global-search-dialog"
                    data-global-search-open
                    aria-haspopup="dialog"
                    aria-controls="global-search-dialog"
                    aria-expanded="false"
                    aria-keyshortcuts="Control+K Meta+K"
                    class="inline-flex w-full items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-2.5 text-left text-sm text-slate-500 transition hover:border-indigo-400 hover:bg-white dark:border-slate-700 dark:bg-slate-900 dark:text-slate-400 dark:hover:bg-slate-950"
                >
                    <span>Search stocks, sectors, and funds...</span>
                    <kbd class="shrink-0 rounded-md border border-slate-200 bg-white px-1.5 py-0.5 text-[10px] font-semibold text-slate-400 dark:border-slate-700 dark:bg-slate-800">Ctrl K</kbd>
                </button>
            </div>
        </div>
    </header>

    <aside id="app-sidebar" class="fixed bottom-0 left-0 top-16 z-30 hidden w-64 overflow-y-auto border-r border-slate-200 bg-white/95 transition-[width] dark:border-slate-800 dark:bg-slate-950/95 lg:block">
        <div class="space-y-5 p-4">
            <div class="app-sidebar-section px-3 text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400 dark:text-slate-500">Workspace</div>
            <x-ui.module-navigation :modules="$modules" />
        </div>
    </aside>

    <div id="mobile-nav-drawer" class="fixed inset-0 z-[60] hidden lg:hidden" aria-hidden="true">
        <button type="button" class="absolute inset-0 h-full w-full bg-slate-950/60 backdrop-blur-sm" aria-label="Close navigation menu" data-drawer-close></button>
        <aside data-drawer-panel class="relative z-10 h-full w-[min(20rem,85vw)] -translate-x-full overflow-y-auto border-r border-slate-200 bg-white p-4 shadow-2xl transition-transform dark:border-slate-800 dark:bg-slate-950">
            <div class="mb-6 flex items-center justify-between">
                <a href="{{ route('dashboard') }}" class="font-heading text-lg font-extrabold text-slate-900 dark:text-white">Investing<span class="text-indigo-600 dark:text-cyan-400">IQ</span></a>
                <button type="button" class="rounded-xl border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-600 dark:border-slate-700 dark:text-slate-300" aria-label="Close navigation menu" data-drawer-close>Close</button>
            </div>
            <x-ui.module-navigation :modules="$modules" />
            @auth
                <a href="{{ route('profile') }}" class="mt-6 flex items-center gap-3 rounded-xl border border-slate-200 px-3 py-3 text-sm font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                    <span aria-hidden="true">👤</span> Profile &amp; account
                </a>
                <a href="{{ route('settings.display') }}" class="mt-2 flex items-center gap-3 rounded-xl border border-slate-200 px-3 py-3 text-sm font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                    <span aria-hidden="true">Aa</span> Display settings
                </a>
            @else
                <a href="{{ route('login') }}" class="mt-6 flex items-center gap-3 rounded-xl border border-slate-200 px-3 py-3 text-sm font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                    <span aria-hidden="true">→</span> Sign in
                </a>
            @endauth
        </aside>
    </div>

    <nav class="fixed inset-x-0 bottom-0 z-40 overflow-x-auto border-t border-slate-200 bg-white/95 pb-[env(safe-area-inset-bottom)] shadow-[0_-8px_24px_-18px_rgba(15,23,42,0.35)] backdrop-blur-lg dark:border-slate-800 dark:bg-slate-950/95 md:hidden" aria-label="Quick navigation">
        <x-ui.module-navigation :modules="$modules" variant="mobile" />
    </nav>

    <div id="toast-container" class="pointer-events-none fixed bottom-20 right-5 z-50 flex flex-col space-y-2 md:bottom-5"></div>

    <main id="app-main" class="min-w-0 w-full flex-1 px-4 py-6 pb-24 transition-[padding] sm:px-6 md:pb-6 lg:pl-64">
        <div class="mx-auto w-full max-w-7xl">
        {{-- Password sign-ups confirm their email by code, which starts the free trial. --}}
        @auth
            @if(auth()->user()->email_verified_at === null && ! auth()->user()->isAdmin() && ! request()->routeIs('email.*'))
                <div class="mb-6 flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-amber-300 bg-amber-50 p-4 text-xs font-semibold text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200 sm:text-sm" role="status">
                    <span>📧 Confirm your email address{{ auth()->user()->trial_ends_at === null && auth()->user()->role === 'guest' ? ' to start your 7-day free trial' : '' }}.</span>
                    <a href="{{ route('email.verify') }}" class="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-amber-500">Confirm now</a>
                </div>
            @endif
        @endauth

        <!-- Flash session message -->
        @if(session('success'))
            <div class="mb-6 p-4 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-800 dark:text-emerald-300 text-xs sm:text-sm font-medium flex items-center justify-between shadow-sm">
                <div class="flex items-center space-x-2.5">
                    <svg class="w-5 h-5 text-emerald-500 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
                    </svg>
                    <span>{{ session('success') }}</span>
                </div>
                <button onclick="this.parentElement.remove()" class="text-emerald-500 hover:text-emerald-700 text-sm font-bold">&times;</button>
            </div>
        @endif

        @if(session('error'))
            <div class="mb-6 p-4 rounded-2xl bg-rose-500/10 border border-rose-500/20 text-rose-800 dark:text-rose-300 text-xs sm:text-sm font-medium flex items-center justify-between shadow-sm">
                <div class="flex items-center space-x-2.5">
                    <svg class="w-5 h-5 text-rose-500 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                    </svg>
                    <span>{{ session('error') }}</span>
                </div>
                <button onclick="this.parentElement.remove()" class="text-rose-500 hover:text-rose-700 text-sm font-bold">&times;</button>
            </div>
        @endif

        @if(session('warning'))
            <div class="mb-6 p-4 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-amber-800 dark:text-amber-300 text-xs sm:text-sm font-medium flex items-center justify-between shadow-sm">
                <div class="flex items-center space-x-2.5">
                    <svg class="w-5 h-5 text-amber-500 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span>{{ session('warning') }}</span>
                </div>
                <button onclick="this.parentElement.remove()" class="text-amber-500 hover:text-amber-700 text-sm font-bold">&times;</button>
            </div>
        @endif

        @include('layouts._plan-banner')

        @yield('content')
        </div>
    </main>

    <!-- Footer -->
    <footer id="app-footer" class="border-t border-slate-200 bg-white py-6 pl-0 text-center text-xs text-slate-600 transition-colors dark:border-slate-800/80 dark:bg-slate-950 dark:text-slate-500 lg:pl-64">
        <div class="mx-auto max-w-7xl space-y-3 px-4">
            <div class="flex flex-col items-center justify-between gap-3 sm:flex-row">
                <div class="flex items-center gap-2">
                    <span class="font-extrabold text-slate-900 dark:text-slate-200">Investing<span class="text-indigo-600 dark:text-cyan-400">IQ</span></span> — AI-powered market analytics
                </div>
                <nav class="flex items-center gap-4 text-slate-600 dark:text-slate-400" aria-label="Legal">
                    <a href="{{ route('terms.show') }}" class="font-semibold hover:text-indigo-600 hover:underline dark:hover:text-indigo-300">Terms of use &amp; disclaimer</a>
                    <span aria-hidden="true">•</span>
                    <a href="{{ route('contact.create', ['from' => request()->getRequestUri()]) }}" class="font-semibold hover:text-indigo-600 hover:underline dark:hover:text-indigo-300">Contact us / report an error</a>
                    <span aria-hidden="true">•</span>
                    <span>Data: NSE, BSE, AMFI, fund houses (end of day, may be delayed)</span>
                </nav>
            </div>
            <p class="mx-auto max-w-5xl text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
                <strong class="text-slate-600 dark:text-slate-300">Disclaimer:</strong> {{ config('terms.footer') }}
            </p>
        </div>
    </footer>

    @include('layouts._terms-consent')

    {{-- Progress shown while a slow page is being prepared on the server (see resources/js/app.js). --}}
    <div data-page-progress-bar aria-hidden="true" class="pointer-events-none fixed inset-x-0 top-0 z-[70] hidden h-1 bg-indigo-100/60 dark:bg-slate-800/60">
        <div data-page-progress-fill class="h-full w-0 bg-gradient-to-r from-indigo-500 via-violet-500 to-cyan-400 transition-[width] duration-500 ease-out"></div>
    </div>
    <div data-page-progress-card role="status" aria-live="polite" class="fixed inset-x-4 bottom-6 z-[70] mx-auto hidden max-w-md rounded-2xl border border-indigo-200 bg-white/95 p-4 shadow-2xl backdrop-blur dark:border-indigo-500/30 dark:bg-slate-900/95 sm:bottom-auto sm:top-24">
        <div class="flex items-start gap-3">
            <span aria-hidden="true" class="mt-0.5 inline-block h-5 w-5 shrink-0 animate-spin rounded-full border-2 border-indigo-200 border-t-indigo-600 motion-reduce:animate-none dark:border-slate-700 dark:border-t-indigo-400"></span>
            <div class="min-w-0 flex-1">
                <p data-page-progress-title class="text-sm font-bold text-slate-900 dark:text-white">Preparing the page…</p>
                <p data-page-progress-step class="mt-0.5 text-xs text-slate-600 dark:text-slate-300"></p>
                <div class="mt-3 h-2 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                    <div data-page-progress-card-fill class="h-full w-0 rounded-full bg-gradient-to-r from-indigo-500 to-violet-500 transition-[width] duration-500 ease-out"></div>
                </div>
                <p class="mt-2 flex justify-between text-[11px] text-slate-500 dark:text-slate-400">
                    <span data-page-progress-elapsed>0 s</span>
                    <span data-page-progress-eta></span>
                </p>
            </div>
        </div>
    </div>

    <!-- Global JavaScript for Live Download Triggers & Theme Toggling -->
    <script>
        function showToast(message, type = 'success') {
            const container = document.getElementById('toast-container');
            const toast = document.createElement('div');
            const bgClass = type === 'success' 
                ? 'bg-white dark:bg-slate-900 border-emerald-500/50 text-emerald-800 dark:text-emerald-300' 
                : 'bg-white dark:bg-slate-900 border-rose-500/50 text-rose-800 dark:text-rose-300';
            toast.className = `pointer-events-auto p-4 rounded-xl border shadow-2xl flex items-center space-x-3 transition-all transform translate-y-2 opacity-0 duration-300 ${bgClass}`;
            toast.innerHTML = `
                <div class="text-sm font-medium">${message}</div>
            `;
            container.appendChild(toast);
            setTimeout(() => {
                toast.classList.remove('translate-y-2', 'opacity-0');
            }, 10);
            setTimeout(() => {
                toast.classList.add('opacity-0', 'translate-y-2');
                setTimeout(() => toast.remove(), 300);
            }, 4000);
        }

        // System Centralized Sync Modal Functions
        function openSystemSyncModal() {
            const modal = document.getElementById('system-sync-modal');
            if (modal) {
                modal.classList.remove('hidden');
                refreshSyncStatusModal();
            }
        }

        function closeSystemSyncModal() {
            const modal = document.getElementById('system-sync-modal');
            if (modal) {
                modal.classList.add('hidden');
            }
        }

        async function refreshSyncStatusModal() {
            try {
                const res = await fetch('/api/system/sync-status');
                const json = await res.json();
                if (json.success && json.data) {
                    const d = json.data;
                    const statusText = document.getElementById('sync-modal-market-status');
                    if (statusText) {
                        statusText.innerText = d.market.status_text + (d.market.reason ? ' • ' + d.market.reason : '');
                    }
                    if (d.latest_sync) {
                        const dateEl = document.getElementById('sync-modal-last-date');
                        const timeEl = document.getElementById('sync-modal-last-time');
                        const countEl = document.getElementById('sync-modal-last-counts');
                        const byEl = document.getElementById('sync-modal-last-by');
                        if (dateEl) dateEl.innerText = d.latest_sync.date;
                        if (timeEl) timeEl.innerText = d.latest_sync.synced_at_formatted + ' (' + d.latest_sync.time_ago + ')';
                        if (countEl) countEl.innerText = `${d.latest_sync.records_52wh} 52W Highs | ${d.latest_sync.records_vg} Volume Gainers`;
                        if (byEl) byEl.innerText = d.latest_sync.triggered_by;
                    }
                }
            } catch (e) {
                console.error('Failed to refresh sync status modal:', e);
            }
        }

        async function triggerSystemGlobalSync() {
            const btn = document.getElementById('btn-sync-modal-trigger');
            const icon = document.getElementById('icon-sync-modal-spinner');
            const text = document.getElementById('text-sync-modal-btn');

            if (btn) {
                btn.disabled = true;
                btn.classList.add('opacity-70', 'cursor-not-allowed');
            }
            if (icon) icon.classList.remove('hidden');
            if (text) text.innerText = 'Synchronizing NSE Central Data...';

            try {
                const csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
                const response = await fetch('/api/system/global-sync', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                    },
                    body: JSON.stringify({})
                });

                const data = await response.json();
                if (data.success || data.status === 'SKIPPED_HOLIDAY') {
                    showToast(data.message, data.status === 'SKIPPED_HOLIDAY' ? 'info' : 'success');
                    await refreshSyncStatusModal();
                    if (data.status !== 'SKIPPED_HOLIDAY') {
                        setTimeout(() => window.location.reload(), 1500);
                    }
                } else {
                    showToast(data.message || 'Sync failed', 'error');
                }
            } catch (err) {
                showToast('Failed to trigger synchronization: ' + err.message, 'error');
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.classList.remove('opacity-70', 'cursor-not-allowed');
                }
                if (icon) icon.classList.add('hidden');
                if (text) text.innerText = '⚡ Trigger Central System Sync';
            }
        }

        async function triggerDailyDownload() {
            const btn = document.getElementById('btn-trigger-daily');
            const icon = document.getElementById('icon-download');
            const text = document.getElementById('text-download');
            
            if (btn) {
                btn.disabled = true;
                btn.classList.add('opacity-75', 'cursor-not-allowed');
            }
            if (text) text.innerText = 'Scraping NSE...';
            if (icon) icon.classList.add('animate-spin');

            try {
                const csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
                const response = await fetch('/api/system/global-sync', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                    },
                    body: JSON.stringify({})
                });

                const data = await response.json();
                if (data.success) {
                    showToast(data.message + ' Reloading...', 'success');
                    setTimeout(() => window.location.reload(), 1500);
                } else if (data.status === 'SKIPPED_HOLIDAY') {
                    showToast(data.message, 'info');
                } else {
                    showToast(data.message, 'error');
                }
            } catch (err) {
                showToast('Failed to connect: ' + err.message, 'error');
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.classList.remove('opacity-75', 'cursor-not-allowed');
                }
                if (text) text.innerText = 'NSE Sync';
                if (icon) icon.classList.remove('animate-spin');
            }
        }

        async function triggerVgSnapshot() {
            const btn = document.getElementById('btn-trigger-vg');
            if (btn) {
                btn.disabled = true;
                btn.classList.add('opacity-75');
            }

            try {
                const csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
                const response = await fetch('/api/trigger-vg-snapshot', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                    },
                    body: JSON.stringify({})
                });

                const data = await response.json();
                if (data.success) {
                    showToast(data.message, 'success');
                } else {
                    showToast(data.message, 'error');
                }
            } catch (err) {
                showToast('Failed to snapshot VG: ' + err.message, 'error');
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.classList.remove('opacity-75');
                }
            }
        }
    </script>

    <!-- Centralized System NSE Sync Status & Control Modal -->
    <div id="system-sync-modal" class="hidden fixed inset-0 z-50 overflow-y-auto bg-slate-950/70 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="relative w-full max-w-lg bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-2xl overflow-hidden animate-in fade-in zoom-in-95 duration-200">
            <!-- Modal Header -->
            <div class="px-6 py-4 border-b border-slate-200 dark:border-slate-800 flex items-center justify-between bg-slate-50 dark:bg-slate-800/50">
                <div class="flex items-center gap-2.5">
                    <div class="w-8 h-8 rounded-xl bg-indigo-500/10 dark:bg-indigo-500/20 text-indigo-600 dark:text-indigo-400 flex items-center justify-center font-bold text-base">
                        ⚡
                    </div>
                    <div>
                        <h3 class="text-sm font-bold text-slate-900 dark:text-white">NSE Centralized Data Synchronization</h3>
                        <p class="text-[11px] text-slate-500 dark:text-slate-400">Automated Daily EOD Sync & Holiday Calendar Engine</p>
                    </div>
                </div>
                <button onclick="closeSystemSyncModal()" class="p-1 rounded-lg text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 hover:bg-slate-200/50 dark:hover:bg-slate-800 transition">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <!-- Modal Content -->
            <div class="p-6 space-y-4 text-xs">
                <!-- Market Status Card -->
                <div class="p-4 rounded-xl border border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-800/40">
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Indian Market Session</span>
                        <span class="px-2 py-0.5 rounded-md text-[10px] font-bold {{ $sysMarket['is_trading_day'] ? ($sysMarket['is_open'] ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/80 dark:text-emerald-400 border border-emerald-500/30' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300') : 'bg-rose-50 text-rose-700 dark:bg-rose-950/80 dark:text-rose-400 border border-rose-500/30' }}">
                            {{ $sysMarket['is_trading_day'] ? ($sysMarket['is_open'] ? '● MARKET LIVE' : '● MARKET CLOSED') : '● NON-TRADING DAY' }}
                        </span>
                    </div>
                    <div id="sync-modal-market-status" class="text-xs font-semibold text-slate-800 dark:text-slate-200">
                        {{ $sysMarket['status_text'] }} • {{ $sysMarket['reason'] }}
                    </div>
                </div>

                <!-- Centralized Architecture Highlight -->
                <div class="p-3.5 rounded-xl bg-indigo-50/70 dark:bg-indigo-950/30 border border-indigo-200/60 dark:border-indigo-500/20 flex items-start gap-2.5">
                    <span class="text-base flex-shrink-0">💡</span>
                    <p class="text-[11px] leading-relaxed text-indigo-900 dark:text-indigo-200">
                        <strong>Centralized Once-a-Day Execution:</strong> NSE market data is automatically synced once per trading day upon the <em>first user login</em> or evening batch run. The synced dataset is immediately available across all user accounts with zero redundant scraping.
                    </p>
                </div>

                <!-- Last System Sync Stats -->
                <div class="p-4 rounded-xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-800/60 space-y-2.5">
                    <div class="flex items-center justify-between pb-2 border-b border-slate-100 dark:border-slate-700/60">
                        <span class="text-slate-500 dark:text-slate-400 font-medium">Latest Active Trading Day:</span>
                        <span id="sync-modal-last-date" class="font-bold text-slate-900 dark:text-white font-mono">
                            {{ $sysLatestSync ? $sysLatestSync->trade_date->format('d M Y') : '—' }}
                        </span>
                    </div>
                    <div class="flex items-center justify-between pb-2 border-b border-slate-100 dark:border-slate-700/60">
                        <span class="text-slate-500 dark:text-slate-400 font-medium">Last Synchronized:</span>
                        <span id="sync-modal-last-time" class="font-bold text-slate-800 dark:text-slate-200">
                            {{ $sysLatestSync ? $sysLatestSync->synced_at->timezone('Asia/Kolkata')->format('d M Y, h:i A') . ' (' . $sysLatestSync->synced_at->diffForHumans() . ')' : '—' }}
                        </span>
                    </div>
                    <div class="flex items-center justify-between pb-2 border-b border-slate-100 dark:border-slate-700/60">
                        <span class="text-slate-500 dark:text-slate-400 font-medium">Records Ingested:</span>
                        <span id="sync-modal-last-counts" class="font-bold text-emerald-600 dark:text-emerald-400 font-mono">
                            {{ $sysLatestSync ? "{$sysLatestSync->records_52wh} 52W Highs | {$sysLatestSync->records_vg} Volume Gainers" : '—' }}
                        </span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-slate-500 dark:text-slate-400 font-medium">Trigger Source:</span>
                        <span id="sync-modal-last-by" class="px-2 py-0.5 rounded text-[10px] font-bold bg-slate-100 dark:bg-slate-700 text-slate-700 dark:text-slate-300 font-mono">
                            {{ $sysLatestSync ? $sysLatestSync->triggered_by : 'NONE' }}
                        </span>
                    </div>
                </div>
            </div>

            <!-- Modal Footer -->
            <div class="px-6 py-4 bg-slate-50 dark:bg-slate-800/50 border-t border-slate-200 dark:border-slate-800 flex items-center justify-between">
                <button onclick="closeSystemSyncModal()" class="px-3.5 py-2 rounded-xl text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-800 transition">
                    Close
                </button>
                <button id="btn-sync-modal-trigger" onclick="triggerSystemGlobalSync()" 
                        class="px-4 py-2 rounded-xl text-xs font-bold bg-gradient-to-r from-indigo-600 to-indigo-500 hover:from-indigo-500 hover:to-indigo-400 text-white shadow-md shadow-indigo-500/20 transition flex items-center gap-1.5">
                    <svg id="icon-sync-modal-spinner" class="hidden w-3.5 h-3.5 animate-spin" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                    </svg>
                    <span id="text-sync-modal-btn">⚡ Trigger Central System Sync</span>
                </button>
            </div>
        </div>
    </div>

    <x-ui.modal
        id="global-search-dialog"
        title="Search InvestingIQ"
        description="Search stocks, sectors, mutual-fund schemes and pages. Press Enter to see everything we have on it."
        size="max-w-2xl"
    >
        <form
            action="{{ route('search') }}"
            method="GET"
            role="search"
            data-global-search-form
        >
            <label for="global-search-input" class="sr-only">Search stocks, sectors, or mutual-fund schemes</label>
            <div class="relative">
                <input
                    id="global-search-input"
                    type="search"
                    name="q"
                    autocomplete="off"
                    role="combobox"
                    aria-autocomplete="list"
                    aria-expanded="false"
                    aria-controls="global-search-results"
                    data-global-search-input
                    data-search-endpoint="{{ route('api.instrument-suggestions') }}"
                    placeholder="Type a symbol, company, ISIN, sector, scheme or page..."
                    class="w-full rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 pr-20 text-sm text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-indigo-400 focus:bg-white focus:ring-4 focus:ring-indigo-500/10 dark:border-slate-700 dark:bg-slate-950 dark:text-white"
                >
                <kbd class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 rounded-md border border-slate-200 bg-white px-1.5 py-0.5 text-[10px] font-semibold text-slate-400 dark:border-slate-700 dark:bg-slate-800">Esc</kbd>
            </div>
        </form>
        <p data-global-search-status role="status" aria-live="polite" class="mt-3 text-xs text-slate-500 dark:text-slate-400">Type at least two characters to search.</p>
        <div
            id="global-search-results"
            data-global-search-results
            role="listbox"
            aria-label="Search suggestions"
            aria-busy="false"
            class="mt-3 max-h-[50vh] space-y-1 overflow-y-auto"
        ></div>
        <div class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-slate-200 pt-3 text-[11px] text-slate-500 dark:border-slate-800 dark:text-slate-400">
            <span><kbd class="rounded border border-slate-300 px-1 dark:border-slate-700">↑</kbd> <kbd class="rounded border border-slate-300 px-1 dark:border-slate-700">↓</kbd> Navigate</span>
            <span><kbd class="rounded border border-slate-300 px-1 dark:border-slate-700">Enter</kbd> Open result</span>
            <span><kbd class="rounded border border-slate-300 px-1 dark:border-slate-700">Ctrl K</kbd> Open search</span>
        </div>
    </x-ui.modal>
    @stack('scripts')
    <style>
        table:not(#matrix-table) thead th[data-sort-enabled="true"] {
            cursor: pointer;
            user-select: none;
        }

        table:not(#matrix-table) thead th[data-sort-enabled="true"]:focus-visible {
            outline: 2px solid #6366f1;
            outline-offset: -2px;
        }
    </style>
    <script>
        (() => {
            const sortableValue = (cell) => {
                if (!cell) {
                    return null;
                }

                const rawValue = cell.dataset.sortValue || cell.innerText.trim().replace(/\s+/g, ' ');
                if (!rawValue) {
                    return null;
                }

                const isoDate = rawValue.match(/^\d{4}-\d{2}-\d{2}/);
                const displayDate = rawValue.match(/(?:^|,\s*)(\d{1,2})\s+([A-Za-z]{3})\s+(\d{4})/);
                if (isoDate || displayDate) {
                    const timestamp = Date.parse(isoDate ? isoDate[0] : displayDate[0].replace(/^,\s*/, ''));
                    if (!Number.isNaN(timestamp)) {
                        return { type: 'number', value: timestamp };
                    }
                }

                const numericPrefix = rawValue.match(/^[+-]?\s*[₹$]?\s*\d[\d,]*(?:\.\d+)?\s*%?(?=\s|$)/);
                if (numericPrefix) {
                    const numericValue = numericPrefix[0].replace(/[,\s₹$%]/g, '');
                    return { type: 'number', value: Number(numericValue) };
                }

                return { type: 'text', value: rawValue.toLocaleLowerCase() };
            };

            const sortTable = (table, header, columnIndex) => {
                const direction = header.dataset.sortDirection === 'asc' ? 'desc' : 'asc';
                const multiplier = direction === 'asc' ? 1 : -1;

                Array.from(table.tHead.rows[0].cells).forEach((cell) => {
                    cell.removeAttribute('aria-sort');
                    cell.querySelector('[data-sort-indicator]')?.remove();
                    if (cell.dataset.sortEnabled === 'true') {
                        cell.setAttribute('aria-label', `Sort by ${cell.dataset.sortLabel}`);
                    }
                    if (cell !== header) {
                        cell.dataset.sortDirection = '';
                    }
                });

                header.dataset.sortDirection = direction;
                header.setAttribute('aria-sort', direction === 'asc' ? 'ascending' : 'descending');
                header.setAttribute('aria-label', `Sort by ${header.dataset.sortLabel} ${direction === 'asc' ? 'ascending' : 'descending'}`);
                const indicator = document.createElement('span');
                indicator.dataset.sortIndicator = '';
                indicator.setAttribute('aria-hidden', 'true');
                indicator.className = 'ml-1 text-[10px] opacity-70';
                indicator.textContent = direction === 'asc' ? '↑' : '↓';
                header.appendChild(indicator);

                Array.from(table.tBodies).forEach((body) => {
                    const rows = Array.from(body.rows).map((row, index) => ({
                        row,
                        index,
                        value: sortableValue(row.cells[columnIndex]),
                    }));

                    rows.sort((left, right) => {
                        if (left.value === null) {
                            return right.value === null ? left.index - right.index : 1;
                        }
                        if (right.value === null) {
                            return -1;
                        }

                        let comparison;
                        if (left.value.type === 'number' && right.value.type === 'number') {
                            comparison = left.value.value - right.value.value;
                        } else {
                            comparison = String(left.value.value).localeCompare(String(right.value.value), undefined, {
                                numeric: true,
                                sensitivity: 'base',
                            });
                        }

                        return comparison === 0 ? left.index - right.index : comparison * multiplier;
                    });

                    rows.forEach(({ row }) => body.appendChild(row));
                });
            };

            document.querySelectorAll('table:not(#matrix-table) thead').forEach((head) => {
                const table = head.closest('table');
                const headerRow = head.rows[0];
                if (!table || !headerRow) {
                    return;
                }

                Array.from(headerRow.cells).forEach((header, columnIndex) => {
                    const label = header.innerText.trim().replace(/\s+/g, ' ');
                    if (!label || /^(actions?|operation)$/i.test(label)) {
                        return;
                    }

                    header.dataset.sortLabel = label;
                    header.dataset.sortEnabled = 'true';
                    header.dataset.sortDirection = '';
                    header.tabIndex = 0;
                    header.setAttribute('aria-label', `Sort by ${label}`);
                    if (!header.title) {
                        header.title = 'Click to sort';
                    }
                    const indicator = document.createElement('span');
                    indicator.dataset.sortIndicator = '';
                    indicator.setAttribute('aria-hidden', 'true');
                    indicator.className = 'ml-1 text-[10px] opacity-40';
                    indicator.textContent = '↕';
                    header.appendChild(indicator);

                    header.addEventListener('click', () => sortTable(table, header, columnIndex));
                    header.addEventListener('keydown', (event) => {
                        if (event.key === 'Enter' || event.key === ' ') {
                            event.preventDefault();
                            sortTable(table, header, columnIndex);
                        }
                    });
                });

                const mobileSort = table.closest('[data-data-table]')?.querySelector('[data-table-mobile-sort]');
                if (mobileSort) {
                    Array.from(headerRow.cells).forEach((header, columnIndex) => {
                        if (header.dataset.sortEnabled !== 'true') {
                            return;
                        }

                        const option = document.createElement('option');
                        option.value = String(columnIndex);
                        option.textContent = header.dataset.sortLabel;
                        mobileSort.appendChild(option);
                    });
                    mobileSort.addEventListener('change', () => {
                        const columnIndex = Number(mobileSort.value);
                        const header = headerRow.cells[columnIndex];
                        if (header?.dataset.sortEnabled === 'true') {
                            sortTable(table, header, columnIndex);
                        }
                        mobileSort.value = '';
                    });
                }
            });
        })();
    </script>
    <script>
        (() => {
            document.querySelectorAll('[data-instrument-suggestions]').forEach((input, index) => {
                const suggestionType = input.dataset.instrumentSuggestions;
                let datalist = input.list;

                if (!datalist) {
                    datalist = document.createElement('datalist');
                    datalist.id = `instrument-suggestions-${index}`;
                    document.body.appendChild(datalist);
                    input.setAttribute('list', datalist.id);
                }

                let debounceTimer;
                let activeRequest;

                input.addEventListener('input', () => {
                    window.clearTimeout(debounceTimer);
                    activeRequest?.abort();

                    const term = input.value.trim();
                    if (term.length < 2) {
                        datalist.replaceChildren();
                        return;
                    }

                    debounceTimer = window.setTimeout(async () => {
                        activeRequest = new AbortController();

                        try {
                            const params = new URLSearchParams({ term, type: suggestionType });
                            const response = await fetch(`/api/instrument-suggestions?${params}`, {
                                headers: { Accept: 'application/json' },
                                signal: activeRequest.signal,
                            });

                            if (!response.ok) {
                                throw new Error(`Suggestion request failed with status ${response.status}.`);
                            }

                            const payload = await response.json();
                            datalist.replaceChildren(...payload.suggestions.map((suggestion) => {
                                const option = document.createElement('option');
                                option.value = suggestion.value;
                                option.label = [suggestion.label, suggestion.detail].filter(Boolean).join(' — ');
                                return option;
                            }));
                        } catch (error) {
                            if (error.name !== 'AbortError') {
                                console.error('Unable to load instrument suggestions:', error);
                            }
                        }
                    }, 200);
                });
            });
        })();
    </script>

</body>
</html>
