<?php

namespace App\Services\Insights;

use App\Models\Stock;
use Illuminate\Support\Facades\Cache;

/**
 * Finds a stock from a company name as spelled by an exchange or a fund.
 * Matching is by exact official name, ignoring case, punctuation and words
 * like "Ltd" or "Limited". A name shared by two stocks is never matched: a
 * wrong match would mislead more than a missing one.
 */
class StockNameIndex
{
    private const CACHE_KEY = 'insights.stock-name-index.v1';

    /** @var array<string, int>|null */
    private ?array $index = null;

    public function idFor(string $name): ?int
    {
        return $this->index()[$this->compact($name)] ?? null;
    }

    public function compact(string $value): string
    {
        return str_replace(' ', '', $this->clean($value));
    }

    public function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
        $this->index = null;
    }

    /**
     * @return array<string, int> compact name => stock id (unambiguous names only)
     */
    private function index(): array
    {
        return $this->index ??= Cache::remember(self::CACHE_KEY, now()->addHours(12), function (): array {
            $seen = [];
            foreach (Stock::query()->whereNotNull('company_name')->get(['id', 'symbol', 'company_name']) as $stock) {
                // A bare symbol stored as the name carries no information to match on.
                if (mb_strtolower($stock->company_name) === mb_strtolower($stock->symbol)) {
                    continue;
                }
                $seen[$this->compact($stock->company_name)][] = $stock->id;
            }

            $index = [];
            foreach ($seen as $name => $ids) {
                if ($name !== '' && count($ids) === 1) {
                    $index[$name] = $ids[0];
                }
            }

            return $index;
        });
    }

    private function clean(string $name): string
    {
        $name = mb_strtolower($name);
        $name = str_replace('&', ' and ', $name);
        $name = preg_replace('/\b(limited|ltd|corporation|corp|company|co|the|inc|plc)\b\.?/u', ' ', $name) ?? $name;

        return trim(preg_replace('/[^a-z0-9 ]+/u', ' ', $name) ?? $name);
    }
}
