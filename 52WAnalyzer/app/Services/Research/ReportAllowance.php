<?php

namespace App\Services\Research;

use App\Models\Stock;
use App\Models\User;
use App\Services\FeatureAccess;
use Illuminate\Support\Facades\DB;

/**
 * Monthly allowance of company analysis reports per plan (config/plans.php: 5 / 10 / 30, trial 3).
 * Opening a stock's report uses one report for the calendar month; opening it again that month,
 * regenerating it or downloading it is free. The admin has no limit.
 */
class ReportAllowance
{
    public function __construct(private readonly FeatureAccess $features) {}

    /**
     * Reports a month for this user, or null when unlimited (admin).
     */
    public function monthlyLimit(User $user): ?int
    {
        if ($user->isAdmin()) {
            return null;
        }

        $key = match ($this->features->categoryFor($user)) {
            'trial' => 'trial',
            'elite' => 'ELITE',
            'pro' => 'PRO',
            'starter' => 'STARTER',
            default => null,
        };

        return $key === null ? 0 : (int) config("plans.company_reports.{$key}", 0);
    }

    public function usedThisMonth(User $user): int
    {
        return DB::table('report_unlocks')->where('user_id', $user->id)->where('month', $this->month())->count();
    }

    public function remaining(User $user): ?int
    {
        $limit = $this->monthlyLimit($user);

        return $limit === null ? null : max(0, $limit - $this->usedThisMonth($user));
    }

    public function hasOpened(User $user, Stock $stock): bool
    {
        return $user->isAdmin() || DB::table('report_unlocks')
            ->where('user_id', $user->id)->where('stock_id', $stock->id)->where('month', $this->month())
            ->exists();
    }

    /**
     * Use one report of this month's allowance on the stock. False when none are left.
     */
    public function open(User $user, Stock $stock): bool
    {
        if ($this->hasOpened($user, $stock)) {
            return true;
        }

        return DB::transaction(function () use ($user, $stock): bool {
            // Lock the user's row so two quick clicks cannot both take the last report.
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            if (($this->remaining($user) ?? 1) < 1) {
                return false;
            }
            DB::table('report_unlocks')->insertOrIgnore(['user_id' => $user->id, 'stock_id' => $stock->id, 'month' => $this->month(), 'created_at' => now()]);

            return true;
        });
    }

    /**
     * Stocks opened this month, newest first.
     *
     * @return array<int, string>
     */
    public function openedSymbols(User $user): array
    {
        return DB::table('report_unlocks')->join('stocks', 'stocks.id', '=', 'report_unlocks.stock_id')
            ->where('report_unlocks.user_id', $user->id)->where('report_unlocks.month', $this->month())
            ->orderByDesc('report_unlocks.id')->pluck('stocks.symbol')->all();
    }

    private function month(): string
    {
        return now()->format('Y-m');
    }
}
