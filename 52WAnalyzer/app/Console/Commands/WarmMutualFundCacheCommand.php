<?php

namespace App\Console\Commands;

use App\Models\Stock;
use App\Services\MutualFundTrendService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('mutual-funds:warm-cache')]
#[Description('Prepare the MF Trends default views in advance, so visitors do not wait for the heavy month-on-month comparison')]
class WarmMutualFundCacheCommand extends Command
{
    /** Where the last warm-up is recorded, for Admin > System Health. */
    public const STATUS_KEY = 'mutual-funds.warm-up';

    /**
     * The views most visitors open: the page as it first loads, for the main board and for all stocks.
     */
    private const MARKET_CATEGORIES = [Stock::DEFAULT_MARKET_CATEGORY, 'ALL'];

    public function handle(MutualFundTrendService $trends): int
    {
        $started = microtime(true);
        $months = $trends->availableMonths();
        $trends->availableCategories();
        $trends->availableAmcs();
        if ($months->count() < 2) {
            $this->info('Fewer than two months of holdings: nothing to prepare.');

            return self::SUCCESS;
        }

        // The same defaults MutualFundController uses when the page opens without filters.
        $totalPeriods = min(3, min(12, $months->count() - 1));
        foreach (self::MARKET_CATEGORIES as $marketCategory) {
            $trends->buildMatrix('ALL', $totalPeriods, min(2, $totalPeriods), null, '', $marketCategory);
        }

        $seconds = round(microtime(true) - $started, 1);
        Cache::forever(self::STATUS_KEY, ['version' => MutualFundTrendService::cacheVersion(), 'at' => now()->toIso8601String(), 'seconds' => $seconds]);
        $this->info("MF Trends default views prepared in {$seconds} s.");

        return self::SUCCESS;
    }
}
