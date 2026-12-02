<?php

namespace App\Http\Controllers;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\Stock;
use App\Models\User;
use App\Models\Watchlist;
use App\Services\FeatureAccess;
use App\Services\MutualFundTrendService;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\RedirectResponse;

class WatchlistController extends Controller
{
    public function index(Request $request, MutualFundTrendService $trendService): View
    {
        $validated = $request->validate([
            'market_category' => ['nullable', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
        ]);
        // A watchlist is the user's own list: show every stock on it unless they choose a board.
        $marketCategory = $validated['market_category'] ?? 'ALL';
        $watchlists = $request->user()
            ->watchlists()
            ->with(['stocks:id,symbol,company_name,series,asset_class,sector', 'stocks.marketIndices:id,name'])
            ->withCount('stocks')
            ->latest()
            ->get();

        if ($marketCategory !== 'ALL') {
            $watchlists->each(function (Watchlist $watchlist) use ($marketCategory): void {
                $watchlist->hidden_by_filter = $watchlist->stocks->reject(static fn (Stock $stock): bool => $stock->marketCategoryKey() === $marketCategory)->count();
                $watchlist->setRelation(
                    'stocks',
                    $watchlist->stocks
                        ->filter(static fn (Stock $stock): bool => $stock->marketCategoryKey() === $marketCategory)
                        ->values()
                );
            });
        }

        $stockIds = $watchlists
            ->flatMap(fn (Watchlist $watchlist): Collection => $watchlist->stocks->pluck('id'))
            ->unique()
            ->values();

        return view('watchlists.index', [
            'watchlists' => $watchlists,
            'latestHighs' => $this->latestHighs($stockIds),
            'latestVolumeGainers' => $this->latestVolumeGainers($stockIds),
            // Fund activity is part of the MF Trends feature (Elite by default).
            'fundActivityAllowed' => $fundActivityAllowed = app(FeatureAccess::class)->allows('mutual_funds', $request->user()),
            'mutualFundSignals' => $fundActivityAllowed ? $trendService->latestStockSignals($stockIds->all()) : collect(),
            'watchlistLimit' => 10,
            'stockLimit' => 100,
            'marketCategory' => $marketCategory,
            'marketCategories' => Stock::MARKET_CATEGORIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $watchlist = DB::transaction(function () use ($request, $validated): Watchlist {
            $user = User::query()
                ->whereKey($request->user()->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($user->watchlists()->count() >= 10) {
                throw ValidationException::withMessages([
                    'name' => 'You can create up to 10 watchlists.',
                ]);
            }

            return $user->watchlists()->create($validated);
        });

        return redirect()
            ->route('watchlists.index')
            ->with('success', "Watchlist “{$watchlist->name}” created.");
    }

    public function destroy(Request $request, Watchlist $watchlist): RedirectResponse
    {
        $request->user()
            ->watchlists()
            ->whereKey($watchlist->getKey())
            ->firstOrFail()
            ->delete();

        return redirect()
            ->route('watchlists.index')
            ->with('success', 'Watchlist deleted.');
    }

    public function addStock(Request $request, Watchlist $watchlist): RedirectResponse
    {
        $request->merge([
            'symbol' => mb_strtoupper(trim((string) $request->input('symbol'))),
        ]);

        $validated = $request->validate(
            [
                'symbol' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9&._-]*$/'],
            ]
        );

        /** @var array{stock: Stock, added: bool} $result */
        $result = DB::transaction(function () use ($request, $watchlist, $validated): array {
            $ownedWatchlist = $request->user()
                ->watchlists()
                ->whereKey($watchlist->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $stock = Stock::query()->where('symbol', $validated['symbol'])->first();

            if ($stock && $ownedWatchlist->stocks()->whereKey($stock->getKey())->exists()) {
                return ['stock' => $stock, 'added' => false];
            }

            if ($ownedWatchlist->stocks()->count() >= 100) {
                throw ValidationException::withMessages([
                    'symbol' => 'Each watchlist can track up to 100 stocks.',
                ]);
            }

            $stock ??= Stock::firstOrCreate(
                ['symbol' => $validated['symbol']],
                [
                    'company_name' => $validated['symbol'],
                    'series' => 'EQ',
                    'asset_class' => 'EQUITY',
                ]
            );
            $ownedWatchlist->stocks()->attach($stock->getKey());

            return ['stock' => $stock, 'added' => true];
        });
        $stock = $result['stock'];
        $added = $result['added'];

        $message = $added
            ? "{$stock->symbol} added to the watchlist."
            : "{$stock->symbol} is already on this watchlist.";

        return redirect()->route('watchlists.index')->with('success', $message);
    }

    public function removeStock(Request $request, Watchlist $watchlist, Stock $stock): RedirectResponse
    {
        $ownedWatchlist = $request->user()
            ->watchlists()
            ->whereKey($watchlist->getKey())
            ->firstOrFail();

        if (! $ownedWatchlist->stocks()->whereKey($stock->getKey())->exists()) {
            abort(404);
        }

        $ownedWatchlist->stocks()->detach($stock->getKey());

        return redirect()
            ->route('watchlists.index')
            ->with('success', "{$stock->symbol} removed from the watchlist.");
    }

    /**
     * @param  Collection<int, int>  $stockIds
     * @return Collection<int, Daily52wHigh>
     */
    private function latestHighs(Collection $stockIds): Collection
    {
        $records = collect();
        foreach ($stockIds->chunk(500) as $stockIdChunk) {
            $latestDates = Daily52wHigh::query()
                ->select('stock_id')
                ->selectRaw('MAX(trade_date) AS latest_trade_date')
                ->whereIn('stock_id', $stockIdChunk)
                ->groupBy('stock_id');

            $latestRows = Daily52wHigh::query()
                ->joinSub($latestDates, 'latest', function (JoinClause $join): void {
                    $join->on('daily_52w_highs.stock_id', '=', 'latest.stock_id')
                        ->on('daily_52w_highs.trade_date', '=', 'latest.latest_trade_date');
                })
                ->select([
                    'daily_52w_highs.stock_id',
                    'daily_52w_highs.trade_date',
                    'daily_52w_highs.p_change',
                    'daily_52w_highs.consecutive_days',
                ])
                ->get();

            foreach ($latestRows as $record) {
                $records->put((int) $record->stock_id, $record);
            }
        }

        return $records;
    }

    /**
     * @param  Collection<int, int>  $stockIds
     * @return Collection<int, DailyVolumeGainer>
     */
    private function latestVolumeGainers(Collection $stockIds): Collection
    {
        $records = collect();
        foreach ($stockIds->chunk(500) as $stockIdChunk) {
            $latestDates = DailyVolumeGainer::query()
                ->select('stock_id')
                ->selectRaw('MAX(trade_date) AS latest_trade_date')
                ->whereIn('stock_id', $stockIdChunk)
                ->groupBy('stock_id');

            $latestRows = DailyVolumeGainer::query()
                ->joinSub($latestDates, 'latest', function (JoinClause $join): void {
                    $join->on('daily_volume_gainers.stock_id', '=', 'latest.stock_id')
                        ->on('daily_volume_gainers.trade_date', '=', 'latest.latest_trade_date');
                })
                ->select([
                    'daily_volume_gainers.stock_id',
                    'daily_volume_gainers.trade_date',
                    'daily_volume_gainers.week1_change',
                    'daily_volume_gainers.week2_change',
                ])
                ->get();

            foreach ($latestRows as $record) {
                $records->put((int) $record->stock_id, $record);
            }
        }

        return $records;
    }
}
