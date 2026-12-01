<?php

namespace App\Http\Controllers;

use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\User;
use App\Services\Brokers\BrokerManager;
use App\Services\FeatureAccess;
use App\Services\Insights\DailyPortfolioScan;
use App\Services\Insights\PortfolioInsightOverview;
use App\Services\Insights\TrackedStocks;
use App\Services\PortfolioService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\RedirectResponse;

class PortfolioController extends Controller
{
    public function index(Request $request, PortfolioService $portfolioService): Response
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'market_category' => ['nullable', Rule::in(array_keys(Stock::MARKET_CATEGORIES))],
        ]);
        // The user's own holdings: show all of them (SME included) unless they choose a board.
        $marketCategory = $validated['market_category'] ?? 'ALL';
        $portfolios = $user->portfolios()
            ->withCount('transactions')
            ->orderBy('name')
            ->get();
        $selectedPortfolio = null;

        if ($request->query->has('portfolio')) {
            $selectedPortfolio = $portfolios->firstWhere('id', $request->integer('portfolio'));
            if (! $selectedPortfolio) {
                abort(404);
            }
        } else {
            $selectedPortfolio = $portfolios->first();
        }

        $report = $selectedPortfolio
            ? $portfolioService->analyze($selectedPortfolio, $user)
            : null;
        $insightsAllowed = $report && app(FeatureAccess::class)->allows('portfolio_insights', $user);
        $tracking = app(TrackedStocks::class);
        $trackedIds = $insightsAllowed ? $tracking->trackedFor($user)->pluck('id')->all() : [];
        $insightOverview = $insightsAllowed
            ? app(PortfolioInsightOverview::class)->for($report['positions'], $trackedIds)
            : null;
        $trackingSummary = $insightsAllowed ? [
            'tracked' => count($trackedIds),
            'limit' => $tracking->limitFor($user),
            'held' => $tracking->held($user)->count(),
            'upgrade' => $tracking->upgradeTierFor($user),
        ] : null;
        if ($report && $marketCategory !== 'ALL') {
            $report['positions'] = array_values(array_filter(
                $report['positions'],
                static fn (array $position): bool => $position['market_category_key'] === $marketCategory
            ));
            $report['look_through']['stocks'] = array_values(array_filter(
                $report['look_through']['stocks'],
                static fn (array $stock): bool => $stock['market_category_key'] === $marketCategory
            ));
        }

        $brokers = app(BrokerManager::class);

        // First visit of the day: scan the user's holdings in the background.
        $dailyScan = app(DailyPortfolioScan::class);
        $scanStarted = $dailyScan->startIfDue($user);

        $response = response()->view('portfolio.index', [
            'dailyScan' => $dailyScan->state($user),
            'insightOverview' => $insightOverview,
            'trackingSummary' => $trackingSummary,
            'brokerProviders' => $brokers->all(),
            'brokerConnections' => $user->brokerConnections()->get(),
            'brokerRedirectUris' => collect(array_keys($brokers->all()))->mapWithKeys(fn (string $key): array => [$key => $brokers->redirectUri($key)])->all(),
            'portfolios' => $portfolios,
            'selectedPortfolio' => $selectedPortfolio,
            'report' => $report,
            'marketCategory' => $marketCategory,
            'marketCategories' => Stock::MARKET_CATEGORIES,
            'stocks' => Stock::query()
                ->where('is_active', true)
                ->orderBy('symbol')
                ->get(['symbol', 'company_name']),
        ]);

        if ($scanStarted) {
            $dailyScan->closeConnection($response);
        }

        return $response;
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('portfolios', 'name')->where('user_id', $request->user()->getKey()),
            ],
            'portfolio_type' => ['required', Rule::in(['MIXED', 'EQUITY', 'MUTUAL_FUND'])],
        ]);

        $portfolio = $request->user()->portfolios()->create($validated);

        return redirect()
            ->route('portfolio.index', ['portfolio' => $portfolio->getKey()])
            ->with('success', "Portfolio “{$portfolio->name}” created.");
    }

    public function destroy(Request $request, Portfolio $portfolio): RedirectResponse
    {
        $ownedPortfolio = $request->user()->portfolios()->findOrFail($portfolio->getKey());
        $ownedPortfolio->delete();

        return redirect()->route('portfolio.index')->with('success', 'Portfolio deleted.');
    }

    public function storeTransaction(
        Request $request,
        Portfolio $portfolio,
        PortfolioService $portfolioService
    ): RedirectResponse {
        $portfolio = $request->user()->portfolios()->findOrFail($portfolio->getKey());
        $assetType = mb_strtoupper(trim((string) $request->input('asset_type')));
        $transactionType = mb_strtoupper(trim((string) $request->input('transaction_type')));

        $request->merge([
            'symbol' => mb_strtoupper(trim((string) $request->input('symbol'))),
            'asset_type' => mb_strtoupper($assetType),
            'transaction_type' => mb_strtoupper($transactionType),
        ]);

        $validated = $request->validate([
            'asset_type' => ['required', Rule::in(['EQUITY', 'MUTUAL_FUND'])],
            'transaction_type' => ['required', Rule::in(['BUY', 'SELL', 'DIVIDEND'])],
            'transaction_date' => ['required', 'date', 'before_or_equal:today'],
            'symbol' => [
                Rule::requiredIf($assetType === 'EQUITY'),
                'nullable',
                'string',
                'max:30',
                Rule::exists('stocks', 'symbol'),
            ],
            'scheme_code' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
            'scheme_name' => [
                Rule::requiredIf($assetType === 'MUTUAL_FUND'),
                'nullable',
                'string',
                'max:255',
            ],
            'quantity' => [
                Rule::requiredIf(in_array($transactionType, ['BUY', 'SELL'], true)),
                'nullable',
                'numeric',
                'gt:0',
            ],
            'unit_price' => [
                Rule::requiredIf(in_array($transactionType, ['BUY', 'SELL'], true)),
                'nullable',
                'numeric',
                'gt:0',
            ],
            'amount' => [
                Rule::requiredIf($transactionType === 'DIVIDEND'),
                'nullable',
                'numeric',
                'gt:0',
            ],
            'fees' => ['nullable', 'numeric', 'min:0'],
            'external_id' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'symbol.exists' => 'Select a stock symbol from the existing stock database.',
        ]);

        $portfolioService->recordTransaction($portfolio, $validated);

        return redirect()
            ->route('portfolio.index', ['portfolio' => $portfolio->getKey()])
            ->with('success', 'Portfolio transaction recorded.');
    }

    public function destroyTransaction(
        Request $request,
        Portfolio $portfolio,
        PortfolioTransaction $transaction,
        PortfolioService $portfolioService
    ): RedirectResponse {
        $portfolio = $request->user()->portfolios()->findOrFail($portfolio->getKey());
        $portfolioService->deleteTransaction($portfolio, $transaction);

        return redirect()
            ->route('portfolio.index', ['portfolio' => $portfolio->getKey()])
            ->with('success', 'Portfolio transaction deleted.');
    }

    public function storePrice(Request $request, Portfolio $portfolio): RedirectResponse
    {
        $portfolio = $request->user()->portfolios()->findOrFail($portfolio->getKey());
        $validated = $request->validate([
            'asset_type' => ['required', Rule::in(['EQUITY', 'MUTUAL_FUND'])],
            'instrument_key' => ['required', 'string', 'max:150'],
            'price' => ['required', 'numeric', 'gt:0'],
            'price_date' => ['required', 'date', 'before_or_equal:today'],
        ]);

        $asset = $portfolio->transactions()
            ->where('asset_type', $validated['asset_type'])
            ->where('instrument_key', $validated['instrument_key'])
            ->latest('transaction_date')
            ->first();

        if (! $asset) {
            throw ValidationException::withMessages([
                'instrument_key' => 'This asset is not held in the selected portfolio.',
            ]);
        }

        $request->user()->portfolioAssetPrices()->updateOrCreate(
            [
                'asset_type' => $asset->asset_type,
                'instrument_key' => $asset->instrument_key,
            ],
            [
                'instrument_name' => $asset->instrument_name,
                'price' => $validated['price'],
                'price_date' => $validated['price_date'],
            ]
        );

        return redirect()
            ->route('portfolio.index', ['portfolio' => $portfolio->getKey()])
            ->with('success', 'Manual price/NAV override saved for your account.');
    }

    public function import(
        Request $request,
        Portfolio $portfolio,
        PortfolioService $portfolioService
    ): RedirectResponse {
        $portfolio = $request->user()->portfolios()->findOrFail($portfolio->getKey());
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'extensions:csv,txt', 'max:10240'],
        ]);
        $result = $portfolioService->importTransactions($portfolio, $validated['file']);

        return redirect()
            ->route('portfolio.index', ['portfolio' => $portfolio->getKey()])
            ->with('success', "Imported {$result['imported']} transactions; skipped {$result['skipped']} duplicates.");
    }

    public function importPrices(
        Request $request,
        Portfolio $portfolio,
        PortfolioService $portfolioService
    ): RedirectResponse {
        $portfolio = $request->user()->portfolios()->findOrFail($portfolio->getKey());
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'extensions:csv,txt', 'max:10240'],
        ]);
        $imported = $portfolioService->importPrices($portfolio, $request->user(), $validated['file']);

        return redirect()
            ->route('portfolio.index', ['portfolio' => $portfolio->getKey()])
            ->with('success', "Imported {$imported} current price/NAV rows.");
    }
}
