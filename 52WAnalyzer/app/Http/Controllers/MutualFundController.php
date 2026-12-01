<?php

namespace App\Http\Controllers;

use App\Http\Concerns\RespondsWithJson;
use App\Models\Stock;
use App\Services\FeatureAccess;
use App\Services\Insights\MutualFundStockMatcher;
use App\Services\MutualFundTrendService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MutualFundController extends Controller
{
    use RespondsWithJson;

    public function index(Request $request, MutualFundTrendService $trendService): View
    {
        $categories = $trendService->availableCategories();
        $amcs = $trendService->availableAmcs();
        $months = $trendService->availableMonths();
        // Starter shows the last three months; 12 months and the advanced filters come with mutual_funds_full.
        $fullAccess = app(FeatureAccess::class)->allows('mutual_funds_full', $request->user());
        $maxPeriods = min($fullAccess ? 12 : 3, max(1, $months->count() - 1));
        $sectors = Stock::query()
            ->whereNotNull('sector')
            ->where('sector', '!=', '')
            ->distinct()
            ->orderBy('sector')
            ->pluck('sector');

        $validated = $request->validate([
            'category' => ['nullable', 'string', Rule::in(['ALL', ...$categories->all()])],
            'amc' => ['nullable', 'string', Rule::in($amcs->all())],
            'total_periods' => ['nullable', 'integer', 'min:1', 'max:'.$maxPeriods],
            'target_count' => ['nullable', 'integer', 'min:1', 'max:'.$maxPeriods],
            'smart_filter' => ['nullable', Rule::in(['positive', 'negative'])],
            'search' => ['nullable', 'string', 'max:100'],
            'stock' => ['nullable', 'string', 'max:30'],
            'market_category' => ['nullable', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
            'sector' => ['nullable', 'string', Rule::in($sectors->all())],
            'market_cap_min' => ['nullable', 'numeric', 'min:0'],
            'market_cap_max' => ['nullable', 'numeric', 'min:0'],
            'holding_change_min' => ['nullable', 'numeric', 'min:-100', 'max:100'],
            'holding_change_max' => ['nullable', 'numeric', 'min:-100', 'max:100'],
            'scheme_code' => ['nullable', 'integer', 'min:1'],
        ]);

        if (! $fullAccess) {
            $validated = array_diff_key($validated, array_flip(['amc', 'scheme_code', 'market_cap_min', 'market_cap_max', 'holding_change_min', 'holding_change_max', 'smart_filter']));
        }
        $category = $validated['category'] ?? 'ALL';
        $totalPeriods = (int) ($validated['total_periods'] ?? min(3, $maxPeriods));
        $targetCount = (int) ($validated['target_count'] ?? min(2, $totalPeriods));
        $schemeCode = isset($validated['scheme_code']) ? (int) $validated['scheme_code'] : null;

        if ($targetCount > $totalPeriods) {
            throw ValidationException::withMessages([
                'target_count' => 'Target count cannot exceed the number of periods.',
            ]);
        }

        $marketCapMin = isset($validated['market_cap_min']) ? (float) $validated['market_cap_min'] : null;
        $marketCapMax = isset($validated['market_cap_max']) ? (float) $validated['market_cap_max'] : null;
        if ($marketCapMin !== null && $marketCapMax !== null && $marketCapMin > $marketCapMax) {
            throw ValidationException::withMessages([
                'market_cap_max' => 'Maximum market cap must be greater than or equal to the minimum.',
            ]);
        }

        $holdingChangeMin = isset($validated['holding_change_min'])
            ? (float) $validated['holding_change_min']
            : null;
        $holdingChangeMax = isset($validated['holding_change_max'])
            ? (float) $validated['holding_change_max']
            : null;
        if ($holdingChangeMin !== null && $holdingChangeMax !== null && $holdingChangeMin > $holdingChangeMax) {
            throw ValidationException::withMessages([
                'holding_change_max' => 'Maximum 1M holding change must be greater than or equal to the minimum.',
            ]);
        }

        // ?stock=SYMBOL narrows the page to one company (used by the 360 report's "Open in MF Trends").
        $focusStock = filled($validated['stock'] ?? null)
            ? Stock::query()->where('symbol', strtoupper($validated['stock']))->first()
            : null;
        $focus = $focusStock === null ? null : [
            'id' => $focusStock->id,
            'name' => $focusStock->company_name ?: $focusStock->symbol,
            'names' => app(MutualFundStockMatcher::class)->unlinkedNamesFor($focusStock),
        ];

        $matrix = $trendService->buildMatrix(
            $category,
            $totalPeriods,
            $targetCount,
            $validated['smart_filter'] ?? null,
            $validated['search'] ?? '',
            $validated['market_category'] ?? Stock::DEFAULT_MARKET_CATEGORY,
            $schemeCode,
            [
                'amc' => $validated['amc'] ?? null,
                'focus' => $focus,
                'sector' => $validated['sector'] ?? null,
                'market_cap_min' => $marketCapMin,
                'market_cap_max' => $marketCapMax,
                'holding_change_min' => $holdingChangeMin,
                'holding_change_max' => $holdingChangeMax,
            ]
        );

        return view('mutual_funds.index', [
            'matrix' => $matrix,
            'categories' => $categories,
            'amcs' => $amcs,
            'sectors' => $sectors,
            'months' => $months,
            'category' => $category,
            'amc' => $validated['amc'] ?? '',
            'sector' => $validated['sector'] ?? '',
            'marketCapMin' => $marketCapMin,
            'marketCapMax' => $marketCapMax,
            'holdingChangeMin' => $holdingChangeMin,
            'holdingChangeMax' => $holdingChangeMax,
            'totalPeriods' => $totalPeriods,
            'targetCount' => $targetCount,
            'smartFilter' => $validated['smart_filter'] ?? '',
            'search' => $validated['search'] ?? '',
            'focusStock' => $focusStock,
            'stockRequested' => $validated['stock'] ?? null,
            'marketCategory' => $validated['market_category'] ?? Stock::DEFAULT_MARKET_CATEGORY,
            'marketCategories' => Stock::MARKET_CATEGORIES,
            'maxPeriods' => $maxPeriods,
            'fullAccess' => $fullAccess,
            'schemeCode' => $schemeCode,
        ]);
    }

    /**
     * Fund houses buying or selling one stock between two months (JSON for the trend page's detail dialog).
     */
    public function stockActivity(Request $request, MutualFundTrendService $trendService): JsonResponse
    {
        $months = $trendService->availableMonths();
        // Accept plain dates whether the column stores "2026-10-01" or "2026-10-01 00:00:00".
        $storedMonths = $months->mapWithKeys(static fn (object $month): array => [substr((string) $month->holding_month, 0, 10) => $month->holding_month]);
        $validMonths = $storedMonths->keys()->all();
        $validated = $request->validate([
            'stock_id' => ['nullable', 'integer', 'min:1', 'required_without:stock_name'],
            'stock_name' => ['nullable', 'string', 'max:255', 'required_without:stock_id'],
            'older' => ['required', Rule::in($validMonths)],
            'newer' => ['required', Rule::in($validMonths), 'different:older'],
            'category' => ['nullable', 'string', 'max:100'],
            'amc' => ['nullable', 'string', 'max:150'],
            'scheme_code' => ['nullable', 'integer', 'min:1'],
        ]);

        $stockId = isset($validated['stock_id']) ? (int) $validated['stock_id'] : null;
        $stock = $stockId !== null ? Stock::query()->find($stockId) : null;
        $category = ($validated['category'] ?? 'ALL') === 'ALL' ? null : ($validated['category'] ?? null);

        $activity = $trendService->stockActivity(
            $stockId,
            $validated['stock_name'] ?? null,
            $storedMonths[$validated['older']],
            $storedMonths[$validated['newer']],
            $category,
            isset($validated['scheme_code']) ? (int) $validated['scheme_code'] : null,
            $validated['amc'] ?? null,
            $stock !== null ? app(MutualFundStockMatcher::class)->unlinkedNamesFor($stock) : [],
        );

        $labels = $months->pluck('month_label', 'holding_month');
        $olderStored = $storedMonths[$validated['older']];
        $newerStored = $storedMonths[$validated['newer']];

        return $this->jsonSuccess([
            'stock' => [
                'name' => ($validated['stock_name'] ?? null) ?: ($stock?->company_name ?: ($stock?->symbol ?? 'Unknown stock')),
                'symbol' => $stock?->symbol,
                'sector' => $stock?->sector,
                'market_category' => $stock?->marketCategoryLabel(),
            ],
            'period' => [
                'older' => $labels[$olderStored] ?? $validated['older'],
                'newer' => $labels[$newerStored] ?? $validated['newer'],
            ],
            'totals' => $activity['totals'],
            'amcs' => $activity['amcs'],
        ]);
    }
}
