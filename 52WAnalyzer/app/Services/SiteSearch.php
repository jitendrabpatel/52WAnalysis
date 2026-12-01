<?php

namespace App\Services;

use App\Models\Stock;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The search behind the header search box: finds stocks, sectors, mutual-fund schemes and pages, and for
 * each stock shows where it appears across the modules (with the date it last did, so links land on data).
 * Every link carries the feature it needs; links the user's plan does not include point to the upgrade
 * page instead, and features hidden from the user are left out.
 */
class SiteSearch
{
    private const STOCK_LIMIT = 6;

    public function __construct(private readonly FeatureAccess $features) {}

    /**
     * @return array{
     *     term: string,
     *     stocks: array<int, array{stock: Stock, facts: array<int, string>, links: array<int, array<string, mixed>>}>,
     *     sectors: array<int, array{name: string, stocks: int, highs_today: int, links: array<int, array<string, mixed>>}>,
     *     funds: array<int, array{name: string, detail: string, links: array<int, array<string, mixed>>}>,
     *     pages: array<int, array<string, mixed>>,
     *     total: int
     * }
     */
    public function search(string $term, ?User $user): array
    {
        $term = trim(str_replace(['%', '_'], '', $term));
        $results = ['term' => $term, 'stocks' => [], 'sectors' => [], 'funds' => [], 'pages' => [], 'total' => 0];
        if (mb_strlen($term) < 2) {
            return $results;
        }

        $results['stocks'] = $this->stocks($term, $user);
        $results['sectors'] = $this->sectors($term, $user);
        $results['funds'] = $this->funds($term, $user);
        $results['pages'] = $this->pages($term, $user);
        $results['total'] = count($results['stocks']) + count($results['sectors']) + count($results['funds']) + count($results['pages']);

        return $results;
    }

    /**
     * Modules whose name matches the term, for the search suggestions.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pages(string $term, ?User $user): array
    {
        $needle = mb_strtolower(trim($term));
        if (mb_strlen($needle) < 2) {
            return [];
        }

        $pages = [];
        foreach (config('modules') as $module) {
            $haystack = mb_strtolower($module['label'].' '.($module['keywords'] ?? ''));
            if (! str_contains($haystack, $needle) || ! $this->moduleVisible($module, $user)) {
                continue;
            }
            $pages[] = $this->link($module['label'], route($module['route']), $module['feature'] ?? null, $user, $module['section']);
        }

        return $pages;
    }

    /**
     * @return array<int, array{stock: Stock, facts: array<int, string>, links: array<int, array<string, mixed>>}>
     */
    private function stocks(string $term, ?User $user): array
    {
        $needle = mb_strtolower($term);
        $stocks = Stock::query()
            ->with('marketIndices:id,name')
            ->where(function ($query) use ($needle): void {
                $query->whereRaw('LOWER(symbol) LIKE ?', [$needle.'%'])
                    ->orWhereRaw('LOWER(company_name) LIKE ?', ['%'.$needle.'%'])
                    ->orWhereRaw('LOWER(isin) = ?', [$needle]);
            })
            ->orderByRaw('CASE WHEN LOWER(symbol) = ? THEN 0 WHEN LOWER(symbol) LIKE ? THEN 1 ELSE 2 END', [$needle, $needle.'%'])
            ->orderBy('symbol')
            ->limit(self::STOCK_LIMIT)
            ->get();

        return $stocks->map(fn (Stock $stock): array => $this->stockResult($stock, $user))->all();
    }

    /**
     * @return array{stock: Stock, facts: array<int, string>, links: array<int, array<string, mixed>>}
     */
    private function stockResult(Stock $stock, ?User $user): array
    {
        $symbol = $stock->symbol;
        $category = $stock->marketCategoryKey();
        $facts = [];
        $links = [
            $this->link('360° stock view', route('insights.stock', $symbol), 'portfolio_insights', $user, 'News, fundamentals, technicals and AI reading'),
            $this->link('Research report', route('research.show', $symbol), 'research_reports', $user, 'Full research report with annual reports and call transcripts'),
        ];

        $lastHigh = DB::table('daily_52w_highs')->where('stock_id', $stock->id)->orderByDesc('trade_date')->first(['trade_date', 'consecutive_days', 'ltp']);
        $latestHighDate = DB::table('daily_52w_highs')->max('trade_date');
        if ($lastHigh !== null) {
            $date = $this->dateOnly($lastHigh->trade_date);
            $facts[] = $date === $this->dateOnly($latestHighDate)
                ? "On the latest 52-week high list ({$this->readable($date)}), streak {$lastHigh->consecutive_days} day".($lastHigh->consecutive_days == 1 ? '' : 's')
                : "Last made a 52-week high on {$this->readable($date)}";
            $links[] = $this->link('Momentum Dashboard', route('dashboard', ['search' => $symbol, 'date' => $date, 'category' => $category]), 'momentum_dashboard', $user, '52-week high on '.$this->readable($date));
        }

        $lastVolume = DB::table('daily_volume_gainers')->where('stock_id', $stock->id)->orderByDesc('trade_date')->first(['trade_date', 'week1_change']);
        if ($lastVolume !== null) {
            $date = $this->dateOnly($lastVolume->trade_date);
            $facts[] = "Volume gainer on {$this->readable($date)}".($lastVolume->week1_change !== null ? sprintf(' (volume %.1f× its 1-week average)', $lastVolume->week1_change) : '');
            $links[] = $this->link('Volume Gainers', route('volume-gainers.index', ['search' => $symbol, 'date' => $date, 'category' => $category]), 'volume_gainers', $user, 'Volume spike on '.$this->readable($date));
        }

        if ($lastHigh !== null || $lastVolume !== null) {
            $links[] = $this->link('Date Matrix', route('date-matrix.index', ['search' => $symbol, 'category' => $category, 'tab' => $lastHigh !== null ? '52wh' : 'vg']), 'date_matrix', $user, 'Day-by-day appearances');
            $links[] = $this->link('Re-Emergence', route('re-emergence.index', ['search' => $symbol, 'date' => 'ALL', 'market_category' => $category]), 're_emergence', $user, 'Returns to the lists after a gap');
        }

        $lastSetup = DB::table('trade_setups')->where('stock_id', $stock->id)->orderByDesc('trade_date')->first(['trade_date', 'status']);
        if ($lastSetup !== null) {
            $facts[] = "Trade setup on {$this->readable($this->dateOnly($lastSetup->trade_date))}";
            $links[] = $this->link('Breakout Scanner', route('trading-engine.candidates', ['search' => $symbol, 'market_category' => $category]), 'trading_engine', $user, 'Entry, stop and targets');
        }

        $latestMonth = DB::table('mutual_fund_holdings')->max('holding_month');
        $schemes = $latestMonth === null ? 0 : DB::table('mutual_fund_holdings')->where('stock_id', $stock->id)->where('holding_month', $latestMonth)->distinct()->count('scheme_code');
        if ($schemes > 0) {
            $facts[] = "Held by {$schemes} mutual-fund scheme".($schemes === 1 ? '' : 's').' ('.Carbon::parse($latestMonth)->format('M Y').')';
            $links[] = $this->link('MF Trends', route('mutual-funds.index', ['stock' => $symbol]), 'mutual_funds', $user, 'Which funds hold it and how that changed');
        }

        if ($user !== null) {
            $watchlists = DB::table('watchlist_stocks')->join('watchlists', 'watchlists.id', '=', 'watchlist_stocks.watchlist_id')
                ->where('watchlists.user_id', $user->id)->where('watchlist_stocks.stock_id', $stock->id)->pluck('watchlists.name');
            if ($watchlists->isNotEmpty()) {
                $facts[] = 'In your watchlist'.($watchlists->count() === 1 ? '' : 's').': '.$watchlists->implode(', ');
                $links[] = $this->link('Watchlists', route('watchlists.index'), 'watchlists', $user, 'Your saved lists');
            }
            $inPortfolio = DB::table('portfolio_transactions')->join('portfolios', 'portfolios.id', '=', 'portfolio_transactions.portfolio_id')
                ->where('portfolios.user_id', $user->id)->where('portfolio_transactions.stock_id', $stock->id)->exists();
            if ($inPortfolio) {
                $facts[] = 'In your portfolio';
                $links[] = $this->link('Portfolio', route('portfolio.index'), 'portfolio', $user, 'Your holdings and returns');
            }
        }

        if ($facts === []) {
            $facts[] = 'Not on any 52-week high or volume list in the stored history';
        }

        return ['stock' => $stock, 'facts' => $facts, 'links' => array_values(array_filter($links))];
    }

    /**
     * @return array<int, array{name: string, stocks: int, highs_today: int, links: array<int, array<string, mixed>>}>
     */
    private function sectors(string $term, ?User $user): array
    {
        $latestHighDate = DB::table('daily_52w_highs')->max('trade_date');
        $sectors = Stock::query()
            ->whereNotNull('sector')->where('sector', '!=', '')
            ->whereRaw('LOWER(sector) LIKE ?', ['%'.mb_strtolower($term).'%'])
            ->selectRaw('sector, COUNT(*) as stock_count')
            ->groupBy('sector')->orderBy('sector')->limit(6)->get();

        return $sectors->map(function (Stock $row) use ($latestHighDate, $user): array {
            $highsToday = $latestHighDate === null ? 0 : DB::table('daily_52w_highs')->join('stocks', 'stocks.id', '=', 'daily_52w_highs.stock_id')
                ->where('stocks.sector', $row->sector)->where('daily_52w_highs.trade_date', $latestHighDate)->count();

            return [
                'name' => (string) $row->sector,
                'stocks' => (int) $row->stock_count,
                'highs_today' => $highsToday,
                'links' => array_values(array_filter([
                    $this->link('Momentum Dashboard', route('dashboard', ['sector' => $row->sector, 'category' => 'ALL']), 'momentum_dashboard', $user, '52-week highs in this sector'),
                    $this->link('Volume Gainers', route('volume-gainers.index', ['sector' => $row->sector, 'category' => 'ALL']), 'volume_gainers', $user, 'Volume spikes in this sector'),
                    $this->link('MF Trends', route('mutual-funds.index', ['sector' => $row->sector]), 'mutual_funds', $user, 'Fund buying and selling in this sector'),
                ])),
            ];
        })->all();
    }

    /**
     * @return array<int, array{name: string, detail: string, links: array<int, array<string, mixed>>}>
     */
    private function funds(string $term, ?User $user): array
    {
        $schemes = DB::table('mutual_fund_holdings')
            ->select('scheme_code', 'scheme_name', 'amc', 'category')
            ->whereRaw('LOWER(scheme_name) LIKE ?', ['%'.mb_strtolower($term).'%'])
            ->distinct()->orderBy('scheme_name')->limit(6)->get();

        return $schemes->map(fn (object $scheme): array => [
            'name' => (string) $scheme->scheme_name,
            'detail' => collect([$scheme->amc, $scheme->category])->filter()->implode(' · '),
            'links' => array_values(array_filter([
                $this->link('MF Trends', route('mutual-funds.index', array_filter(['scheme_code' => $scheme->scheme_code])), 'mutual_funds', $user, 'Holdings and changes of this scheme'),
            ])),
        ])->all();
    }

    /**
     * A link the user can open, a locked link to the upgrade page, or null when the feature is hidden from them.
     *
     * @return array{label: string, url: string, detail: string|null, locked: bool, tier: string|null}|null
     */
    private function link(string $label, string $url, ?string $feature, ?User $user, ?string $detail = null): ?array
    {
        if ($feature === null || $this->features->allows($feature, $user)) {
            return ['label' => $label, 'url' => $url, 'detail' => $detail, 'locked' => false, 'tier' => null];
        }
        if ($this->features->isHiddenFor($feature, $user)) {
            return null;
        }
        $tier = $this->features->requiredTier($feature);

        return [
            'label' => $label,
            'url' => $user === null ? route('login') : route('pricing.index', ['required_tier' => $tier]),
            'detail' => $detail,
            'locked' => true,
            'tier' => $user === null ? null : $tier,
        ];
    }

    /**
     * @param  array<string, mixed>  $module
     */
    private function moduleVisible(array $module, ?User $user): bool
    {
        if ($user?->isAdmin()) {
            return true;
        }
        if (($module['admin_only'] ?? false) || (($module['auth_only'] ?? false) && $user === null)) {
            return false;
        }

        return ! isset($module['feature']) || ! $this->features->isHiddenFor($module['feature'], $user);
    }

    private function dateOnly(mixed $date): ?string
    {
        return $date === null ? null : substr((string) $date, 0, 10);
    }

    private function readable(?string $date): string
    {
        return $date === null ? '' : Carbon::parse($date)->format('j M Y');
    }
}
