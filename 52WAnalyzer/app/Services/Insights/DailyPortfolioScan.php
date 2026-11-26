<?php

namespace App\Services\Insights;

use App\Models\Stock;
use App\Models\User;
use App\Services\FeatureAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Scans the stocks a user tracks (up to their plan's limit), automatically, once per day: the first time
 * they sign in (or open their portfolio) on a given day. The scan runs after
 * the page has been sent, so signing in is never slowed down, and progress is
 * kept in the cache for the Portfolio page to show.
 */
class DailyPortfolioScan
{
    public function __construct(
        private readonly InsightRefresher $refresher,
        private readonly FeatureAccess $features,
        private readonly TrackedStocks $tracked,
    ) {}

    /**
     * Start today's scan if the user is entitled to it, holds stocks and has
     * not been scanned yet today. Returns whether a scan was started.
     */
    public function startIfDue(User $user): bool
    {
        if (! $this->features->allows('portfolio_insights', $user) || $this->today() === $user->insights_scanned_on?->toDateString()) {
            return false;
        }

        $stocks = $this->stocksFor($user);
        if ($stocks->isEmpty()) {
            return false;
        }

        $lock = Cache::lock($this->lockKey($user), 900);
        if (! $lock->get()) {
            return false;
        }

        // Mark the day as done up front so a second page load cannot start a second scan.
        $user->forceFill(['insights_scanned_on' => $this->today()])->save();

        $key = $this->stateKey($user);
        $running = ['state' => 'running', 'stage' => 'Starting', 'done' => 0, 'total' => $stocks->count(), 'started_at' => now()->toIso8601String()];
        Cache::put($key, $running, 900);

        $ran = false;
        app()->terminating(function () use ($user, $stocks, $key, $lock, $running, &$ran): void {
            // Terminating callbacks stay registered if the app instance is reused (tests, Octane).
            if ($ran) {
                return;
            }
            $ran = true;
            set_time_limit(0);

            try {
                $result = $this->refresher->refresh($stocks, function (string $stage, int $done, int $total) use ($key, $running): void {
                    Cache::put($key, ['stage' => $stage, 'done' => $done, 'total' => $total] + $running, 900);
                });
                Cache::put($key, ['state' => 'done', 'finished_at' => now()->toIso8601String(), 'result' => $result], 21600);
            } catch (\Throwable $exception) {
                report($exception);
                // Let the next visit try again.
                $user->forceFill(['insights_scanned_on' => null])->save();
                Cache::put($key, ['state' => 'failed', 'message' => 'Today\'s automatic scan could not finish. It will be retried on your next visit.'], 3600);
            } finally {
                $lock->release();
            }
        });

        return true;
    }

    /**
     * Tell the browser a page is complete so it does not wait for the scan
     * that continues in the background after the response is sent.
     */
    public function closeConnection(Response $response): void
    {
        $response->headers->set('Connection', 'close');
        $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));
    }

    /**
     * @return array<string, mixed>
     */
    public function state(User $user): array
    {
        return Cache::get($this->stateKey($user), ['state' => 'idle']);
    }

    /**
     * The stocks the user keeps up to date: their chosen holdings, within their plan's limit.
     *
     * @return Collection<int, Stock>
     */
    public function stocksFor(User $user): Collection
    {
        return $this->tracked->trackedFor($user);
    }

    private function today(): string
    {
        return now('Asia/Kolkata')->toDateString();
    }

    private function stateKey(User $user): string
    {
        return "insights.daily.state.{$user->id}";
    }

    private function lockKey(User $user): string
    {
        return "insights.daily.lock.{$user->id}";
    }
}
