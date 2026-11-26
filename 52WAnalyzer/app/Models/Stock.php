<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Stock extends Model
{
    use HasFactory;

    public const DEFAULT_MARKET_CATEGORY = 'MAIN_BOARD';

    public const MARKET_CATEGORIES = [
        'ALL' => 'All categories',
        'MAIN_BOARD' => 'Main Board',
        'SME' => 'SME',
        'ETF' => 'ETF',
        'SGB' => 'Sovereign Gold Bond',
        'MF' => 'Mutual Fund',
        'INVIT' => 'InvIT',
        'REIT' => 'REIT',
        'OTHER' => 'Other',
    ];

    public const SUPPORTED_MARKET_SERIES = ['EQ', 'BE', 'SM', 'ST', 'BZ', 'ETF', 'GS', 'SGB', 'MF', 'IV', 'RE'];

    private const SPECIAL_ASSET_CLASSES = ['ETF', 'SGB', 'MF', 'INVIT', 'REIT'];

    protected $fillable = [
        'symbol',
        'company_name',
        'series',
        'asset_class',
        'sector',
        'market_cap_cr',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'market_cap_cr' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::saving(function (Stock $stock): void {
            $stock->synchronizeAssetClass();
        });
    }

    public static function assetClassForSeries(string $series): string
    {
        return match (strtoupper(trim($series))) {
            'ETF', 'GS' => 'ETF',
            'SGB' => 'SGB',
            'MF' => 'MF',
            'IV' => 'INVIT',
            'RE' => 'REIT',
            default => 'EQUITY',
        };
    }

    public function updateListingDetails(string $series, ?string $companyName = null): void
    {
        $series = strtoupper(trim($series));
        if ($series === '') {
            $series = 'EQ';
        }

        $this->series = $series;
        $companyName = $companyName !== null ? trim($companyName) : null;
        if ($companyName !== null && $companyName !== '' && $this->company_name !== $companyName) {
            $this->company_name = $companyName;
        }

        if (! $this->exists || $this->isDirty()) {
            $this->save();
        }
    }

    public function marketCategoryLabel(): string
    {
        return self::MARKET_CATEGORIES[$this->marketCategoryKey()];
    }

    public function marketCategoryKey(): string
    {
        $series = strtoupper(trim((string) $this->series));
        $assetClass = strtoupper(trim((string) $this->asset_class));
        $symbol = strtoupper((string) $this->symbol);

        if (in_array($series, ['SM', 'ST'], true) || str_ends_with($symbol, '-SM') || str_ends_with($symbol, '-ST')) {
            return 'SME';
        }

        if ($this->isExchangeTradedFund()) {
            return 'ETF';
        }

        if (in_array($assetClass, self::SPECIAL_ASSET_CLASSES, true)) {
            return $assetClass;
        }

        $seriesAssetClass = self::assetClassForSeries($series);
        if ($seriesAssetClass !== 'EQUITY') {
            return $seriesAssetClass;
        }

        if ($assetClass === 'EQUITY' && in_array($series, ['EQ', 'BE', 'BZ'], true)) {
            return 'MAIN_BOARD';
        }

        return 'OTHER';
    }

    #[Scope]
    protected function marketCategory(Builder $query, string $category): void
    {
        $specialSeries = [
            'ETF' => ['ETF', 'GS'],
            'SGB' => ['SGB'],
            'MF' => ['MF'],
            'INVIT' => ['IV'],
            'REIT' => ['RE'],
        ];

        if ($category === 'ALL') {
            return;
        }

        if ($category === 'SME') {
            $query->where(function (Builder $query): void {
                $query->whereIn('series', ['SM', 'ST'])
                    ->orWhere('symbol', 'like', '%-SM')
                    ->orWhere('symbol', 'like', '%-ST');
            });

            return;
        }

        if ($category === 'MAIN_BOARD') {
            $query->where('asset_class', 'EQUITY')
                ->whereIn('series', ['EQ', 'BE', 'BZ'])
                ->where('symbol', 'not like', '%-SM')
                ->where('symbol', 'not like', '%-ST');
            self::excludeEtfIndicators($query);

            return;
        }

        if ($category === 'ETF') {
            self::includeEtfIndicators($query);

            return;
        }

        if (isset($specialSeries[$category])) {
            $query->where(function (Builder $query) use ($category, $specialSeries): void {
                $query->where('asset_class', $category)
                    ->orWhere(function (Builder $query) use ($category, $specialSeries): void {
                        $query->whereNotIn('asset_class', self::SPECIAL_ASSET_CLASSES)
                            ->whereIn('series', $specialSeries[$category]);
                    });
            })->whereNotIn('series', ['SM', 'ST'])
                ->where('symbol', 'not like', '%-SM')
                ->where('symbol', 'not like', '%-ST');
            self::excludeEtfIndicators($query);

            return;
        }

        $query->where(function (Builder $query): void {
            $query->whereNull('asset_class')
                ->orWhereNotIn('asset_class', ['EQUITY', ...self::SPECIAL_ASSET_CLASSES])
                ->orWhere(function (Builder $query): void {
                    $query->where('asset_class', 'EQUITY')
                        ->where(function (Builder $query): void {
                            $query->whereNull('series')
                                ->orWhereNotIn('series', ['EQ', 'BE', 'BZ', 'SM', 'ST', 'ETF', 'GS', 'SGB', 'MF', 'IV', 'RE']);
                        });
                });
        })->where(function (Builder $query): void {
            $query->whereNull('series')
                ->orWhereNotIn('series', ['SM', 'ST', 'ETF', 'GS', 'SGB', 'MF', 'IV', 'RE']);
        })->where(function (Builder $query): void {
            $query->whereNull('symbol')
                ->orWhere('symbol', 'not like', '%-SM')
                ->where('symbol', 'not like', '%-ST');
        });
        self::excludeEtfIndicators($query);
    }

    private function synchronizeAssetClass(): void
    {
        $series = strtoupper(trim((string) $this->series));
        $existingAssetClass = strtoupper(trim((string) $this->asset_class));

        if (in_array($series, ['SM', 'ST'], true)) {
            $this->asset_class = 'EQUITY';

            return;
        }

        if ($this->isExchangeTradedFund()) {
            $this->asset_class = 'ETF';

            return;
        }

        $seriesAssetClass = self::assetClassForSeries($series);
        if ($seriesAssetClass !== 'EQUITY'
            || ! in_array($existingAssetClass, self::SPECIAL_ASSET_CLASSES, true)) {
            $this->asset_class = $seriesAssetClass;
        }
    }

    private function isExchangeTradedFund(): bool
    {
        $series = strtoupper(trim((string) $this->series));
        $assetClass = strtoupper(trim((string) $this->asset_class));
        $symbol = strtoupper(trim((string) $this->symbol));
        $companyName = strtoupper(trim((string) $this->company_name));

        return $assetClass === 'ETF'
            || in_array($series, ['ETF', 'GS'], true)
            || preg_match('/ETF$/', $symbol) === 1
            || preg_match('/\bETF\b|\bEXCHANGE[\s-]+TRADED[\s-]+FUND\b/', $companyName) === 1;
    }

    private static function excludeEtfIndicators(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->whereNull('asset_class')
                ->orWhere('asset_class', '!=', 'ETF');
        })
            ->whereNotIn('series', ['ETF', 'GS'])
            ->where(function (Builder $query): void {
                $query->whereNull('symbol')
                    ->orWhere('symbol', 'not like', '%ETF');
            })
            ->whereRaw("UPPER(COALESCE(company_name, '')) NOT LIKE ?", ['% ETF%'])
            ->whereRaw("UPPER(COALESCE(company_name, '')) NOT LIKE ?", ['ETF%'])
            ->whereRaw("UPPER(COALESCE(company_name, '')) NOT LIKE ?", ['%EXCHANGE TRADED FUND%'])
            ->whereRaw("UPPER(COALESCE(company_name, '')) NOT LIKE ?", ['%EXCHANGE-TRADED FUND%']);
    }

    private static function includeEtfIndicators(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->where('asset_class', 'ETF')
                ->orWhereIn('series', ['ETF', 'GS'])
                ->orWhere('symbol', 'like', '%ETF')
                ->orWhereRaw("UPPER(COALESCE(company_name, '')) LIKE ?", ['% ETF%'])
                ->orWhereRaw("UPPER(COALESCE(company_name, '')) LIKE ?", ['ETF%'])
                ->orWhereRaw("UPPER(COALESCE(company_name, '')) LIKE ?", ['%EXCHANGE TRADED FUND%'])
                ->orWhereRaw("UPPER(COALESCE(company_name, '')) LIKE ?", ['%EXCHANGE-TRADED FUND%']);
        })->where(function (Builder $query): void {
            $query->whereNull('series')
                ->orWhereNotIn('series', ['SM', 'ST']);
        })
            ->where('symbol', 'not like', '%-SM')
            ->where('symbol', 'not like', '%-ST');
    }

    public function daily52wHighs(): HasMany
    {
        return $this->hasMany(Daily52wHigh::class)->orderBy('trade_date', 'desc');
    }

    public function dailyVolumeGainers(): HasMany
    {
        return $this->hasMany(DailyVolumeGainer::class)->orderBy('trade_date', 'desc');
    }

    public function ohlcvBars(): HasMany
    {
        return $this->hasMany(OhlcvBar::class)->orderBy('bar_date', 'asc');
    }

    public function patternMatches(): HasMany
    {
        return $this->hasMany(PatternMatch::class)->orderBy('trade_date', 'desc');
    }

    public function momentumScores(): HasMany
    {
        return $this->hasMany(MomentumScore::class)->orderBy('trade_date', 'desc');
    }

    public function tradeSetups(): HasMany
    {
        return $this->hasMany(TradeSetup::class)->orderBy('trade_date', 'desc');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class)->orderBy('trade_date', 'desc');
    }

    public function tradeJournalEntries(): HasMany
    {
        return $this->hasMany(TradeJournal::class)->orderBy('entry_date', 'desc');
    }

    public function marketIndices(): BelongsToMany
    {
        return $this->belongsToMany(MarketIndex::class, 'index_stock', 'stock_id', 'market_index_id');
    }

    public function watchlists(): BelongsToMany
    {
        return $this->belongsToMany(Watchlist::class, 'watchlist_stocks')
            ->withPivot('notes')
            ->withTimestamps();
    }

    public function mutualFundHoldings(): HasMany
    {
        return $this->hasMany(MutualFundHolding::class);
    }
}
