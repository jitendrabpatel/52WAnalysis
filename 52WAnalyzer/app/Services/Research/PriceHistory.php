<?php

namespace App\Services\Research;

use App\Models\Stock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Up to two years of daily prices for a stock (NSE, else BSE) and for the Nifty 50, from Yahoo
 * Finance's public chart data. Our own price table only goes back a few months, which is too short
 * for 52-week levels, the 200-day average or a one-year comparison with the market.
 */
class PriceHistory
{
    public const NIFTY = '^NSEI';

    /**
     * @return array<int, array{date: string, open: float, high: float, low: float, close: float, volume: int}>
     */
    public function forStock(Stock $stock): array
    {
        foreach ([$stock->symbol.'.NS', $stock->symbol.'.BO'] as $ticker) {
            $bars = $this->bars($ticker);
            if (count($bars) >= 20) {
                return $bars;
            }
        }

        return [];
    }

    /**
     * @return array<int, array{date: string, open: float, high: float, low: float, close: float, volume: int}>
     */
    public function nifty(): array
    {
        return $this->bars(self::NIFTY);
    }

    /**
     * @return array<int, array{date: string, open: float, high: float, low: float, close: float, volume: int}>
     */
    public function bars(string $ticker): array
    {
        return Cache::remember('research.prices.'.md5($ticker), now()->addHours(12), function () use ($ticker): array {
            try {
                $response = Http::timeout(20)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36'])
                    ->get('https://query1.finance.yahoo.com/v8/finance/chart/'.rawurlencode($ticker), ['range' => '2y', 'interval' => '1d']);
            } catch (ConnectionException) {
                return [];
            }

            $result = $response->successful() ? ($response->json('chart.result.0') ?? null) : null;
            if (! is_array($result)) {
                return [];
            }

            $quote = $result['indicators']['quote'][0] ?? [];
            $bars = [];
            foreach ($result['timestamp'] ?? [] as $index => $timestamp) {
                $close = $quote['close'][$index] ?? null;
                if ($close === null) {
                    continue;
                }
                $bars[] = [
                    'date' => gmdate('Y-m-d', (int) $timestamp + 19800),
                    'open' => (float) ($quote['open'][$index] ?? $close),
                    'high' => (float) ($quote['high'][$index] ?? $close),
                    'low' => (float) ($quote['low'][$index] ?? $close),
                    'close' => (float) $close,
                    'volume' => (int) ($quote['volume'][$index] ?? 0),
                ];
            }

            return $bars;
        });
    }
}
