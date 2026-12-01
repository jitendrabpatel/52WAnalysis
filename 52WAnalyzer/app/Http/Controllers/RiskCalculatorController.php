<?php

namespace App\Http\Controllers;

use App\Models\Stock;
use App\Services\ArchiveMarketDataService;
use App\Services\Compliance;
use App\Services\TradeCandidateAnalyzer;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RiskCalculatorController extends Controller
{
    /**
     * Display the archive-assisted interactive risk calculator.
     */
    public function index(Request $request, ArchiveMarketDataService $marketData, TradeCandidateAnalyzer $analyzer, Compliance $compliance): View
    {
        // Same technical plans (swing-low / ATR stops) as the Breakout Scanner, best setups first.
        $latestDate = $marketData->latestArchiveDate();
        // Ready-made stops and targets are recommendations: only where SEBI rules allow (see Compliance).
        $candidates = $latestDate === null || ! $compliance->mayShowRecommendations($request->user()) ? collect() : $analyzer->analyse($marketData->candidatesFor($latestDate)->values(), $latestDate)
            ->sortByDesc(fn (object $candidate): float => $candidate->score * 1000 + $candidate->priority / 1000)
            ->values();
        $validated = $request->validate([
            'market_category' => ['nullable', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
        ]);
        $marketCategory = $validated['market_category'] ?? Stock::DEFAULT_MARKET_CATEGORY;
        $requestedSymbol = strtoupper(trim((string) $request->get('symbol', '')));
        $selectedCandidate = $candidates->first(
            static fn (object $candidate): bool => $candidate->stock->symbol === $requestedSymbol
        );
        $stock = $requestedSymbol !== ''
            ? Stock::query()->with('marketIndices:id,name')->where('symbol', $requestedSymbol)->first()
            : null;
        $latestQuote = $stock
            ? $marketData->latestQuotesForStockIds([$stock->getKey()])->get($stock->getKey())
            : null;
        $symbol = $requestedSymbol !== '' ? $requestedSymbol : '';
        $defaultEntry = $selectedCandidate->entry_price ?? $latestQuote?->price ?? 500.0;
        $entry = (float) $request->get('entry', $request->get('price', $defaultEntry));
        $useCandidatePlan = $selectedCandidate !== null
            && ! $request->has('entry')
            && ! $request->has('price')
            && ! $request->has('sl');
        $defaultStop = $useCandidatePlan ? $selectedCandidate->stop_loss : round($entry * 0.95, 2);
        $sl = (float) $request->get('sl', $defaultStop);
        $defaultTarget = $useCandidatePlan
            ? $selectedCandidate->target_2r
            : round($entry + (($entry - $sl) * 2), 2);
        $target = (float) $request->get(
            'target',
            $defaultTarget
        );
        $capital = (float) $request->get('capital', 500000.0);
        $riskPct = (float) $request->get('risk_pct', 1.0);
        $quoteDate = $latestQuote?->price_date ?? $selectedCandidate->archive_date ?? null;
        $quoteSource = $latestQuote?->source ?? ($selectedCandidate ? 'JSON archive snapshot' : null);
        $quotePrice = $latestQuote?->price ?? $selectedCandidate->entry_price ?? null;

        $topCandidates = $candidates
            ->filter(static fn (object $candidate): bool => $marketCategory === 'ALL'
                || $candidate->stock->marketCategoryKey() === $marketCategory)
            ->take(6);
        $archiveDate = $marketData->latestArchiveDate();
        $marketCategories = Stock::MARKET_CATEGORIES;

        return view('risk_calculator.index', compact(
            'symbol',
            'stock',
            'entry',
            'sl',
            'target',
            'capital',
            'riskPct',
            'topCandidates',
            'marketCategory',
            'marketCategories',
            'archiveDate',
            'quoteDate',
            'quoteSource',
            'quotePrice'
        ));
    }
}
