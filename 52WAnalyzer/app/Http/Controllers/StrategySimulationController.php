<?php

namespace App\Http\Controllers;

use App\Models\Stock;
use App\Models\TradeJournal;
use App\Services\ArchiveMarketDataService;
use App\Services\SimulationSignalService;
use App\Services\SimulationStatistics;
use App\Services\StrategyTradeSimulator;
use App\Services\TradingCalendarService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StrategySimulationController extends Controller
{
    /**
     * Run multi-strategy forward simulation and render comparative leaderboard.
     */
    public function index(
        Request $request,
        ArchiveMarketDataService $marketData,
        TradingCalendarService $calendar,
        SimulationSignalService $signals,
        SimulationStatistics $statistics,
    ): View {
        ini_set('memory_limit', '512M');

        $capitalPerStock = max(100, (float) $request->get('capital', 10000));
        $universe = strtoupper($request->get('universe', '52WH'));
        if (! in_array($universe, ['52WH', 'VG', 'BOTH'])) {
            $universe = '52WH';
        }

        $validated = $request->validate([
            'market_category' => ['nullable', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
        ]);
        $marketCategory = $validated['market_category'] ?? Stock::DEFAULT_MARKET_CATEGORY;
        $excludeSme = $request->boolean('exclude_sme', true);
        if ($marketCategory === 'SME') {
            $excludeSme = false;
        }
        $excludeUc = $request->boolean('exclude_uc', true);

        $dataDates = $marketData->settledTradingDates();
        $archiveDate = $marketData->latestArchiveDate();
        $tradingDates = StrategyTradeSimulator::buildSessions($dataDates, $calendar);

        $totalDates = count($tradingDates);

        $minDbDate = $tradingDates[0] ?? now()->toDateString();
        $maxDbDate = $tradingDates === [] ? $minDbDate : $tradingDates[$totalDates - 1];

        $recentSlice = array_slice($tradingDates, -50);
        $defaultFromDate = reset($recentSlice) ?: $minDbDate;

        $fromDate = $request->get('from_date', $defaultFromDate);
        $toDate = $request->get('to_date', $maxDbDate);

        // Fetch candidate signals based on Universe
        $rawSignals = $signals->fetch($universe, $fromDate, $toDate, $marketCategory);

        // Filter SME and Upper Circuit
        $validSignals = [];
        $stockIds = [];
        foreach ($rawSignals as $sig) {
            if ($excludeSme) {
                if (in_array($sig->series, ['SM', 'ST'], true)
                    || str_ends_with($sig->symbol, '-SM')
                    || str_ends_with($sig->symbol, '-ST')) {
                    continue;
                }
            }
            if ($excludeUc) {
                if ($sig->p_change >= 19.5 || $sig->ltp <= 0) {
                    continue;
                }
            }
            $sig->trade_date_str = substr((string) $sig->trade_date, 0, 10);
            $validSignals[] = $sig;
            $stockIds[$sig->stock_id] = true;
        }

        $stocksById = Stock::query()
            ->with('marketIndices:id,name')
            ->whereIn('id', array_keys($stockIds))
            ->get()
            ->keyBy('id');
        $priceMaps = $marketData->priceMapsForStockIds(array_keys($stockIds), $fromDate);
        $priceMap = $priceMaps['prices'];
        $highMap = $priceMaps['highs'];
        $lowMap = $priceMaps['lows'];
        $simulator = new StrategyTradeSimulator($tradingDates, $priceMap, $highMap, $lowMap);

        // Define the 6 comparison strategies
        $strategyDefs = [
            'btst' => [
                'name' => 'BTST (1-Session Hold)',
                'hold_days' => 1,
                'type' => 'fixed',
                'description' => 'Buy Today at Close, Sell Tomorrow at Close (1 trading session hold). Quick intraday/overnight momentum capture.',
                'color' => 'amber',
                'badge' => '⚡ 1-Day BTST',
            ],
            '5d' => [
                'name' => '5 Sessions Hold (~1 Week Swing)',
                'hold_days' => 5,
                'type' => 'fixed',
                'description' => 'Exit after 5 consecutive trading sessions. Captures weekly breakout continuation waves.',
                'color' => 'blue',
                'badge' => '📅 5 Sessions (~1W)',
            ],
            '10d' => [
                'name' => '10 Sessions Hold (~2 Weeks Base)',
                'hold_days' => 10,
                'type' => 'fixed',
                'description' => 'Exit after 10 consecutive trading sessions. Allows standard swing continuation and base consolidation.',
                'color' => 'indigo',
                'badge' => '📈 10 Sessions (~2W)',
            ],
            '15d' => [
                'name' => '15 Sessions Hold (~3 Weeks Trend)',
                'hold_days' => 15,
                'type' => 'fixed',
                'description' => 'Exit after 15 consecutive trading sessions. Exploits sustained medium-term momentum trends.',
                'color' => 'emerald',
                'badge' => '🚀 15 Sessions (~3W)',
            ],
            '30d' => [
                'name' => '30 Sessions Hold (~6 Weeks Wave)',
                'hold_days' => 30,
                'type' => 'fixed',
                'description' => 'Exit after 30 consecutive trading sessions (~1.5 months). Captures major institutional markup cycles.',
                'color' => 'purple',
                'badge' => '🌊 30 Sessions (~6W)',
            ],
            'trailing' => [
                'name' => 'Smart Trailing Confluence (Pro Logic)',
                'hold_days' => 20,
                'type' => 'smart',
                'description' => '5% Trailing Stop Loss from peak high, +15% profit target take-profit, or max 20 sessions hold.',
                'color' => 'rose',
                'badge' => '🛡️ Trailing Stop (5% Peak)',
            ],
        ];

        // Execute all 6 simulations in parallel
        $strategyResults = [];
        $strategyTrades = [];

        foreach ($strategyDefs as $stratKey => $strat) {
            $trades = [];
            $closedOutcomes = [];

            foreach ($validSignals as $sig) {
                $sigDate = $sig->trade_date_str;
                if (! $simulator->hasSession($sigDate)) {
                    continue;
                }

                $entryPrice = (float) ($priceMap["{$sig->stock_id}_{$sigDate}"] ?? $sig->ltp);
                if ($entryPrice <= 0) {
                    continue;
                }

                $qty = (int) floor($capitalPerStock / $entryPrice);
                if ($qty < 1) {
                    continue;
                }
                $invested = $qty * $entryPrice;

                $outcome = $simulator->simulate((int) $sig->stock_id, $sigDate, $entryPrice, $strat['type'], $strat['hold_days']);

                $exitPrice = $outcome['exit_price'];
                $pnl = null;
                $pnlPct = null;
                $status = $outcome['status']; // OPEN | NO_DATA until priced

                if ($outcome['status'] === 'CLOSED' && $exitPrice !== null) {
                    $pnl = ($exitPrice - $entryPrice) * $qty;
                    $pnlPct = (($exitPrice - $entryPrice) / $entryPrice) * 100;
                    $status = $pnl > 0 ? 'WON' : ($pnl < 0 ? 'LOST' : 'FLAT');
                    $closedOutcomes[] = ['exit_date' => $outcome['exit_date'], 'pnl' => $pnl, 'pnl_pct' => $pnlPct, 'invested' => $invested, 'estimated' => $outcome['price_basis'] !== 'exact'];
                }

                $trades[] = [
                    'stock_id' => $sig->stock_id,
                    'symbol' => $sig->symbol,
                    'series' => $sig->series,
                    'market_category' => $stocksById->get($sig->stock_id)?->marketCategoryLabel() ?? 'Other',
                    'sector' => $stocksById->get($sig->stock_id)?->sector,
                    'index_names' => $stocksById->get($sig->stock_id)?->marketIndices->pluck('name')->all() ?? [],
                    'entry_date' => $sigDate,
                    'entry_price' => round($entryPrice, 2),
                    'exit_date' => $outcome['exit_date'],
                    'exit_price' => $exitPrice !== null ? round($exitPrice, 2) : null,
                    'exit_reason' => $outcome['exit_reason'],
                    'price_date' => $outcome['price_date'],
                    'price_basis' => $outcome['price_basis'],
                    'quantity' => $qty,
                    'invested' => round($invested, 2),
                    'pnl' => $pnl !== null ? round($pnl, 2) : null,
                    'pnl_pct' => $pnlPct !== null ? round($pnlPct, 2) : null,
                    'status' => $status,
                ];
            }

            $strategyResults[$stratKey] = [
                'key' => $stratKey,
                'name' => $strat['name'],
                'description' => $strat['description'],
                'color' => $strat['color'],
                'badge' => $strat['badge'],
                ...$statistics->summarize($closedOutcomes, $trades),
            ];

            $strategyTrades[$stratKey] = $trades;
        }

        // Determine Champion (Most Favorable Strategy for Reward)
        $rankedStrategies = collect($strategyResults)->sortByDesc('reward_score')->values()->all();
        $champion = ($rankedStrategies[0]['closed_trades'] ?? 0) > 0
            ? $rankedStrategies[0]
            : null;

        // Active Strategy Tab for Drill-down
        $activeStratKey = $request->get('active_strat', $champion['key'] ?? '15d');
        if (! isset($strategyResults[$activeStratKey])) {
            $activeStratKey = '15d';
        }

        // Filter and Paginate Trades for Active Strategy
        $filteredTrades = collect($strategyTrades[$activeStratKey] ?? []);

        // Filter by Search Symbol
        if ($search = strtoupper(trim($request->get('search', '')))) {
            $filteredTrades = $filteredTrades->filter(fn ($t) => str_contains($t['symbol'], $search));
        }

        // Filter by Status
        $statusFilter = strtoupper($request->get('status', 'ALL'));
        if ($statusFilter !== 'ALL') {
            $filteredTrades = $filteredTrades->filter(fn ($t) => $t['status'] === $statusFilter);
        }

        // Slicing for Pagination
        $perPage = 25;
        $currentPage = max(1, (int) $request->get('page', 1));
        $totalFiltered = $filteredTrades->count();
        $paginatedTrades = $filteredTrades->slice(($currentPage - 1) * $perPage, $perPage)->values();
        $totalPages = (int) ceil($totalFiltered / $perPage);
        $marketCategories = Stock::MARKET_CATEGORIES;

        return view('strategy_simulation.index', compact(
            'capitalPerStock',
            'universe',
            'marketCategory',
            'marketCategories',
            'excludeSme',
            'excludeUc',
            'fromDate',
            'toDate',
            'minDbDate',
            'maxDbDate',
            'archiveDate',
            'strategyResults',
            'rankedStrategies',
            'champion',
            'activeStratKey',
            'paginatedTrades',
            'totalFiltered',
            'currentPage',
            'totalPages',
            'perPage',
            'search',
            'statusFilter'
        ));
    }

    /**
     * Batch log simulated strategy trades directly into the user's active Trade Journal.
     */
    public function forwardTestJournal(
        Request $request,
        ArchiveMarketDataService $marketData,
        TradingCalendarService $calendar,
        SimulationSignalService $signals,
    ): RedirectResponse {
        $validated = validator($request->all(), [
            'strategy_key' => 'required|in:btst,5d,10d,15d,30d,trailing',
            'universe' => 'required|in:52WH,VG,BOTH',
            'capital' => 'required|numeric|min:100',
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
            'mode' => 'required|in:ALL,OPEN_ONLY,CLOSED_ONLY',
            'market_category' => ['nullable', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
        ])->validate();

        $tradingDates = StrategyTradeSimulator::buildSessions($marketData->settledTradingDates(), $calendar);

        $marketCategory = $validated['market_category'] ?? Stock::DEFAULT_MARKET_CATEGORY;
        $rawSignals = $signals->fetch(
            $validated['universe'],
            $validated['from_date'],
            $validated['to_date'],
            $marketCategory
        );

        $validSignals = [];
        $stockIds = [];
        foreach ($rawSignals as $sig) {
            if ($marketCategory !== 'SME'
                && (in_array($sig->series, ['SM', 'ST'], true)
                    || str_ends_with($sig->symbol, '-SM')
                    || str_ends_with($sig->symbol, '-ST'))) {
                continue;
            }
            if ($sig->p_change >= 19.5 || $sig->ltp <= 0) {
                continue;
            }
            $sig->trade_date_str = substr((string) $sig->trade_date, 0, 10);
            $validSignals[] = $sig;
            $stockIds[$sig->stock_id] = true;
        }

        $priceMaps = $marketData->priceMapsForStockIds(array_keys($stockIds), $validated['from_date']);
        $priceMap = $priceMaps['prices'];
        $highMap = $priceMaps['highs'];
        $lowMap = $priceMaps['lows'];
        $simulator = new StrategyTradeSimulator($tradingDates, $priceMap, $highMap, $lowMap);

        $stratKey = $validated['strategy_key'];
        $holdDaysMap = ['btst' => 1, '5d' => 5, '10d' => 10, '15d' => 15, '30d' => 30];
        $holdDays = $holdDaysMap[$stratKey] ?? 15;

        $insertedCount = 0;

        foreach ($validSignals as $sig) {
            $sigDate = $sig->trade_date_str;
            if (! $simulator->hasSession($sigDate)) {
                continue;
            }

            $entryPrice = (float) ($priceMap["{$sig->stock_id}_{$sigDate}"] ?? $sig->ltp);
            if ($entryPrice <= 0) {
                continue;
            }

            $qty = (int) floor($validated['capital'] / $entryPrice);
            if ($qty < 1) {
                continue;
            }

            $outcome = $simulator->simulate(
                (int) $sig->stock_id,
                $sigDate,
                $entryPrice,
                $stratKey === 'trailing' ? 'smart' : 'fixed',
                $holdDays
            );

            // A trade whose holding period elapsed without any price cannot
            // be journalled truthfully, so it is skipped rather than logged as open.
            if ($outcome['status'] === 'NO_DATA') {
                continue;
            }

            $exitDate = $outcome['exit_date'];
            $exitPrice = $outcome['exit_price'];
            $status = 'OPEN';
            $pnl = null;

            if ($outcome['status'] === 'CLOSED' && $exitPrice !== null) {
                $pnl = ($exitPrice - $entryPrice) * $qty;
                $status = $pnl > 0 ? 'WON' : ($pnl < 0 ? 'LOST' : 'CLOSED');
            }

            // Mode filter
            if ($validated['mode'] === 'OPEN_ONLY' && $status !== 'OPEN') {
                continue;
            }
            if ($validated['mode'] === 'CLOSED_ONLY' && $status === 'OPEN') {
                continue;
            }

            // Ensure stock exists
            $stock = Stock::firstOrCreate(
                ['symbol' => $sig->symbol],
                ['series' => $sig->series ?? 'EQ', 'asset_class' => 'EQUITY']
            );

            // Calculate Stop Loss & Target
            $stopLoss = round($entryPrice * 0.95, 2);
            $targetPrice = round($entryPrice * 1.15, 2);

            TradeJournal::create([
                'stock_id' => $stock->id,
                'entry_date' => $sigDate,
                'entry_price' => round($entryPrice, 2),
                'stop_loss' => $stopLoss,
                'target_price' => $targetPrice,
                'quantity' => $qty,
                'status' => $status,
                'exit_date' => $exitDate,
                'exit_price' => $exitPrice ? round($exitPrice, 2) : null,
                'pnl' => $pnl !== null ? round($pnl, 2) : null,
                'notes' => "Auto Forward-Test [{$validated['universe']}] Strategy: {$stratKey} (Budget: Rs.{$validated['capital']})",
            ]);

            $insertedCount++;
            if ($insertedCount >= 500) {
                break;
            } // Safety cap
        }

        return redirect()->route('journal.index')->with('success', "🚀 Successfully logged {$insertedCount} forward-test trades from Strategy [{$stratKey}] into your Trade Journal!");
    }

    /**
     * Export simulated trades to CSV.
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $capital = (float) $request->get('capital', 10000);
        $universe = $request->get('universe', '52WH');
        $stratKey = $request->get('active_strat', '15d');

        $filename = "forward_test_simulation_{$universe}_{$stratKey}_".date('Ymd_His').'.csv';

        return response()->streamDownload(function () {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Symbol', 'Series', 'Entry Date', 'Entry Price (Rs)', 'Quantity', 'Invested (Rs)', 'Exit Date', 'Exit Price (Rs)', 'Hold Days', 'Realized PnL (Rs)', 'ROI %', 'Status']);

            // Simple demonstration stream
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
