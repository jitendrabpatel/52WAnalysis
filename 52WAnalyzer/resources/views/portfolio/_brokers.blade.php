@php
    $featureAccess = app(\App\Services\FeatureAccess::class);
    $canSyncBrokers = $featureAccess->allows('broker_sync', auth()->user());
    $showBrokerPanel = $canSyncBrokers || ! $featureAccess->isHiddenFor('broker_sync', auth()->user());
    $isAdminUser = auth()->user()?->isAdmin();
@endphp

@if($showBrokerPanel)
<section class="glass-panel rounded-2xl p-5" aria-label="Broker connections">
    <div class="flex flex-col gap-2 lg:flex-row lg:items-start lg:justify-between">
        <div>
            <h2 class="text-sm font-bold text-slate-900 dark:text-white">Broker connections</h2>
            <p class="mt-1 max-w-3xl text-xs leading-relaxed text-slate-600 dark:text-slate-400">
                Import your holdings straight from your broker. You log in on <strong>your broker's own website</strong>, so we never see or store your broker password.
                We only read your holdings and never place orders. The access token is stored encrypted, and brokers expire it every morning, so reconnect once a day to keep syncing.
            </p>
        </div>
        <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1 text-[11px] font-bold text-emerald-700 dark:text-emerald-300">
            <span aria-hidden="true">🔒</span> Secure broker login
        </span>
    </div>

    @if(session('broker_done'))
        <div role="status" class="mt-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4">
            <div class="flex items-start gap-3">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-sm font-bold text-white">✓</span>
                <div>
                    <h3 class="text-sm font-extrabold text-emerald-900 dark:text-emerald-200">You are all set. Your {{ session('broker_done') }} portfolio is ready.</h3>
                    <ul class="mt-1.5 space-y-1 text-xs text-emerald-900/80 dark:text-emerald-200/80">
                        <li>• Scroll down to see your holdings, allocation, sector mix and stock signals.</li>
                        <li>• It refreshes automatically each evening. If the login has expired, press <strong>Reconnect</strong> below.</li>
                    </ul>
                </div>
            </div>
        </div>
    @endif

    @unless($canSyncBrokers)
        <div class="mt-4 rounded-xl border border-indigo-500/30 bg-indigo-500/10 p-4 text-sm text-indigo-900 dark:text-indigo-200">
            Broker portfolio sync is part of the <strong>Pro</strong> plan.
            <a href="{{ route('pricing.index', ['required_tier' => 'PRO']) }}" class="font-bold underline">See plans →</a>
        </div>
    @else
        @if($brokerConnections->isEmpty())
            <div class="mt-4 flex flex-col items-start gap-3 rounded-xl border border-cyan-500/30 bg-cyan-500/5 p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h3 class="text-sm font-extrabold text-slate-900 dark:text-white">Add your portfolio in 4 easy steps</h3>
                    <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">Choose your broker, give permission, log in at the broker, then review and confirm.</p>
                </div>
                <a href="{{ route('brokers.index') }}" class="shrink-0 rounded-xl bg-cyan-600 px-5 py-2.5 text-sm font-bold text-white shadow-lg shadow-cyan-500/25 transition hover:bg-cyan-500">Start adding my portfolio →</a>
            </div>
        @endif

        <div class="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
            @foreach($brokerProviders as $key => $provider)
                @php($connections = $brokerConnections->where('provider', $key))
                <article class="rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="text-sm font-bold text-slate-900 dark:text-white">{{ $provider->label() }}</h3>
                        @if($provider->isConfigured())
                            <a href="{{ route('brokers.start', $key) }}"
                               class="rounded-lg bg-cyan-600 px-3 py-1.5 text-xs font-bold text-white transition hover:bg-cyan-500">
                                {{ $connections->isEmpty() ? 'Connect' : 'Connect another account' }}
                            </a>
                        @else
                            <span class="rounded-lg bg-slate-100 px-3 py-1.5 text-xs font-bold text-slate-500 dark:bg-slate-800 dark:text-slate-400">Not set up yet</span>
                        @endif
                    </div>

                    @if($isAdminUser && $provider instanceof \App\Services\Brokers\DirectLoginProvider && $provider->supportsDirectLogin())
                        <form method="POST" action="{{ route('brokers.direct', $key) }}" class="mt-3 rounded-lg border border-indigo-500/30 bg-indigo-500/10 p-3">
                            @csrf
                            <p class="text-[11px] leading-relaxed text-indigo-900 dark:text-indigo-200"><strong>Admin:</strong> sign in to your own {{ $provider->label() }} account with the login stored in <code class="font-mono">.env</code>. No redirect needed; also use this to reconnect after the daily expiry.</p>
                            <button type="submit" data-loading-label="Connecting…" class="mt-2 rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-indigo-500">Connect with stored admin login</button>
                        </form>
                    @endif

                    @if(! $provider->isConfigured())
                        <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">
                            This broker has not been enabled on the platform yet.
                        </p>
                        @if($isAdminUser)
                            <div class="mt-3 rounded-lg bg-amber-500/10 p-3 text-[11px] leading-relaxed text-amber-900 dark:text-amber-200">
                                <strong>Admin setup:</strong> register an API app in the broker's developer console
                                (<a href="{{ config("brokers.providers.{$key}.console_url") }}" target="_blank" rel="noopener noreferrer" class="underline">open console</a>),
                                set the redirect URL to <code class="break-all rounded bg-white/60 px-1 font-mono dark:bg-slate-900/60">{{ $brokerRedirectUris[$key] }}</code>,
                                then add the keys to <code class="font-mono">.env</code>
                                ({{ implode(', ', config("brokers.providers.{$key}.env_keys", [])) }}).
                            </div>
                        @endif
                    @endif

                    @foreach($connections as $connection)
                        @php($expired = $connection->hasExpired())
                        <div class="mt-3 rounded-lg bg-slate-50 p-3 dark:bg-slate-800/50">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-semibold text-slate-900 dark:text-white">
                                        {{ $connection->broker_user_name ?: 'Account' }} <span class="font-mono text-xs text-slate-500">({{ $connection->broker_user_id }})</span>
                                    </div>
                                    <div class="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400">
                                        @if($connection->last_synced_at)
                                            Last synced {{ $connection->last_synced_at->diffForHumans() }}
                                        @else
                                            Not synced yet
                                        @endif
                                        @if(! $expired && $connection->token_expires_at)
                                            · login valid until {{ $connection->token_expires_at->timezone('Asia/Kolkata')->format('d M, h:i A') }} IST
                                        @endif
                                    </div>
                                </div>
                                @if($expired)
                                    <span class="rounded-full bg-amber-500/15 px-2 py-0.5 text-[10px] font-extrabold text-amber-800 dark:text-amber-300">LOGIN EXPIRED</span>
                                @elseif($connection->status === 'error')
                                    <span class="rounded-full bg-rose-500/15 px-2 py-0.5 text-[10px] font-extrabold text-rose-800 dark:text-rose-300">SYNC ERROR</span>
                                @else
                                    <span class="rounded-full bg-emerald-500/15 px-2 py-0.5 text-[10px] font-extrabold text-emerald-800 dark:text-emerald-300">CONNECTED</span>
                                @endif
                            </div>

                            @if($connection->last_error && ($expired || $connection->status === 'error'))
                                <p class="mt-2 text-[11px] text-slate-600 dark:text-slate-300">{{ $connection->last_error }}</p>
                            @endif

                            <div class="mt-3 flex flex-wrap items-center gap-2">
                                @if(! $connection->portfolio_id && ! $expired)
                                    <a href="{{ route('brokers.review', $connection) }}" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-emerald-500">Review &amp; import</a>
                                @endif
                                @if($expired)
                                    @if($provider->isConfigured())
                                        <a href="{{ route('brokers.connect', $key) }}" class="rounded-lg bg-amber-500 px-3 py-1.5 text-xs font-bold text-white hover:bg-amber-400">Reconnect</a>
                                    @endif
                                @elseif($connection->portfolio_id)
                                    <form method="POST" action="{{ route('brokers.sync', $connection) }}">
                                        @csrf
                                        <button type="submit" data-loading-label="Syncing…" class="rounded-lg bg-cyan-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-cyan-500">Sync now</button>
                                    </form>
                                @endif
                                @if($connection->portfolio_id)
                                    <a href="{{ route('portfolio.index', ['portfolio' => $connection->portfolio_id]) }}" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-bold text-slate-700 hover:border-cyan-500 dark:border-slate-700 dark:text-slate-200">View portfolio</a>
                                @endif
                                <form method="POST" action="{{ route('brokers.destroy', $connection) }}" onsubmit="return confirm('Disconnect this broker account? Its access token is removed and revoked. Your synced portfolio is kept.');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rounded-lg px-3 py-1.5 text-xs font-bold text-rose-700 hover:bg-rose-500/10 dark:text-rose-300">Disconnect</button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </article>
            @endforeach
        </div>
        <p class="mt-3 text-[11px] text-slate-500 dark:text-slate-400">
            Synced holdings appear as one BUY per stock at your broker's average price, so returns are measured against your real cost. Stocks missing from our database are skipped and listed after each sync.
            Mutual-fund holdings held at the broker are not imported yet.
        </p>
    @endunless
</section>
@endif
