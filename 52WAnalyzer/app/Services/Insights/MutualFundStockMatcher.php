<?php

namespace App\Services\Insights;

use App\Models\Stock;
use App\Services\MutualFundTrendService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Many mutual-fund holding rows arrive without a stock id: they carry only
 * the fund's own spelling of the company ("Reliance Industries Ltd."). This
 * finds those names for a stock, and linkUnlinked() saves the links, using the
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

    /**
     * Saves the link for every unlinked holding whose fund-reported name is exactly one stock's
     * official name. Holdings are linked per fund identifier (stock_key), so all months move together.
     *
     * @return int holding rows linked
     */
    public function linkUnlinked(): int
    {
        $this->flush();
        $linked = 0;
        $keys = DB::table('mutual_fund_holdings')
            ->whereNull('stock_id')
            ->select('stock_key')
            ->selectRaw('MAX(stock_name) AS stock_name')
            ->groupBy('stock_key')
            ->get();

        foreach ($keys as $key) {
            $stockId = $this->names->idFor((string) $key->stock_name);
            if ($stockId !== null) {
                $linked += DB::table('mutual_fund_holdings')
                    ->where('stock_key', $key->stock_key)
                    ->whereNull('stock_id')
                    ->update(['stock_id' => $stockId]);
            }
        }

        $this->flush();
        if ($linked > 0) {
            MutualFundTrendService::flushFacetCache();
        }

        return $linked;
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
