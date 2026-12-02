{{-- Detailed sections of the 360° report (App\Services\Insights\StockDeepDive). $part picks the section. --}}
@php
    $crore = fn (?float $value): string => $value === null ? '—' : ($value > 0 ? '+' : ($value < 0 ? '−' : '')).'₹'.number_format(abs($value), abs($value) >= 100 ? 0 : 1).' cr';
    $toneText = fn (?float $value): string => $value === null || $value == 0 ? 'text-slate-600 dark:text-slate-300' : ($value > 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-400');
    $actionLabels = ['new' => 'Opened', 'add' => 'Added', 'trim' => 'Trimmed', 'exit' => 'Sold out'];
@endphp

@switch($part)
    @case('position')
        @php($h = $deep['position'])
        <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
            <x-ui.kpi-card label="Held since" :value="$h['first_buy'] ? \Carbon\Carbon::parse($h['first_buy'])->format('d M Y') : '—'" :description="$h['days_held'] !== null ? $h['days_held'].' days · '.$h['transactions'].' '.\Illuminate\Support\Str::plural('trade', $h['transactions']) : null" />
            <x-ui.kpi-card label="Price vs your cost" :value="$pct($h['return_pct'])" :trend="($h['return_pct'] ?? 0) >= 0 ? 'positive' : 'negative'" />
            <x-ui.kpi-card label="Booked profit & dividends" :value="$money($h['realized_pnl'] + $h['dividend_income'])" :description="'Profit '.$money($h['realized_pnl']).' · dividends '.$money($h['dividend_income'])" />
            <x-ui.kpi-card label="Sector share of portfolio" :value="$h['sector_weight_pct'] !== null ? $h['sector_weight_pct'].'%' : '—'" :description="$report['stock']['sector'] ?: 'Sector not classified'" />
            <x-ui.kpi-card label="A typical bad day" :value="$h['typical_bad_day'] !== null ? '−₹'.number_format($h['typical_bad_day']) : '—'" description="A two-standard-deviation daily move on your holding" />
            <x-ui.kpi-card label="Time to sell it all" :value="$h['days_to_exit'] === null ? '—' : ($h['days_to_exit'] < 1 ? 'Under a day' : $h['days_to_exit'].' days')" description="Trading 10% of the usual daily volume" />
        </div>
        @if($h['cost_vs_range'] && ($deep['risk']['available'] ?? false))
            @php($range = $deep['risk']['range_all'])
            <p class="mt-3 text-xs text-slate-600 dark:text-slate-300">
                Your average cost of {{ $money($position['average_cost']) }}
                @if($position['average_cost'] < $range['low'])
                    is below the lowest price of the last {{ $deep['risk']['sessions'] }} sessions ({{ $money($range['low']) }}).
                @elseif($position['average_cost'] > $range['high'])
                    is above the highest price of the last {{ $deep['risk']['sessions'] }} sessions ({{ $money($range['high']) }}).
                @else
                    sits within the last {{ $deep['risk']['sessions'] }} sessions' range of {{ $money($range['low']) }} – {{ $money($range['high']) }}.
                @endif
            </p>
        @endif
        @break

    @case('watch')
        @if($deep['watch'] !== [])
            <section class="glass-panel rounded-2xl p-5" aria-label="What to watch">
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">👀 What to watch</h2>
                <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">Facts worth keeping an eye on, from price, fund and sector data. Not advice to buy or sell.</p>
                <ul class="mt-3 grid grid-cols-1 gap-2 lg:grid-cols-2">
                    @foreach($deep['watch'] as $item)
                        <li class="flex gap-3 rounded-xl border p-3 text-sm text-slate-800 dark:text-slate-200 {{ $toneClasses[$item['tone']] }}">
                            <span class="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full {{ $dot[$item['tone']] }}" aria-hidden="true"></span>
                            <span>{{ $item['text'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
        @break

    @case('risk')
        @php($r = $deep['risk'])
        <section class="glass-panel rounded-2xl p-5" aria-label="Risk and price levels">
            <h2 class="text-sm font-bold text-slate-900 dark:text-white">⚖️ Risk &amp; price levels</h2>
            @if(! $r['available'])
                <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ $r['reason'] }}</p>
            @else
                <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">From {{ $r['sessions'] }} sessions since {{ \Carbon\Carbon::parse($r['from'])->format('d M Y') }}.</p>
                <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    <x-ui.kpi-card label="Typical daily move" :value="$r['atr_pct'].'%'" :description="'About '.$money($r['atr']).' a day (14-session average range)'" />
                    <x-ui.kpi-card label="Volatility" :value="$r['volatility_annual_pct'].'%'" :description="$r['volatility_annual_pct'] >= 50 ? 'High: yearly basis' : ($r['volatility_annual_pct'] >= 30 ? 'Moderate: yearly basis' : 'Low: yearly basis')" />
                    <x-ui.kpi-card label="Deepest fall" :value="$r['max_drawdown_pct'].'%'" description="Largest drop from a peak in this period" trend="negative" />
                    <x-ui.kpi-card label="From the period's high" :value="$r['below_peak_pct'].'%'" :trend="$r['below_peak_pct'] >= -3 ? 'positive' : 'neutral'" />
                    <x-ui.kpi-card label="Up days (last 20)" :value="$r['up_days_20'].' of 20'" />
                    <x-ui.kpi-card label="Traded per day" :value="'₹'.number_format($r['avg_turnover_cr'], 1).' cr'" :description="number_format($r['avg_volume']).' shares (20-session average)'" />
                </div>

                <div class="mt-4">
                    <div class="mb-1 flex justify-between text-[11px] font-semibold text-slate-500 dark:text-slate-400">
                        <span>Low {{ $money($r['range_all']['low']) }}</span>
                        <span>{{ $r['sessions'] }}-session range · now {{ $r['position_in_range_pct'] }}% of the way up</span>
                        <span>High {{ $money($r['range_all']['high']) }}</span>
                    </div>
                    <div class="relative h-2.5 rounded-full bg-gradient-to-r from-rose-200 via-amber-100 to-emerald-200 dark:from-rose-500/30 dark:via-amber-500/20 dark:to-emerald-500/30" role="img" aria-label="The price is {{ $r['position_in_range_pct'] }}% of the way from the period's low to its high">
                        <span class="absolute top-1/2 h-4 w-1.5 -translate-x-1/2 -translate-y-1/2 rounded bg-slate-900 dark:bg-white" style="left: {{ $r['position_in_range_pct'] }}%"></span>
                    </div>
                    <p class="mt-2 text-xs text-slate-600 dark:text-slate-300">
                        Last 20 sessions: between {{ $money($r['range_20']['low']) }} (recent support) and {{ $money($r['range_20']['high']) }} (recent resistance).
                        @if($r['high_list_latest'])
                            On the 52-week-high list {{ $r['high_list_days_90'] }} {{ \Illuminate\Support\Str::plural('time', $r['high_list_days_90']) }} in 90 days, last on {{ \Carbon\Carbon::parse($r['high_list_latest']['date'])->format('d M') }}.
                        @endif
                        @if($r['volume_spurts_90'] > 0)
                            Unusual volume on {{ $r['volume_spurts_90'] }} {{ \Illuminate\Support\Str::plural('day', $r['volume_spurts_90']) }} in 90 days.
                        @endif
                    </p>
                </div>
            @endif
        </section>
        @break

    @case('flows')
        @php($f = $deep['flows'])
        @if($f['locked'] ?? false)
            <section class="glass-panel rounded-2xl p-5" aria-label="Fund flows month by month">
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">📊 Fund buying &amp; selling, month by month</h2>
                <a href="{{ route('pricing.index', ['required_tier' => 'ELITE']) }}" class="mt-2 inline-flex items-center gap-1.5 rounded-lg border border-dashed border-amber-400/60 px-3 py-2 text-xs font-bold text-amber-800 hover:bg-amber-50 dark:text-amber-300 dark:hover:bg-amber-500/10">🔒 Comes with the {{ config('plans.plans.ELITE.name') }} plan: see which fund houses are buying or selling, month by month</a>
            </section>
            @break
        @endif
        <section class="glass-panel rounded-2xl p-5" aria-label="Fund flows month by month">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 class="text-sm font-bold text-slate-900 dark:text-white">📊 Fund buying &amp; selling, month by month</h2>
                    <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">Actively managed funds only, measured in shares (bonus issues and splits adjusted), valued at month-end prices.</p>
                </div>
                <a href="{{ route('mutual-funds.signals', ['view' => 'unusual']) }}" class="text-xs font-bold text-indigo-700 hover:underline dark:text-indigo-300">Fund Flow Tracker →</a>
            </div>
            @if(! $f['available'])
                <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ $f['reason'] }}</p>
            @else
                <div class="mt-3 overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-800">
                    <table class="w-full min-w-[36rem] text-left text-xs">
                        <thead>
                            <tr class="bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:bg-slate-900 dark:text-slate-400">
                                <th class="px-3 py-2">Month</th><th class="px-3 py-2 text-right">Schemes holding</th><th class="px-3 py-2 text-right">Bought / sold</th><th class="px-3 py-2 text-right">New / exited</th><th class="px-3 py-2 text-right">Shares held</th><th class="px-3 py-2 text-right">Net buying</th><th class="px-3 py-2 text-right">Funds hold</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            @foreach(array_reverse($f['months']) as $m)
                                <tr>
                                    <td class="px-3 py-2 font-semibold text-slate-800 dark:text-slate-200">{{ $m['month'] }}</td>
                                    <td class="px-3 py-2 text-right font-mono">{{ $m['holders'] }}</td>
                                    <td class="px-3 py-2 text-right font-mono"><span class="font-bold text-emerald-700 dark:text-emerald-400">{{ $m['buyers'] }}</span> / <span class="font-bold text-rose-700 dark:text-rose-400">{{ $m['sellers'] }}</span></td>
                                    <td class="px-3 py-2 text-right font-mono">{{ $m['opened'] }} / {{ $m['exited'] }}</td>
                                    <td class="px-3 py-2 text-right font-mono font-bold {{ $toneText($m['shares_change_pct']) }}">{{ $pct($m['shares_change_pct']) }}</td>
                                    <td class="px-3 py-2 text-right font-mono font-bold {{ $toneText($m['flow_value_cr']) }}">{{ $crore($m['flow_value_cr']) }}</td>
                                    <td class="px-3 py-2 text-right font-mono">₹{{ number_format($m['held_value_cr']) }} cr</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    @foreach([['Biggest buyers in '.$f['latest']['month'], $f['top_buyers'], 'text-emerald-700 dark:text-emerald-300'], ['Biggest sellers in '.$f['latest']['month'], $f['top_sellers'], 'text-rose-700 dark:text-rose-300']] as [$title, $schemes, $tone])
                        <div>
                            <h3 class="text-xs font-extrabold {{ $tone }}">{{ $title }}</h3>
                            @forelse($schemes as $scheme)
                                <div class="mt-1.5 flex items-center justify-between gap-3 rounded-lg bg-slate-50 px-3 py-2 text-xs dark:bg-slate-800/50">
                                    <span class="min-w-0">
                                        <span class="block truncate font-semibold text-slate-800 dark:text-slate-200">{{ $scheme['scheme'] }}</span>
                                        <span class="text-[10px] text-slate-500 dark:text-slate-400">{{ $actionLabels[$scheme['action']] ?? $scheme['action'] }}@if($scheme['change_pct'] !== null && ! in_array($scheme['action'], ['new', 'exit'], true)) {{ $pct($scheme['change_pct']) }} @endif · {{ $scheme['amc'] }}</span>
                                    </span>
                                    <span class="shrink-0 font-mono font-bold {{ $tone }}">{{ $crore($scheme['flow_value_cr']) }}</span>
                                </div>
                            @empty
                                <p class="mt-1.5 text-xs text-slate-500">None this month.</p>
                            @endforelse
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
        @break

    @case('sector')
        @php($s = $deep['sector'])
        <section class="glass-panel rounded-2xl p-5" aria-label="Sector context">
            <h2 class="text-sm font-bold text-slate-900 dark:text-white">🧭 Sector context</h2>
            @if(! $s['available'])
                <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ $s['reason'] }}</p>
            @else
                <div class="mt-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <x-ui.kpi-card label="Sector" :value="$s['name']" class="col-span-2 lg:col-span-1 [&_p.font-mono]:text-base" />
                    @unless($s['funds_locked'] ?? false)
                    <x-ui.kpi-card label="Funds and the sector" :value="$s['signal'] ?? '—'" :description="$s['net_flow_cr'] !== null ? $crore($s['net_flow_cr']).' net, '.implode(' → ', $s['months']) : null" :trend="in_array($s['signal'], ['Rotating in', 'Steady buying', 'Buying picking up'], true) ? 'positive' : (in_array($s['signal'], ['Rotating out', 'Steady selling', 'Selling picking up'], true) ? 'negative' : 'neutral')" class="[&_p.font-mono]:text-base" />
                    @endunless
                    <x-ui.kpi-card label="20-session move" :value="$pct($s['return_20'])" :description="'Typical '.$s['name'].' stock: '.$pct($s['sector_median_20'])" :trend="$s['return_20'] !== null && $s['sector_median_20'] !== null ? ($s['return_20'] >= $s['sector_median_20'] ? 'positive' : 'negative') : 'neutral'" />
                    <x-ui.kpi-card label="Rank in sector" :value="$s['rank'] ? $s['rank'].' of '.$s['peers'] : '—'" description="By 20-session price move" />
                </div>
                <div class="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    @if($s['funds_locked'] ?? false)
                        <div><a href="{{ route('pricing.index', ['required_tier' => 'ELITE']) }}" class="mt-2 inline-flex items-center gap-1.5 rounded-lg border border-dashed border-amber-400/60 px-3 py-2 text-xs font-bold text-amber-800 hover:bg-amber-50 dark:text-amber-300 dark:hover:bg-amber-500/10">🔒 Comes with the {{ config('plans.plans.ELITE.name') }} plan: see which fund houses are buying or selling, month by month</a></div>
                    @else
                    <div>
                        <h3 class="text-xs font-extrabold text-slate-700 dark:text-slate-200">Peers funds bought most this month</h3>
                        @forelse($s['peers_bought'] as $peer)
                            <a href="{{ route('insights.stock', $peer['symbol']) }}" class="mt-1.5 flex items-center justify-between gap-3 rounded-lg bg-slate-50 px-3 py-2 text-xs hover:bg-indigo-50 dark:bg-slate-800/50 dark:hover:bg-indigo-500/10">
                                <span class="min-w-0 truncate font-semibold text-slate-800 dark:text-slate-200">{{ $peer['name'] }} <span class="font-mono text-[10px] text-slate-500">{{ $peer['symbol'] }}</span></span>
                                <span class="shrink-0 font-mono font-bold text-emerald-700 dark:text-emerald-400">{{ $crore($peer['flow_value_cr']) }}</span>
                            </a>
                        @empty
                            <p class="mt-1.5 text-xs text-slate-500">No peer was net bought this month.</p>
                        @endforelse
                    </div>
                    @endif
                    @if($position)
                        <div>
                            <h3 class="text-xs font-extrabold text-slate-700 dark:text-slate-200">Your other holdings in this sector</h3>
                            <p class="mt-1.5 text-xs text-slate-600 dark:text-slate-300">
                                {{ $s['your_other_holdings'] === [] ? 'None. This is your only '.$s['name'].' holding.' : implode(', ', $s['your_other_holdings']) }}
                            </p>
                        </div>
                    @endif
                </div>
                @unless($s['funds_locked'] ?? false)
                <p class="mt-3 text-[11px] text-slate-500 dark:text-slate-400"><a href="{{ route('mutual-funds.signals', ['view' => 'sectors']) }}" class="font-semibold text-indigo-600 underline dark:text-indigo-300">See every sector in Sector shifts</a>.</p>
                @endunless
            @endif
        </section>
        @break
@endswitch
