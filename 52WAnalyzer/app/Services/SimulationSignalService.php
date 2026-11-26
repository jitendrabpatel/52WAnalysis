<?php

namespace App\Services;

use App\Models\Stock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Loads the raw entry signals (52-week highs, volume gainers or their
 * confluence) that every simulation starts from.
 */
class SimulationSignalService
{
    /**
     * @return Collection<int, object{stock_id: int, trade_date: string, ltp: mixed, p_change: mixed, symbol: string, series: ?string, consecutive_days: mixed}>
     */
    public function fetch(
        string $universe,
        string $fromDate,
        string $toDate,
        string $marketCategory = Stock::DEFAULT_MARKET_CATEGORY,
    ): Collection {
        if ($universe === 'VG') {
            $query = DB::table('daily_volume_gainers')
                ->join('stocks', 'daily_volume_gainers.stock_id', '=', 'stocks.id')
                ->whereDate('daily_volume_gainers.trade_date', '>=', $fromDate)
                ->whereDate('daily_volume_gainers.trade_date', '<=', $toDate);
            $this->applyMarketCategory($query, $marketCategory);

            return $query->select(
                'daily_volume_gainers.stock_id',
                'daily_volume_gainers.trade_date',
                'daily_volume_gainers.ltp',
                'daily_volume_gainers.p_change',
                'stocks.symbol',
                'stocks.series',
                DB::raw('NULL AS consecutive_days')
            )
                ->orderBy('daily_volume_gainers.trade_date')
                ->orderBy('daily_volume_gainers.stock_id')
                ->get();
        }

        $query = DB::table('daily_52w_highs')
            ->join('stocks', 'daily_52w_highs.stock_id', '=', 'stocks.id')
            ->whereDate('daily_52w_highs.trade_date', '>=', $fromDate)
            ->whereDate('daily_52w_highs.trade_date', '<=', $toDate);

        if ($universe === 'BOTH') {
            $query->join('daily_volume_gainers', function ($join): void {
                $join->on('daily_52w_highs.stock_id', '=', 'daily_volume_gainers.stock_id')
                    ->on('daily_52w_highs.trade_date', '=', 'daily_volume_gainers.trade_date');
            });
        }
        $this->applyMarketCategory($query, $marketCategory);

        return $query->select(
            'daily_52w_highs.stock_id',
            'daily_52w_highs.trade_date',
            'daily_52w_highs.ltp',
            'daily_52w_highs.p_change',
            'daily_52w_highs.consecutive_days',
            'stocks.symbol',
            'stocks.series'
        )
            ->orderBy('daily_52w_highs.trade_date')
            ->orderBy('daily_52w_highs.stock_id')
            ->get();
    }

    private function applyMarketCategory(Builder $query, string $marketCategory): void
    {
        if ($marketCategory !== 'ALL') {
            $query->whereIn(
                'stocks.id',
                Stock::query()->marketCategory($marketCategory)->select('id')
            );
        }
    }
}
