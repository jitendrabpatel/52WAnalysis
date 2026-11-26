<?php

namespace App\Services\Insights;

use App\Exceptions\TrackingLimitReachedException;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\User;
use App\Services\FeatureAccess;
use Illuminate\Support\Collection;

/**
 * Which of a user's holdings are kept up to date. The plan sets how many
 * (config/insights.php); the user may choose which. Until they choose, the
 * largest holdings by invested amount are tracked.
 */
class TrackedStocks
{
    public function __construct(private readonly FeatureAccess $features) {}

    public function limitFor(User $user): int
    {
        if ($user->role === 'admin') {
            return (int) config('insights.admin_tracked_stock_limit', 200);
        }

        return (int) config('insights.tracked_stock_limits.'.$this->features->categoryFor($user), 20);
    }

    /**
     * The plan that raises the limit, or null when the user is already on the top plan.
     */
    public function upgradeTierFor(User $user): ?string
    {
        return $user->role === 'admin' ? null : config('insights.upgrade_path.'.$this->features->categoryFor($user));
    }

    /**
     * Every distinct stock the user holds, largest invested amount first.
     *
     * @return Collection<int, Stock>
     */
    public function held(User $user): Collection
    {
        $holdings = PortfolioTransaction::query()
            ->whereIn('portfolio_id', $user->portfolios()->select('portfolios.id'))
            ->where('asset_type', 'EQUITY')
            ->whereNotNull('stock_id')
            ->groupBy('stock_id')
            ->havingRaw("SUM(CASE WHEN transaction_type = 'BUY' THEN quantity WHEN transaction_type = 'SELL' THEN -quantity ELSE 0 END) > 0.000001")
            ->selectRaw("stock_id, SUM(CASE WHEN transaction_type = 'BUY' THEN quantity * COALESCE(unit_price, 0) ELSE 0 END) AS invested")
            ->orderByDesc('invested')
            ->orderBy('stock_id')
            ->pluck('stock_id');

        $stocks = Stock::query()->whereIn('id', $holdings)->get()->keyBy('id');

        return $holdings->map(fn (int $id): ?Stock => $stocks->get($id))->filter()->values();
    }

    /**
     * The stocks that are kept up to date for this user, within their plan's limit.
     *
     * @return Collection<int, Stock>
     */
    public function trackedFor(User $user): Collection
    {
        $held = $this->held($user);
        $chosen = $user->trackedStocks()->pluck('stocks.id')->all();
        $candidates = $chosen === [] ? $held : $held->whereIn('id', $chosen)->values();

        // Everything the user chose may have been sold since: fall back to the default.
        return ($candidates->isEmpty() ? $held : $candidates)->take($this->limitFor($user))->values();
    }

    public function isTracked(User $user, Stock $stock): bool
    {
        return $this->trackedFor($user)->contains('id', $stock->id);
    }

    /**
     * Whether live scans of this stock are open to the user: tracked stocks only, and any stock for admins.
     */
    public function mayScan(User $user, Stock $stock): bool
    {
        return $user->role === 'admin' || $this->isTracked($user, $stock);
    }

    /**
     * Start or stop tracking a held stock. Returns whether it is now tracked.
     *
     * @throws TrackingLimitReachedException when adding would pass the plan's limit
     */
    public function toggle(User $user, Stock $stock): bool
    {
        $held = $this->held($user);
        if (! $held->contains('id', $stock->id)) {
            throw new TrackingLimitReachedException('Add this stock to a portfolio before tracking it.');
        }

        $current = $this->trackedFor($user)->pluck('id')->all();
        if (in_array($stock->id, $current, true)) {
            // Pin the current choice first so removing one does not pull another holding in.
            $user->trackedStocks()->sync(array_values(array_diff($current, [$stock->id])));

            return false;
        }

        $limit = $this->limitFor($user);
        if (count($current) >= $limit) {
            $upgrade = $this->upgradeTierFor($user);

            throw new TrackingLimitReachedException(
                "Your plan keeps {$limit} stocks up to date. Stop tracking one first".($upgrade ? ", or upgrade to {$upgrade} to track more." : '.')
            );
        }

        $user->trackedStocks()->sync([...$current, $stock->id]);

        return true;
    }
}
