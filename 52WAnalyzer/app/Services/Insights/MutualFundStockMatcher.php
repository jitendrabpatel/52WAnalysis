<?php

namespace App\Services\Insights;

use App\Models\Stock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Many mutual-fund holding rows are not linked to a stock id: they carry only
 * the fund's own spelling of the company ("Reliance Industries Ltd."). This
 * finds those names for a stock without touching any stored data, using the
 * same strict official-name matching as the rest of the analyser (never a
 * guess from ticker symbols, which would confuse companies such as Reliance
 * Industries and Reliance Power).
 */
class MutualFundStockMatcher
{
    private const CACHE_KEY = 'insights.mf-name-map.v3';

    public function __construct(private readonly StockNameIndex $names) {}

    /**
     * Fund-reported names that belong to this stock but are not linked to it.
     *
     * @return list<string>
     */
    public function unlinkedNamesFor(Stock $stock): array
    {
        return $this->map()[$stock->id] ?? [];
    }

    public function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
        $this->names->flush();
    }

    /**
     * @return array<int, list<string>> stock id => fund-reported names
     */
    private function map(): array
    {
        return Cache::remember(self::CACHE_KEY, now()->addHours(12), function (): array {
            $map = [];
            foreach (DB::table('mutual_fund_holdings')->whereNull('stock_id')->distinct()->pluck('stock_name') as $name) {
                $stockId = $this->names->idFor((string) $name);
                if ($stockId !== null) {
                    $map[$stockId][] = (string) $name;
                }
            }

            return $map;
        });
    }
}
