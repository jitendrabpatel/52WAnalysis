<?php

namespace App\Http\Controllers;

use App\Models\PatternMatch;
use App\Models\Stock;
use App\Models\TradeSetup;
use App\Services\ArchiveMarketDataService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TradingEngineController extends Controller
{
    /**
     * Display candidates derived from the latest imported 52-week-high and volume-gainer snapshots.
     */
    public function candidates(Request $request, ArchiveMarketDataService $marketData): View
    {
        $allCandidates = $marketData->latestCandidates();
        $validated = $request->validate([
            'market_category' => ['nullable', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
        ]);
        $marketCategory = $validated['market_category'] ?? Stock::DEFAULT_MARKET_CATEGORY;
        if ($marketCategory !== 'ALL') {
            $allCandidates = $allCandidates->filter(
                static fn (object $candidate): bool => $candidate->stock->marketCategoryKey() === $marketCategory
            );
        }

        $archiveDate = $marketData->latestArchiveDate();
        $totalCandidates = $allCandidates->count();
        $highCount = $allCandidates->whereIn('source_type', ['52WH', 'BOTH'])->count();
        $volumeCount = $allCandidates->whereIn('source_type', ['VG', 'BOTH'])->count();
        $confluenceCount = $allCandidates->where('source_type', 'BOTH')->count();

        if ($search = trim($request->get('search', ''))) {
            $search = mb_strtolower($search);
            $allCandidates = $allCandidates->filter(function (object $candidate) use ($search): bool {
                return str_contains(mb_strtolower($candidate->stock->symbol), $search)
                    || str_contains(mb_strtolower((string) $candidate->stock->company_name), $search);
            });
        }

        $setupType = $request->get('setup_type', 'ALL');
        if (in_array($setupType, ['52WH', 'VG', 'BOTH'], true)) {
            $allCandidates = $allCandidates->where('source_type', $setupType);
        }

        $minRr = (float) $request->get('min_rr', 0);
        if ($minRr > 0) {
            $allCandidates = $allCandidates->filter(
                static fn (object $candidate): bool => $candidate->rr_ratio >= $minRr
            );
        }

        $sort = $request->get('sort', 'priority');
        $sortKey = match ($sort) {
            'change_desc' => 'daily_change_pct',
            'volume_desc' => 'week1_change',
            default => 'priority',
        };
        $allCandidates = $allCandidates->sortByDesc($sortKey)->values();

        $perPage = 30;
        $page = LengthAwarePaginator::resolveCurrentPage();
        $candidates = new LengthAwarePaginator(
            $allCandidates->forPage($page, $perPage)->values(),
            $allCandidates->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );
        $marketCategories = Stock::MARKET_CATEGORIES;

        return view('trading_engine.candidates', compact(
            'candidates',
            'totalCandidates',
            'highCount',
            'volumeCount',
            'confluenceCount',
            'archiveDate',
            'marketCategory',
            'marketCategories'
        ));
    }

    /**
     * Display the Avoid List with clear rejection diagnostic reasons.
     */
    public function avoidList(Request $request)
    {
        $validated = $request->validate([
            'market_category' => ['nullable', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
        ]);
        $marketCategory = $validated['market_category'] ?? Stock::DEFAULT_MARKET_CATEGORY;
        $query = TradeSetup::with('stock.marketIndices')
            ->where('status', 'REJECTED');

        if ($marketCategory !== 'ALL') {
            $query->whereHas('stock', fn ($stockQuery) => $stockQuery->marketCategory($marketCategory));
        }

        if ($search = trim($request->get('search', ''))) {
            $query->whereHas('stock', function ($q) use ($search) {
                $q->where('symbol', 'LIKE', "%{$search}%")
                    ->orWhere('company_name', 'LIKE', "%{$search}%");
            });
        }

        if ($reason = $request->get('reason')) {
            if ($reason !== 'ALL') {
                $query->where('rejection_reason', 'LIKE', "%{$reason}%");
            }
        }

        $totalRejected = (clone $query)->count();
        $rejected = $query->orderBy('created_at', 'desc')->paginate(40)->withQueryString();
        $marketCategories = Stock::MARKET_CATEGORIES;

        return view('trading_engine.avoid', compact('rejected', 'totalRejected', 'marketCategory', 'marketCategories'));
    }

    /**
     * Display Technical Pattern Matches across all 23 patterns.
     */
    public function patterns(Request $request)
    {
        $validated = $request->validate([
            'market_category' => ['nullable', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
        ]);
        $marketCategory = $validated['market_category'] ?? Stock::DEFAULT_MARKET_CATEGORY;
        $availablePatterns = PatternMatch::distinct()
            ->orderBy('pattern_name', 'asc')
            ->pluck('pattern_name')
            ->toArray();

        $query = PatternMatch::with('stock.marketIndices');

        if ($marketCategory !== 'ALL') {
            $query->whereHas('stock', fn ($stockQuery) => $stockQuery->marketCategory($marketCategory));
        }

        if ($search = trim($request->get('search', ''))) {
            $query->whereHas('stock', function ($q) use ($search) {
                $q->where('symbol', 'LIKE', "%{$search}%");
            });
        }

        if ($pattern = $request->get('pattern')) {
            if ($pattern !== 'ALL') {
                $query->where('pattern_name', $pattern);
            }
        }

        if ($conf = $request->get('confidence')) {
            if ($conf !== 'ALL') {
                $query->where('confidence', '>=', (float) $conf);
            }
        }

        $totalPatterns = (clone $query)->count();
        $patterns = $query->orderBy('trade_date', 'desc')
            ->orderBy('confidence', 'desc')
            ->paginate(40)
            ->withQueryString();

        $marketCategories = Stock::MARKET_CATEGORIES;

        return view('trading_engine.patterns', compact(
            'patterns',
            'availablePatterns',
            'totalPatterns',
            'marketCategory',
            'marketCategories'
        ));
    }
}
