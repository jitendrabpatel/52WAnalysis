<?php

namespace App\Http\Controllers;

use App\Http\Concerns\RespondsWithJson;
use App\Models\Stock;
use App\Services\FeatureAccess;
use App\Services\FundFlows\FundFlowSignals;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Fund Flow Tracker: what fund managers actually bought and sold, mined from monthly holdings.
 */
class FundFlowSignalController extends Controller
{
    use RespondsWithJson;

    public const VIEWS = [
        'basket' => 'Fund-house basket',
        'unusual' => 'Unusual activity',
        'entries' => 'New entries & exits',
        'streaks' => 'Accumulation streaks',
        'breadth' => 'Ownership breadth',
        'sectors' => 'Sector shifts',
    ];

    /**
     * Views in the advanced tier (fund_flow_signals_advanced); the others come with fund_flow_signals.
     */
    public const ADVANCED_VIEWS = ['basket', 'streaks', 'breadth'];

    /**
     * Each view's two directions, first one is the default.
     */
    private const SIDES = [
        'basket' => ['buying' => 'Buying', 'selling' => 'Selling'],
        'unusual' => ['buying' => 'Unusual buying', 'selling' => 'Unusual selling'],
        'entries' => ['new' => 'New entries', 'exit' => 'Complete exits'],
        'streaks' => ['up' => 'Accumulating', 'down' => 'Distributing'],
        'breadth' => ['rising' => 'More holders', 'falling' => 'Fewer holders'],
        'sectors' => ['in' => 'Money flowing in', 'out' => 'Money flowing out'],
    ];

    public function index(Request $request, FundFlowSignals $signals): View|RedirectResponse
    {
        $months = $signals->months();
        $amcs = $signals->amcs();
        $categories = $signals->categories();
        $maxPeriods = max(1, $months->count());

        $validated = $request->validate([
            'view' => ['nullable', Rule::in(array_keys(self::VIEWS))],
            'amcs' => ['nullable', 'array', 'max:'.FundFlowSignals::MAX_BASKET_HOUSES],
            'amcs.*' => ['string', Rule::in($amcs->all())],
            'category' => ['nullable', 'string', Rule::in(['ALL', ...$categories->all()])],
            'month' => ['nullable', Rule::in($months->pluck('date')->all())],
            'periods' => ['nullable', 'integer', 'min:1', 'max:'.$maxPeriods],
            'side' => ['nullable', 'string'],
            'passive' => ['nullable', 'boolean'],
            'listings' => ['nullable', 'boolean'],
        ], [
            'amcs.max' => 'Choose up to '.FundFlowSignals::MAX_BASKET_HOUSES.' fund houses.',
        ]);

        // Advanced views, fund-house baskets, index funds and IPO allotments come with the advanced tier.
        $advanced = app(FeatureAccess::class)->allows('fund_flow_signals_advanced', $request->user());
        $view = $validated['view'] ?? 'unusual';
        if (! $advanced && in_array($view, self::ADVANCED_VIEWS, true)) {
            return redirect()->route('pricing.index', ['required_tier' => app(FeatureAccess::class)->requiredTier('fund_flow_signals_advanced')])
                ->with('error', 'That fund-flow view comes with the '.config('plans.plans.ELITE.name').' plan.');
        }
        if (! $advanced) {
            $validated = array_diff_key($validated, array_flip(['amcs', 'passive', 'listings']));
        }
        $side = array_key_exists($validated['side'] ?? '', self::SIDES[$view]) ? $validated['side'] : array_key_first(self::SIDES[$view]);
        $category = ($validated['category'] ?? 'ALL') === 'ALL' ? null : $validated['category'];
        $selectedAmcs = array_values(array_unique($validated['amcs'] ?? []));
        $periods = (int) ($validated['periods'] ?? min(3, $maxPeriods));
        $includePassive = (bool) ($validated['passive'] ?? false);
        $includeListings = (bool) ($validated['listings'] ?? false);
        $month = $months->firstWhere('date', $validated['month'] ?? null) ?? $months->first();

        $result = match (true) {
            $month === null => ['rows' => []],
            $view === 'basket' => $signals->basket($selectedAmcs, $category, $periods, $includePassive, $side),
            $view === 'unusual' => $signals->unusual($month['value'], $category, $includePassive, $side, $includeListings),
            $view === 'entries' => $signals->entriesAndExits($month['value'], $category, $includePassive, $side, $includeListings),
            $view === 'streaks' => $signals->streaks($category, $includePassive, $side),
            $view === 'sectors' => $signals->sectorShifts($periods, $category, $includePassive, $selectedAmcs, $side),
            default => $signals->breadth($periods, $category, $includePassive, $side, $includeListings),
        };

        return view('mutual_funds.signals', [
            'views' => self::VIEWS,
            'advancedViews' => self::ADVANCED_VIEWS,
            'advanced' => $advanced,
            'view' => $view,
            'sides' => self::SIDES[$view],
            'side' => $side,
            'result' => $result,
            'months' => $months,
            'month' => $month,
            'amcs' => $amcs,
            'categories' => $categories,
            'category' => $category ?? 'ALL',
            'selectedAmcs' => $selectedAmcs,
            'periods' => $periods,
            'maxPeriods' => $maxPeriods,
            'includePassive' => $includePassive,
            'includeListings' => $includeListings,
            'suggestedBasket' => $amcs->intersect(['HDFC Mutual Fund', 'PPFAS Mutual Fund', 'ICICI Prudential Mutual Fund', 'Helios Mutual Fund', 'Nippon India Mutual Fund'])->values()->all(),
        ]);
    }

    /**
     * The schemes behind a count on the page: which funds bought, sold, opened, exited or hold a stock.
     */
    public function schemes(Request $request, FundFlowSignals $signals): JsonResponse
    {
        $months = $signals->months()->pluck('date')->all();
        $validated = $request->validate([
            'stock_key' => ['required', 'string', 'max:255'],
            'from' => ['required', Rule::in($months)],
            'to' => ['required', Rule::in($months)],
            'category' => ['nullable', 'string', 'max:100'],
            'passive' => ['nullable', 'boolean'],
            'amcs' => ['nullable', 'array', 'max:'.FundFlowSignals::MAX_BASKET_HOUSES],
            'amcs.*' => ['string', 'max:150'],
            'exclude_amcs' => ['nullable', 'boolean'],
        ]);
        if ($validated['from'] > $validated['to']) {
            return $this->jsonError('The first month must not be after the last month.');
        }

        $category = ($validated['category'] ?? 'ALL') === 'ALL' ? null : $validated['category'];
        $detail = $signals->schemesFor($validated['stock_key'], $validated['from'], $validated['to'], $category, (bool) ($validated['passive'] ?? false), $validated['amcs'] ?? [], (bool) ($validated['exclude_amcs'] ?? false));
        $stock = $detail['stock_id'] ? Stock::query()->find($detail['stock_id'], ['id', 'symbol', 'sector']) : null;
        $labels = $signals->months()->pluck('label', 'date');

        return $this->jsonSuccess([
            'stock' => ['name' => $detail['stock_name'], 'symbol' => $stock?->symbol, 'sector' => $stock?->sector],
            'period' => [
                // Changes in month X are measured against the month before X.
                'from' => Carbon::parse($validated['from'])->subMonthNoOverflow()->format('M-y'),
                'to' => $labels[$validated['to']] ?? $validated['to'],
            ],
            'schemes' => $detail['schemes'],
        ]);
    }

    /**
     * The stocks behind one sector's flows (opened by clicking a sector on the Sector shifts view).
     */
    public function sectorStocks(Request $request, FundFlowSignals $signals): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['required', 'string', 'max:100'],
            'periods' => ['nullable', 'integer', 'min:1', 'max:'.max(1, $signals->months()->count())],
            'category' => ['nullable', 'string', 'max:100'],
            'passive' => ['nullable', 'boolean'],
            'amcs' => ['nullable', 'array', 'max:'.FundFlowSignals::MAX_BASKET_HOUSES],
            'amcs.*' => ['string', 'max:150'],
        ]);
        $periods = (int) ($validated['periods'] ?? 3);
        $category = ($validated['category'] ?? 'ALL') === 'ALL' ? null : $validated['category'];
        $window = $signals->months()->take(max(1, $periods));

        return $this->jsonSuccess([
            'sector' => $validated['sector'],
            'period' => [
                'from' => $window->isEmpty() ? '' : Carbon::parse($window->last()['date'])->subMonthNoOverflow()->format('M-y'),
                'to' => $window->first()['label'] ?? '',
            ],
            'stocks' => $signals->sectorStocks($validated['sector'], $periods, $category, (bool) ($validated['passive'] ?? false), $validated['amcs'] ?? []),
        ]);
    }
}
