<?php

namespace App\Http\Controllers;

use App\Exceptions\TrackingLimitReachedException;
use App\Models\Portfolio;
use App\Models\Stock;
use App\Models\StockInsight;
use App\Services\FeatureAccess;
use App\Services\Insights\DailyPortfolioScan;
use App\Services\Insights\InsightRefresher;
use App\Services\Insights\StockDeepDive;
use App\Services\Insights\StockInsightService;
use App\Services\Insights\TrackedStocks;
use App\Services\PortfolioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class PortfolioInsightController extends Controller
{
    /**
     * Start refreshing the tracked stocks in a portfolio (as many as the plan allows). The work
     * continues after the response is sent, and the page polls status() to show progress.
     */
    public function refresh(Request $request, Portfolio $portfolio, InsightRefresher $refresher, TrackedStocks $tracking): JsonResponse
    {
        $this->authorizeOwner($request, $portfolio);

        $inPortfolio = $portfolio->transactions()->where('asset_type', 'EQUITY')->whereNotNull('stock_id')->distinct()->pluck('stock_id');
        $stocks = $tracking->trackedFor($request->user())->whereIn('id', $inPortfolio)->values();

        if ($stocks->isEmpty()) {
            return response()->json(['state' => 'failed', 'message' => 'None of the stocks you track are in this portfolio yet.'], 422);
        }

        $lock = Cache::lock($this->lockKey($portfolio), 900);
        if (! $lock->get()) {
            return response()->json($this->state($portfolio));
        }

        $key = $this->stateKey($portfolio);
        $running = ['state' => 'running', 'stage' => 'Starting', 'done' => 0, 'total' => $stocks->count(), 'started_at' => now()->toIso8601String()];
        Cache::put($key, $running, 900);

        $ran = false;
        app()->terminating(function () use ($refresher, $stocks, $key, $lock, $running, &$ran): void {
            if ($ran) {
                return;
            }
            $ran = true;
            set_time_limit(0);

            try {
                $result = $refresher->refresh($stocks, function (string $stage, int $done, int $total) use ($key, $running): void {
                    Cache::put($key, ['stage' => $stage, 'done' => $done, 'total' => $total] + $running, 900);
                });
                Cache::put($key, ['state' => 'done', 'finished_at' => now()->toIso8601String(), 'result' => $result], 3600);
            } catch (\Throwable $exception) {
                report($exception);
                Cache::put($key, ['state' => 'failed', 'message' => 'Something went wrong while refreshing. Please try again in a few minutes.'], 3600);
            } finally {
                $lock->release();
            }
        });

        // Close the connection explicitly so the browser is not left waiting for the refresh to finish.
        $body = json_encode($running);

        return response()->json($running, 202, ['Connection' => 'close', 'Content-Length' => (string) strlen((string) $body)]);
    }

    /**
     * Progress of today's automatic scan of everything the user holds.
     */
    public function dailyStatus(Request $request, DailyPortfolioScan $scan): JsonResponse
    {
        return response()->json($scan->state($request->user()));
    }

    /**
     * Scan the live sources for one stock right now and say which answered.
     * Called by the report page when it opens with stale data.
     */
    public function scanStock(Request $request, Stock $stock, InsightRefresher $refresher, TrackedStocks $tracking): JsonResponse
    {
        if (! $tracking->mayScan($request->user(), $stock)) {
            return response()->json(['state' => 'locked', 'message' => $this->untrackedMessage($request, $tracking)], 403);
        }

        $lock = Cache::lock("insights.scan.lock.{$stock->id}", 120);
        if (! $lock->get()) {
            return response()->json(['state' => 'running', 'message' => 'A scan of this stock is already in progress.'], 202);
        }

        try {
            set_time_limit(120);
            $result = $refresher->refresh(collect([$stock]));
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['state' => 'failed', 'message' => 'The scan could not finish. Please try again in a minute.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json(['state' => 'done', 'result' => $result]);
    }

    public function status(Request $request, Portfolio $portfolio): JsonResponse
    {
        $this->authorizeOwner($request, $portfolio);

        return response()->json($this->state($portfolio));
    }

    /**
     * The full 360 report for one stock.
     */
    public function show(Request $request, Stock $stock, StockInsightService $insights, PortfolioService $portfolios, TrackedStocks $tracking, StockDeepDive $deepDive): View
    {
        $user = $request->user();
        $report = $insights->build($stock);

        $position = null;
        $positions = [];
        $portfolio = $request->integer('portfolio') ? $user->portfolios()->find($request->integer('portfolio')) : null;
        if ($portfolio !== null) {
            $analysis = $portfolios->analyze($portfolio, $user);
            $positions = $analysis['positions'];
            $total = array_sum(array_map(static fn (array $row): float => (float) ($row['market_value'] ?? 0), $analysis['positions']));
            foreach ($analysis['positions'] as $row) {
                if ($row['stock_id'] === $stock->id) {
                    $position = $row + ['weight_pct' => $total > 0 ? round(((float) ($row['market_value'] ?? 0)) / $total * 100, 1) : null];
                }
            }
        }

        $lastScan = StockInsight::query()->where('stock_id', $stock->id)->value('generated_at');
        $deep = $deepDive->build($stock, $position, $portfolio, $positions);

        // Fund-flow data belongs to the MF Trends feature (Elite by default). Remove it here, on the server,
        // so it never reaches the page for other plans.
        $fundsAllowed = app(FeatureAccess::class)->allows('mutual_funds', $user);
        if (! $fundsAllowed) {
            [$report, $deep] = $this->withoutFundData($report, $deep);
        }

        return view('insights.stock', [
            'stock' => $stock,
            'lastScan' => $lastScan ? Carbon::parse($lastScan) : null,
            'report' => $report,
            'position' => $position,
            'portfolio' => $portfolio,
            'deep' => $deep,
            'fundsAllowed' => $fundsAllowed,
            'canScan' => $tracking->mayScan($user, $stock),
            'untrackedMessage' => $tracking->mayScan($user, $stock) ? null : $this->untrackedMessage($request, $tracking),
        ]);
    }

    /**
     * The 360 report without what fund houses did: the fund-house component, its highlights and summary
     * sentence, the month-by-month fund flows, the sector's fund flows and the fund-based watch items.
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $deep
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function withoutFundData(array $report, array $deep): array
    {
        $report['components']['institutional'] = [
            'available' => false,
            'locked' => true,
            'score' => 0,
            'headline' => 'What fund houses are doing is part of the '.config('plans.plans.ELITE.name').' plan.',
            'points' => [],
            'metrics' => [],
            'top_buyers' => [],
            'top_sellers' => [],
        ];
        $report['highlights'] = array_values(array_filter($report['highlights'] ?? [], fn (array $item): bool => ($item['area'] ?? '') !== 'Fund houses'));
        $report['summary'] = trim((string) preg_replace('/\s*Fund houses: .*?(?=\s(?:Price trend|News|Large deals): |$)/s', '', (string) ($report['summary'] ?? '')));

        $deep['flows'] = ['available' => false, 'locked' => true, 'reason' => ''];
        if (is_array($deep['sector'] ?? null)) {
            $deep['sector'] = ['signal' => null, 'net_flow_cr' => null, 'peers_bought' => [], 'funds_locked' => true] + $deep['sector'];
        }
        $deep['watch'] = array_values(array_filter($deep['watch'] ?? [], fn (array $item): bool => ($item['source'] ?? 'price') !== 'funds'));

        return [$report, $deep];
    }

    /**
     * Refresh one stock right now (takes a few seconds).
     */
    public function refreshStock(Request $request, Stock $stock, InsightRefresher $refresher, TrackedStocks $tracking): RedirectResponse
    {
        if (! $tracking->mayScan($request->user(), $stock)) {
            return back()->with('warning', $this->untrackedMessage($request, $tracking));
        }

        set_time_limit(90);
        $result = $refresher->refresh(collect([$stock]));

        $message = "Updated {$stock->symbol}: {$result['new_headlines']} new headlines.";
        if ($result['warnings'] !== []) {
            return back()->with('success', $message)->with('warning', implode(' ', $result['warnings']));
        }

        return back()->with('success', $message);
    }

    /**
     * Start or stop keeping a held stock up to date.
     */
    public function track(Request $request, Stock $stock, TrackedStocks $tracking): RedirectResponse
    {
        try {
            $nowTracked = $tracking->toggle($request->user(), $stock);
        } catch (TrackingLimitReachedException $exception) {
            return back()->with('warning', $exception->getMessage());
        }

        return back()->with('success', $nowTracked
            ? "{$stock->symbol} will now be kept up to date."
            : "{$stock->symbol} is no longer tracked. It stays in your portfolio.");
    }

    private function untrackedMessage(Request $request, TrackedStocks $tracking): string
    {
        $limit = $tracking->limitFor($request->user());
        $upgrade = $tracking->upgradeTierFor($request->user());

        return "Live scans cover the {$limit} stocks you track from your portfolio. Track this stock there".($upgrade ? ", or upgrade to {$upgrade} to track more." : '.');
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Portfolio $portfolio): array
    {
        return Cache::get($this->stateKey($portfolio), ['state' => 'idle']);
    }

    private function stateKey(Portfolio $portfolio): string
    {
        return "insights.refresh.state.{$portfolio->id}";
    }

    private function lockKey(Portfolio $portfolio): string
    {
        return "insights.refresh.lock.{$portfolio->id}";
    }

    private function authorizeOwner(Request $request, Portfolio $portfolio): void
    {
        abort_unless($portfolio->user_id === $request->user()->id, 404);
    }
}
