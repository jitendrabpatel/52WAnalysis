@extends('layouts.app')

@section('title', 'Portfolio Manager - InvestingIQ')

@section('content')
<div class="space-y-6">
    <section class="glass-panel p-6 rounded-3xl bg-gradient-to-r from-cyan-50/80 via-white to-white dark:from-cyan-950/30 dark:via-slate-900 dark:to-slate-900 border border-cyan-200 dark:border-cyan-500/30">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div>
                <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-cyan-500/10 border border-cyan-500/20 text-cyan-700 dark:text-cyan-300 text-xs font-bold uppercase tracking-wider mb-2">
                    <span>💼</span> Portfolio Intelligence
                </div>
                <h1 class="text-2xl font-black text-slate-900 dark:text-white tracking-tight">Stock & Mutual Fund Portfolio Manager</h1>
                <p class="text-sm text-slate-600 dark:text-slate-400 mt-1 max-w-3xl">
                    Record transactions, follow holdings, review cost-basis returns, allocation, concentration, fund look-through and existing stock signals.
                </p>
            </div>
            <a href="{{ route('mutual-funds.index') }}" class="px-4 py-2 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-sm font-bold text-slate-700 dark:text-slate-200">
                Open MF Trends
            </a>
        </div>
    </section>

    @include('portfolio._brokers')

    @if(session('success'))
        <div class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-950/40 dark:text-emerald-300">
            {{ session('success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-500/30 dark:bg-rose-950/40 dark:text-rose-300">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <section class="glass-panel p-4 rounded-2xl grid grid-cols-1 md:grid-cols-[1fr_1fr_auto] gap-3 items-end">
        <form method="POST" action="{{ route('portfolio.store') }}" class="contents">
            @csrf
            <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                Create a portfolio
                <input type="text" name="name" required maxlength="100" value="{{ old('name') }}" placeholder="e.g. Long-term investments" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
            </label>
            <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                Portfolio type
                <select name="portfolio_type" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                    <option value="MIXED">Stocks + mutual funds</option>
                    <option value="EQUITY">Stocks only</option>
                    <option value="MUTUAL_FUND">Mutual funds only</option>
                </select>
            </label>
            <button type="submit" class="px-5 py-2 rounded-xl bg-cyan-600 hover:bg-cyan-500 text-white text-sm font-bold">Create portfolio</button>
        </form>

        @if($portfolios->isNotEmpty())
            <div class="md:col-span-3 flex flex-wrap items-end gap-3 pt-3 border-t border-slate-200 dark:border-slate-800">
                <form method="GET" action="{{ route('portfolio.index') }}">
                    <label class="text-xs font-semibold text-slate-600 dark:text-slate-300 min-w-64">
                        Selected portfolio
                        <select name="portfolio" onchange="this.form.submit()" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                            @foreach($portfolios as $portfolio)
                                <option value="{{ $portfolio->id }}" @selected($selectedPortfolio?->id === $portfolio->id)>
                                    {{ $portfolio->name }} · {{ str_replace('_', ' ', $portfolio->portfolio_type) }} · {{ $portfolio->transactions_count }} transactions
                                </option>
                            @endforeach
                        </select>
                    </label>
                </form>
                @if($selectedPortfolio)
                    <form method="POST" action="{{ route('portfolio.destroy', $selectedPortfolio) }}" onsubmit="return confirm('Delete this portfolio and all of its transactions?')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="px-4 py-2 rounded-xl border border-rose-200 text-rose-700 hover:bg-rose-50 dark:border-rose-500/30 dark:text-rose-300 dark:hover:bg-rose-950/40 text-xs font-bold">Delete selected portfolio</button>
                    </form>
                @endif
            </div>
        @endif
    </section>

    @if(!$selectedPortfolio)
        <div class="glass-panel p-8 rounded-2xl text-center">
            <h2 class="text-lg font-bold text-slate-900 dark:text-white">Start by creating a portfolio</h2>
            <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">Use a mixed portfolio to track equities and mutual funds together, or keep separate portfolios for each asset class.</p>
        </div>
    @else
        @php($summary = $report['summary'])
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="glass-card p-4 rounded-2xl">
                <div class="text-xs uppercase font-bold tracking-wider text-slate-500 dark:text-slate-400">Priced market value</div>
                <div class="mt-2 text-2xl font-extrabold font-mono text-slate-900 dark:text-white">₹{{ number_format($summary['market_value'], 2) }}</div>
                <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">{{ $summary['position_count'] }} open positions</div>
            </div>
            <div class="glass-card p-4 rounded-2xl">
                <div class="text-xs uppercase font-bold tracking-wider text-slate-500 dark:text-slate-400">Open cost basis</div>
                <div class="mt-2 text-2xl font-extrabold font-mono text-slate-900 dark:text-white">₹{{ number_format($summary['cost_basis'], 2) }}</div>
                <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">Weighted average cost method</div>
            </div>
            <div class="glass-card p-4 rounded-2xl">
                <div class="text-xs uppercase font-bold tracking-wider text-slate-500 dark:text-slate-400">Realized P&amp;L</div>
                <div class="mt-2 text-2xl font-extrabold font-mono {{ $summary['realized_pnl'] >= 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}">₹{{ number_format($summary['realized_pnl'], 2) }}</div>
                <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">After fees on sales</div>
            </div>
            <div class="glass-card p-4 rounded-2xl">
                <div class="text-xs uppercase font-bold tracking-wider text-slate-500 dark:text-slate-400">Total return</div>
                <div class="mt-2 text-2xl font-extrabold font-mono {{ $summary['total_return'] >= 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}">₹{{ number_format($summary['total_return'], 2) }}</div>
                <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1">Realized + priced unrealized + dividends</div>
            </div>
        </div>

        @if($summary['unpriced_positions'] > 0)
            <div class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-950/30 dark:text-amber-200">
                {{ $summary['unpriced_positions'] }} holding(s) do not have a current price. Set a manual price/NAV below; their value is excluded from priced market value and unrealized P&amp;L.
            </div>
        @endif

        <div class="grid grid-cols-1 xl:grid-cols-3 gap-4">
            <section class="glass-panel p-5 rounded-2xl">
                <h2 class="font-bold text-slate-900 dark:text-white">Asset allocation</h2>
                @foreach(['EQUITY' => 'Equities', 'MUTUAL_FUND' => 'Mutual funds'] as $type => $label)
                    @php($value = $report['allocation'][$type])
                    @php($share = $summary['market_value'] > 0 ? $value / $summary['market_value'] * 100 : 0)
                    <div class="mt-4">
                        <div class="flex justify-between text-xs text-slate-600 dark:text-slate-300">
                            <span>{{ $label }}</span>
                            <span>₹{{ number_format($value, 2) }} · {{ number_format($share, 1) }}%</span>
                        </div>
                        <div class="mt-1 h-2 rounded-full bg-slate-100 dark:bg-slate-800 overflow-hidden">
                            <div class="h-full rounded-full {{ $type === 'EQUITY' ? 'bg-indigo-500' : 'bg-cyan-500' }}" style="width: {{ min(100, $share) }}%"></div>
                        </div>
                    </div>
                @endforeach
            </section>
            <section class="glass-panel p-5 rounded-2xl">
                <h2 class="font-bold text-slate-900 dark:text-white">Concentration &amp; sector exposure</h2>
                <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">Top five positions are {{ number_format($summary['top_five_concentration_pct'], 1) }}% of priced holdings.</p>
                @forelse($report['sectors'] as $sector => $value)
                    <div class="flex justify-between gap-3 mt-2 text-xs">
                        <span class="text-slate-600 dark:text-slate-300">{{ $sector }}</span>
                        <span class="font-mono font-semibold text-slate-900 dark:text-white">₹{{ number_format($value, 2) }}</span>
                    </div>
                @empty
                    <p class="mt-3 text-xs text-slate-500 dark:text-slate-400">Sector data appears as holdings are priced.</p>
                @endforelse
            </section>
            <section class="glass-panel p-5 rounded-2xl">
                <h2 class="font-bold text-slate-900 dark:text-white">Mutual-fund look-through</h2>
                <div class="mt-2 text-sm text-slate-600 dark:text-slate-300">Matched fund value: ₹{{ number_format($report['look_through']['matched_fund_value'], 2) }}</div>
                <div class="mt-1 text-sm text-slate-600 dark:text-slate-300">Estimated overlap with direct stocks: ₹{{ number_format($report['look_through']['overlap_value'], 2) }}</div>
                <p class="mt-2 text-[11px] text-slate-500 dark:text-slate-400">Uses the latest imported monthly scheme holdings and available NAVs.</p>
            </section>
        </div>

        @include('portfolio._insights')

        <section class="glass-panel rounded-2xl overflow-hidden">
            <div class="p-4 border-b border-slate-200 dark:border-slate-800">
                <h2 class="font-bold text-slate-900 dark:text-white">Open holdings &amp; stock signals</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Stock values use the latest local OHLCV close, then 52-week or volume archive price. Manual price overrides take precedence.</p>
                <form method="GET" action="{{ route('portfolio.index') }}" class="mt-3 flex flex-wrap items-end gap-2">
                    <input type="hidden" name="portfolio" value="{{ $selectedPortfolio->id }}">
                    <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                        Market category
                        <select name="market_category" class="mt-1 block bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm text-slate-900 dark:text-white">
                            @foreach($marketCategories as $key => $label)
                                <option value="{{ $key }}" {{ $marketCategory === $key ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button type="submit" class="px-3 py-2 rounded-xl bg-cyan-600 hover:bg-cyan-500 text-white text-xs font-bold">Filter holdings</button>
                </form>
            </div>
            <x-ui.data-table label="Portfolio holdings" export-name="portfolio-holdings">
                    <thead>
                        <tr class="bg-slate-50 dark:bg-slate-900/90 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:text-slate-400 border-b border-slate-200 dark:border-slate-800">
                            <th class="py-3 px-4">Holding</th>
                            <th class="py-3 px-4 text-right">Units</th>
                            <th class="py-3 px-4 text-right">Avg. cost</th>
                            <th class="py-3 px-4 text-right">Latest price / NAV</th>
                            <th class="py-3 px-4 text-right">Market value</th>
                            <th class="py-3 px-4 text-right">Unrealized P&amp;L</th>
                            <th class="py-3 px-4 text-right">Realized P&amp;L</th>
                            <th class="py-3 px-4">Signals / price update</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                        @forelse($report['positions'] as $position)
                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40 align-top">
                                <td class="py-3 px-4">
                                    @if($position['asset_type'] === 'EQUITY' && $position['symbol'])
                                        @feature('portfolio_insights')
                                            <a href="{{ route('insights.stock', ['stock' => $position['symbol'], 'portfolio' => $selectedPortfolio->id]) }}" class="font-extrabold text-slate-900 hover:text-indigo-700 hover:underline dark:text-white dark:hover:text-indigo-300" title="Open the 360° report">{{ $position['symbol'] }}</a>
                                        @else
                                            <div class="font-extrabold text-slate-900 dark:text-white">{{ $position['symbol'] }}</div>
                                        @endfeature
                                    @else
                                        <div class="font-extrabold text-slate-900 dark:text-white">{{ $position['symbol'] ?: $position['instrument_name'] }}</div>
                                    @endif
                                    @if($position['symbol'])
                                        <div class="text-xs text-slate-500 dark:text-slate-400">{{ $position['instrument_name'] }}</div>
                                    @endif
                                    @if($position['market_category'])
                                        <div class="text-[10px] font-semibold text-cyan-700 dark:text-cyan-300">{{ $position['market_category'] }}</div>
                                    @endif
                                    <x-index-membership-hint :indices="$position['index_names'] ?? []" />
                                    <span class="text-[10px] uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ $position['asset_type'] === 'EQUITY' ? $position['sector'] : 'Mutual fund' }}</span>
                                </td>
                                <td class="py-3 px-4 text-right font-mono">{{ number_format($position['quantity'], 4) }}</td>
                                <td class="py-3 px-4 text-right font-mono">₹{{ number_format($position['average_cost'], 2) }}</td>
                                <td class="py-3 px-4 text-right">
                                    @if($position['current_price'] !== null)
                                        <div class="font-mono">₹{{ number_format($position['current_price'], 2) }}</div>
                                        <small class="text-[10px] text-slate-500 dark:text-slate-400">{{ $position['price_source'] }} · {{ $position['price_date'] }}</small>
                                    @else
                                        <span class="text-xs text-amber-700 dark:text-amber-300">Price/NAV needed</span>
                                    @endif
                                </td>
                                <td class="py-3 px-4 text-right font-mono">{{ $position['market_value'] === null ? '—' : '₹'.number_format($position['market_value'], 2) }}</td>
                                <td class="py-3 px-4 text-right font-mono {{ ($position['unrealized_pnl'] ?? 0) >= 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}">
                                    {{ $position['unrealized_pnl'] === null ? '—' : '₹'.number_format($position['unrealized_pnl'], 2) }}
                                </td>
                                <td class="py-3 px-4 text-right font-mono {{ $position['realized_pnl'] >= 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300' }}">
                                    ₹{{ number_format($position['realized_pnl'], 2) }}
                                </td>
                                <td class="py-3 px-4 min-w-64">
                                    @if($position['high_signal'])
                                        <div class="text-xs text-indigo-700 dark:text-indigo-300">52W: {{ number_format((float) $position['high_signal']->p_change, 2) }}% · {{ $position['high_signal']->trade_date->format('d M Y') }}</div>
                                    @endif
                                    @if($position['volume_signal'])
                                        <div class="text-xs text-amber-700 dark:text-amber-300">Volume: {{ number_format((float) $position['volume_signal']->week1_change, 2) }}× weekly · {{ $position['volume_signal']->trade_date->format('d M Y') }}</div>
                                    @endif
                                    @if($position['asset_type'] === 'EQUITY' && !$position['high_signal'] && !$position['volume_signal'])
                                        <div class="text-xs text-slate-400">No archived signal</div>
                                    @endif
                                    <form method="POST" action="{{ route('portfolio.prices.store', $selectedPortfolio) }}" class="mt-2 flex flex-wrap gap-1">
                                        @csrf
                                        <input type="hidden" name="asset_type" value="{{ $position['asset_type'] }}">
                                        <input type="hidden" name="instrument_key" value="{{ $position['instrument_key'] }}">
                                        <input type="number" name="price" step="0.000001" min="0.000001" required placeholder="Set price/NAV" class="w-28 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-lg px-2 py-1 text-xs">
                                        <input type="date" name="price_date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required class="bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-lg px-2 py-1 text-xs">
                                        <button class="px-2 py-1 rounded-lg bg-cyan-600 text-white text-[11px] font-bold">Save</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="p-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ $marketCategory === 'ALL' ? 'No open holdings yet. Record a buy transaction to start tracking positions.' : 'No holdings match the selected market category.' }}</td></tr>
                        @endforelse
                    </tbody>
                </x-ui.data-table>
        </section>

        @if($report['look_through']['stocks'] !== [])
            <section class="glass-panel p-5 rounded-2xl">
                <h2 class="font-bold text-slate-900 dark:text-white">Fund underlying holdings &amp; direct-stock overlap</h2>
                <x-ui.data-table label="Asset prices" export-name="asset-prices">
                        <thead><tr class="text-left text-[11px] uppercase text-slate-500"><th class="py-2">Underlying stock</th><th class="py-2">Sector</th><th class="py-2 text-right">Fund exposure</th><th class="py-2 text-right">Direct holding</th></tr></thead>
                        <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                            @foreach($report['look_through']['stocks'] as $underlying)
                                <tr>
                                    <td class="py-2 font-semibold">{{ $underlying['stock_name'] }} <span class="block text-[10px] font-medium text-cyan-700 dark:text-cyan-300">{{ $underlying['market_category'] }}</span><x-index-membership-hint :indices="$underlying['index_names'] ?? []" /></td>
                                    <td class="py-2 text-slate-500">{{ $underlying['sector'] }}</td>
                                    <td class="py-2 text-right font-mono">₹{{ number_format($underlying['fund_exposure'], 2) }}</td>
                                    <td class="py-2 text-right font-mono">₹{{ number_format($underlying['direct_value'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-ui.data-table>
            </section>
        @endif

        <div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
            <section class="glass-panel p-5 rounded-2xl">
                <h2 class="font-bold text-slate-900 dark:text-white">Record a transaction</h2>
                <form method="POST" action="{{ route('portfolio.transactions.store', $selectedPortfolio) }}" class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-3">
                    @csrf
                    <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Asset type
                        <select id="asset-type" name="asset_type" required class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                            @if($selectedPortfolio->portfolio_type !== 'MUTUAL_FUND')
                                <option value="EQUITY">Stock / ETF</option>
                            @endif
                            @if($selectedPortfolio->portfolio_type !== 'EQUITY')
                                <option value="MUTUAL_FUND">Mutual fund</option>
                            @endif
                        </select>
                    </label>
                    <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Action
                        <select id="transaction-type" name="transaction_type" required class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                            <option value="BUY">Buy</option>
                            <option value="SELL">Sell / redeem</option>
                            <option value="DIVIDEND">Dividend / distribution</option>
                        </select>
                    </label>
                    <label id="stock-field" class="text-xs font-semibold text-slate-600 dark:text-slate-300">Stock symbol
                        <input name="symbol" list="portfolio-stock-symbols" data-instrument-suggestions="stock" maxlength="30" placeholder="e.g. RELIANCE" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm uppercase">
                        <datalist id="portfolio-stock-symbols">
                            @foreach($stocks as $stock)
                                <option value="{{ $stock->symbol }}">{{ $stock->company_name }}</option>
                            @endforeach
                        </datalist>
                    </label>
                    <div id="fund-fields" class="hidden grid-cols-1 sm:grid-cols-2 gap-3">
                        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Scheme name
                            <input name="scheme_name" data-instrument-suggestions="fund" maxlength="255" placeholder="Mutual-fund scheme name" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                        </label>
                        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Scheme code <span class="font-normal text-slate-400">(optional)</span>
                            <input type="number" name="scheme_code" min="1" placeholder="AMFI scheme code" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                        </label>
                    </div>
                    <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Transaction date
                        <input type="date" name="transaction_date" max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}" required class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                    </label>
                    <div id="trade-fields" class="hidden grid-cols-1 sm:grid-cols-2 gap-3">
                        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Units / shares
                            <input type="number" name="quantity" min="0.000001" step="0.000001" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                        </label>
                        <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Price per unit (₹)
                            <input type="number" name="unit_price" min="0.000001" step="0.000001" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                        </label>
                    </div>
                    <label id="dividend-field" class="hidden sm:col-span-2 text-xs font-semibold text-slate-600 dark:text-slate-300">Dividend amount (₹)
                        <input type="number" name="amount" min="0.01" step="0.01" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                    </label>
                    <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Fees / charges (₹)
                        <input type="number" name="fees" min="0" step="0.01" value="0" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                    </label>
                    <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Transaction ID <span class="font-normal text-slate-400">(optional)</span>
                        <input name="external_id" maxlength="100" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                    </label>
                    <label class="text-xs font-semibold text-slate-600 dark:text-slate-300 sm:col-span-2">Notes
                        <input name="notes" maxlength="2000" class="mt-1 w-full bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-3 py-2 text-sm">
                    </label>
                    <button class="sm:col-span-2 px-5 py-2 rounded-xl bg-cyan-600 hover:bg-cyan-500 text-white text-sm font-bold">Save transaction</button>
                </form>
            </section>

            <section id="portfolio-import" class="glass-panel p-5 rounded-2xl">
                <h2 class="font-bold text-slate-900 dark:text-white">Import transactions from CSV</h2>
                <p class="mt-2 text-xs text-slate-600 dark:text-slate-300">Export from a broker or spreadsheet, then map it to this format before upload. Imports are atomic and repeated uploads with the same file are skipped.</p>
                <form method="POST" action="{{ route('portfolio.imports.store', $selectedPortfolio) }}" enctype="multipart/form-data" class="mt-4 flex flex-wrap items-end gap-3">
                    @csrf
                    <label class="flex-1 text-xs font-semibold text-slate-600 dark:text-slate-300">CSV file (max 10 MB)
                        <input type="file" name="file" required accept=".csv,text/csv" class="mt-1 block w-full text-sm">
                    </label>
                    <button class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold">Import CSV</button>
                </form>
                <div class="mt-4 rounded-xl bg-slate-50 dark:bg-slate-900/70 p-3">
                    <div class="text-[11px] font-bold text-slate-600 dark:text-slate-300">Required columns</div>
                    <code class="mt-1 block break-all text-[10px] text-slate-600 dark:text-slate-400">date,action,asset_type,symbol,scheme_code,scheme_name,quantity,unit_price,amount,fees,external_id,notes</code>
                    <p class="mt-2 text-[10px] text-slate-500 dark:text-slate-400">Use EQUITY or MUTUAL_FUND; action is BUY, SELL or DIVIDEND. Trades need quantity and unit_price; dividends need amount. Stock symbols must exist in the app. A CSV file is not a live broker connection.</p>
                </div>
                <div class="mt-4 text-xs text-slate-500 dark:text-slate-400">
                    Stock quotes come from the app’s latest local data. Fund NAVs can be set per holding above; no live NAV provider is configured.
                </div>
                <div class="mt-5 border-t border-slate-200 dark:border-slate-800 pt-4">
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white">Import current prices / fund NAVs</h3>
                    <p class="mt-1 text-xs text-slate-600 dark:text-slate-300">A CSV row updates a personal price override for a currently held asset in this portfolio.</p>
                    <form method="POST" action="{{ route('portfolio.prices.imports.store', $selectedPortfolio) }}" enctype="multipart/form-data" class="mt-3 flex flex-wrap items-end gap-3">
                        @csrf
                        <label class="flex-1 text-xs font-semibold text-slate-600 dark:text-slate-300">Price/NAV CSV (max 10 MB)
                            <input type="file" name="file" required accept=".csv,text/csv" class="mt-1 block w-full text-sm">
                        </label>
                        <button class="px-4 py-2 rounded-xl bg-cyan-600 hover:bg-cyan-500 text-white text-xs font-bold">Import prices / NAVs</button>
                    </form>
                    <code class="mt-3 block break-all text-[10px] text-slate-600 dark:text-slate-400">asset_type,symbol,scheme_code,scheme_name,price,price_date</code>
                    <p class="mt-1 text-[10px] text-slate-500 dark:text-slate-400">Use EQUITY with a known symbol, or MUTUAL_FUND with its scheme code or name. Each asset may appear once per file; prices override the local quote for this user.</p>
                </div>
            </section>
        </div>

        <section class="glass-panel rounded-2xl overflow-hidden">
            <div class="p-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="font-bold text-slate-900 dark:text-white">Recent transactions</h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">Showing the latest 20 entries. Sells are checked against units available on their trade date.</p>
                </div>
                <div class="text-xs text-slate-500 dark:text-slate-400">Fees paid: ₹{{ number_format($summary['fees_paid'], 2) }} · Dividends: ₹{{ number_format($summary['dividend_income'], 2) }}</div>
            </div>
            <x-ui.data-table label="Portfolio transactions" export-name="portfolio-transactions">
                    <thead><tr class="bg-slate-50 dark:bg-slate-900/90 text-[11px] uppercase text-slate-500"><th class="py-3 px-4">Date</th><th class="py-3 px-4">Asset</th><th class="py-3 px-4">Action</th><th class="py-3 px-4 text-right">Units</th><th class="py-3 px-4 text-right">Price / amount</th><th class="py-3 px-4 text-right">Fees</th><th class="py-3 px-4"></th></tr></thead>
                    <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                        @forelse($report['transactions'] as $transaction)
                            <tr>
                                <td class="py-3 px-4">{{ $transaction->transaction_date->format('d M Y') }}</td>
                                <td class="py-3 px-4 font-semibold">{{ $transaction->symbol ?: $transaction->instrument_name }}</td>
                                <td class="py-3 px-4">{{ $transaction->transaction_type }} · {{ str_replace('_', ' ', $transaction->asset_type) }}</td>
                                <td class="py-3 px-4 text-right font-mono">{{ $transaction->quantity === null ? '—' : number_format((float) $transaction->quantity, 4) }}</td>
                                <td class="py-3 px-4 text-right font-mono">
                                    @if($transaction->transaction_type === 'DIVIDEND')
                                        ₹{{ number_format((float) $transaction->amount, 2) }}
                                    @else
                                        ₹{{ number_format((float) $transaction->unit_price, 2) }}
                                    @endif
                                </td>
                                <td class="py-3 px-4 text-right font-mono">₹{{ number_format((float) $transaction->fees, 2) }}</td>
                                <td class="py-3 px-4 text-right">
                                    <form method="POST" action="{{ route('portfolio.transactions.destroy', [$selectedPortfolio, $transaction]) }}" onsubmit="return confirm('Delete this transaction? The remaining ledger will be revalidated.')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="text-xs font-semibold text-rose-700 dark:text-rose-300">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="p-6 text-center text-slate-500">No transactions recorded.</td></tr>
                        @endforelse
                    </tbody>
                </x-ui.data-table>
        </section>
    @endif
</div>
@endsection

@push('scripts')
<script>
    (() => {
        const assetType = document.getElementById('asset-type');
        const transactionType = document.getElementById('transaction-type');
        if (!assetType || !transactionType) {
            return;
        }

        const updateFields = () => {
            const isFund = assetType.value === 'MUTUAL_FUND';
            const isDividend = transactionType.value === 'DIVIDEND';
            const stockField = document.getElementById('stock-field');
            const fundFields = document.getElementById('fund-fields');
            const tradeFields = document.getElementById('trade-fields');
            const dividendField = document.getElementById('dividend-field');
            stockField.classList.toggle('hidden', isFund);
            fundFields.classList.toggle('hidden', !isFund);
            fundFields.classList.toggle('grid', isFund);
            tradeFields.classList.toggle('hidden', isDividend);
            tradeFields.classList.toggle('grid', !isDividend);
            dividendField.classList.toggle('hidden', !isDividend);
            dividendField.classList.toggle('block', isDividend);
        };

        assetType.addEventListener('change', updateFields);
        transactionType.addEventListener('change', updateFields);
        updateFields();
    })();
</script>
@endpush
