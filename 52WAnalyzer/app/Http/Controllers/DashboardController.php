<?php

namespace App\Http\Controllers;

use App\Models\Daily52wHigh;
use App\Models\DailySummary;
use App\Models\DailyVolumeGainer;
use App\Models\Stock;
use App\Services\TradingCalendarService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DashboardController extends Controller
{
    /**
     * Display the Momentum Dashboard.
     */
    public function index(Request $request, TradingCalendarService $calendar): View
    {
        $sectors = Stock::query()
            ->whereNotNull('sector')
            ->where('sector', '!=', '')
            ->distinct()
            ->orderBy('sector')
            ->pluck('sector');
        $filters = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'category' => ['sometimes', 'string', 'in:'.implode(',', array_keys(Stock::MARKET_CATEGORIES))],
            'sector' => ['sometimes', 'nullable', 'string', Rule::in($sectors->all())],
            'market_cap_min' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'market_cap_max' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);
        $sector = $filters['sector'] ?? null;
        $marketCapMin = isset($filters['market_cap_min']) ? (float) $filters['market_cap_min'] : null;
        $marketCapMax = isset($filters['market_cap_max']) ? (float) $filters['market_cap_max'] : null;
        if ($marketCapMin !== null && $marketCapMax !== null && $marketCapMin > $marketCapMax) {
            throw ValidationException::withMessages([
                'market_cap_max' => 'Maximum market cap must be greater than or equal to the minimum.',
            ]);
        }

        $latestTradingDay = $calendar->getLatestTradingDay();
        $availableDates = Daily52wHigh::query()
            ->distinct()
            ->orderByDesc('trade_date')
            ->pluck('trade_date')
            ->map(fn ($date): string => date_create($date)->format('Y-m-d'))
            ->filter(fn (string $date): bool => $date <= $latestTradingDay && $calendar->isTradingDay($date))
            ->values()
            ->all();

        $requestedDate = $filters['date'] ?? null;
        $fallbackDates = $requestedDate === null
            ? $availableDates
            : array_values(array_filter($availableDates, fn (string $date): bool => $date <= $requestedDate));
        $selectedDate = in_array($requestedDate, $availableDates, true)
            ? $requestedDate
            : ($fallbackDates[0] ?? $availableDates[0] ?? $latestTradingDay);
        $dateWasAdjusted = $requestedDate !== null && $requestedDate !== $selectedDate;
        $category = $filters['category'] ?? Stock::DEFAULT_MARKET_CATEGORY;
        $applyStockFilters = static function (Builder $query) use (
            $category,
            $sector,
            $marketCapMin,
            $marketCapMax
        ): Builder {
            return $query->whereHas('stock', static function (Builder $stockQuery) use (
                $category,
                $sector,
                $marketCapMin,
                $marketCapMax
            ): void {
                $stockQuery->marketCategory($category);
                if ($sector !== null) {
                    $stockQuery->where('sector', $sector);
                }
                if ($marketCapMin !== null) {
                    $stockQuery->where('market_cap_cr', '>=', $marketCapMin);
                }
                if ($marketCapMax !== null) {
                    $stockQuery->where('market_cap_cr', '<=', $marketCapMax);
                }
            });
        };

        $summary52wh = $category === 'ALL'
            ? DailySummary::whereDate('trade_date', $selectedDate)->where('category', '52WH')->first()
            : null;
        $summaryVg = $category === 'ALL'
            ? DailySummary::whereDate('trade_date', $selectedDate)->where('category', 'VG')->first()
            : null;

        $query = $applyStockFilters(
            Daily52wHigh::with('stock.marketIndices')->whereDate('trade_date', $selectedDate)
        );

        if ($search = trim($request->get('search', ''))) {
            $query->whereHas('stock', function (Builder $query) use ($search): void {
                $query->where('symbol', 'LIKE', "%{$search}%")
                    ->orWhere('company_name', 'LIKE', "%{$search}%")
                    ->orWhere('sector', 'LIKE', "%{$search}%");
            });
        }

        if ($minStreak = (int) $request->get('min_streak', 0)) {
            $query->where('consecutive_days', '>=', $minStreak);
        }

        if ($status = $request->get('status')) {
            if ($status === 'new') {
                $query->where('is_new', true);
            } elseif ($status === 'continuing') {
                $query->where('is_new', false);
            }
        }

        $sort = $request->get('sort', 'streak_desc');
        match ($sort) {
            'streak_desc' => $query->orderBy('consecutive_days', 'desc')->orderBy('p_change', 'desc'),
            'p_change_desc' => $query->orderBy('p_change', 'desc'),
            'p_change_asc' => $query->orderBy('p_change', 'asc'),
            'ltp_desc' => $query->orderBy('ltp', 'desc'),
            'symbol_asc' => $query->join('stocks', 'stocks.id', '=', 'daily_52w_highs.stock_id')->orderBy('stocks.symbol', 'asc')->select('daily_52w_highs.*'),
            default => $query->orderBy('consecutive_days', 'desc'),
        };

        $records = $query->paginate(40)->withQueryString();
        $topStreaks = $applyStockFilters(
            Daily52wHigh::with('stock.marketIndices')->whereDate('trade_date', $selectedDate)
        )->orderByDesc('consecutive_days')->limit(5)->get();
        $topGainers = $applyStockFilters(
            Daily52wHigh::with('stock.marketIndices')->whereDate('trade_date', $selectedDate)
        )->orderByDesc('p_change')->limit(5)->get();

        $total52whCount = $applyStockFilters(
            Daily52wHigh::whereDate('trade_date', $selectedDate)
        )->count();
        $new52whCount = $applyStockFilters(
            Daily52wHigh::whereDate('trade_date', $selectedDate)
        )->where('is_new', true)->count();
        $continuingCount = $total52whCount - $new52whCount;
        $totalVgCount = $applyStockFilters(
            DailyVolumeGainer::whereDate('trade_date', $selectedDate)
        )->count();
        $categories = Stock::MARKET_CATEGORIES;

        return view('dashboard.index', compact(
            'availableDates',
            'selectedDate',
            'dateWasAdjusted',
            'category',
            'categories',
            'sectors',
            'sector',
            'marketCapMin',
            'marketCapMax',
            'summary52wh',
            'summaryVg',
            'records',
            'topStreaks',
            'topGainers',
            'total52whCount',
            'new52whCount',
            'continuingCount',
            'totalVgCount'
        ));
    }
}
