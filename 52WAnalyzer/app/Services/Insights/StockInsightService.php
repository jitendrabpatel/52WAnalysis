<?php

namespace App\Services\Insights;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\OhlcvBar;
use App\Models\Stock;
use App\Models\StockEvent;
use App\Models\StockInsight;
use App\Services\MutualFundTrendService;
use Carbon\CarbonImmutable;

/**
 * Builds the 360-degree reading of one stock from four independent views:
 * price trend, fund-house activity, large deals and news sentiment.
 *
 * Every component scores from -2 (weak) to +2 (strong) and explains itself in
 * plain words. The overall score is the weighted mean of whichever components
 * have data, so a stock with no news is not penalised for it.
 *
 * This is an information tool: it describes what the data shows. It does not
 * recommend buying or selling.
 */
class StockInsightService
{
    public const WEIGHTS = ['trend' => 0.35, 'institutional' => 0.25, 'news' => 0.25, 'deals' => 0.15];

    private const STRENGTHENING_AT = 0.5;

    public function __construct(
        private readonly MutualFundTrendService $mutualFunds,
        private readonly MutualFundStockMatcher $fundNames,
    ) {}

    /**
     * Build the report and store it as the stock's latest.
     */
    public function refresh(Stock $stock, ?CarbonImmutable $asOf = null): StockInsight
    {
        $report = $this->build($stock, $asOf);

        return StockInsight::query()->updateOrCreate(
            ['stock_id' => $stock->id],
            ['score' => $report['score'], 'label' => $report['label'], 'report' => $report, 'generated_at' => now()],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Stock $stock, ?CarbonImmutable $asOf = null): array
    {
        $asOf ??= CarbonImmutable::now();

        $components = [
            'trend' => $this->trend($stock),
            'institutional' => $this->institutional($stock),
            'news' => $this->news($stock, $asOf),
            'deals' => $this->deals($stock, $asOf),
        ];

        $weighted = 0.0;
        $weightSum = 0.0;
        foreach ($components as $name => $component) {
            if ($component['available']) {
                $weighted += self::WEIGHTS[$name] * $component['score'];
                $weightSum += self::WEIGHTS[$name];
            }
        }

        $score = $weightSum > 0 ? round($weighted / $weightSum, 2) : 0.0;
        $label = $weightSum === 0.0 ? 'Not enough data' : ($score >= self::STRENGTHENING_AT ? 'Strengthening' : ($score <= -self::STRENGTHENING_AT ? 'Weakening' : 'Neutral'));
        $confidence = round($weightSum, 2);

        return [
            'stock' => [
                'id' => $stock->id,
                'symbol' => $stock->symbol,
                'name' => $stock->company_name ?: $stock->symbol,
                'sector' => $stock->sector,
                'market_cap_cr' => $stock->market_cap_cr !== null ? (float) $stock->market_cap_cr : null,
                'market_category' => $stock->marketCategoryLabel(),
            ],
            'generated_at' => now()->toIso8601String(),
            'score' => $score,
            'label' => $label,
            'confidence' => $confidence,
            'confidence_label' => $confidence >= 0.8 ? 'High' : ($confidence >= 0.5 ? 'Medium' : 'Low'),
            'components' => $components,
            'summary' => $this->summary($label, $components),
            'highlights' => $this->highlights($components),
            'week' => $this->week($stock, $asOf),
            'links' => $this->links($stock),
        ];
    }

    // ---- trend ----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function trend(Stock $stock): array
    {
        $bars = OhlcvBar::query()
            ->where('stock_id', $stock->id)
            ->whereNotNull('close')
            ->orderByDesc('bar_date')
            ->limit(120)
            ->get(['bar_date', 'close', 'volume'])
            ->reverse()
            ->values();

        if ($bars->count() < 5) {
            return $this->unavailable('Not enough price history yet.');
        }

        $closes = $bars->map(fn ($bar): float => (float) $bar->close)->all();
        $volumes = $bars->map(fn ($bar): float => (float) $bar->volume)->all();
        $count = count($closes);
        $last = $closes[$count - 1];
        $lastDate = substr((string) $bars->last()->bar_date, 0, 10);

        $change = static fn (int $sessions): ?float => $count > $sessions && $closes[$count - 1 - $sessions] > 0
            ? ($last / $closes[$count - 1 - $sessions] - 1) * 100
            : null;
        $average = static fn (array $values): float => array_sum($values) / max(1, count($values));

        $ret5 = $change(5);
        $ret20 = $change(20);
        $ret60 = $change(60);
        $sma20 = $count >= 20 ? $average(array_slice($closes, -20)) : null;
        $sma50 = $count >= 50 ? $average(array_slice($closes, -50)) : null;
        $window = array_slice($closes, -min(60, $count));
        $high = max($window);
        $fromHigh = ($last / $high - 1) * 100;
        $previousVolumes = array_slice($volumes, -min(21, $count), -1);
        $volumeRatio = count($previousVolumes) >= 5 && $average($previousVolumes) > 0 ? $volumes[$count - 1] / $average($previousVolumes) : null;
        $dayChange = $count >= 2 && $closes[$count - 2] > 0 ? ($last / $closes[$count - 2] - 1) * 100 : 0.0;

        $since = CarbonImmutable::parse($lastDate)->subDays(30)->toDateString();
        $highDays = Daily52wHigh::query()->where('stock_id', $stock->id)->whereDate('trade_date', '>=', $since)->count();
        $gainerDays = DailyVolumeGainer::query()->where('stock_id', $stock->id)->whereDate('trade_date', '>=', $since)->count();

        $points = [];
        $reference = $ret20 ?? $ret5;
        if ($reference !== null) {
            $span = $ret20 !== null ? 'the last 20 sessions' : 'the last 5 sessions';
            $points[] = match (true) {
                $reference >= 10 => [0.8, 'Up '.number_format($reference, 1)."% over {$span}: strong upward momentum."],
                $reference >= 4 => [0.4, 'Up '.number_format($reference, 1)."% over {$span}."],
                $reference <= -10 => [-0.8, 'Down '.number_format(abs($reference), 1)."% over {$span}: sharp decline."],
                $reference <= -4 => [-0.4, 'Down '.number_format(abs($reference), 1)."% over {$span}."],
                default => [0.0, 'Little net change over '.$span.' ('.number_format($reference, 1).' %).'],
            };
        }
        if ($sma20 !== null) {
            $points[] = $last >= $sma20 ? [0.3, 'Trading above its 20-session average (₹'.number_format($sma20, 2).').'] : [-0.3, 'Trading below its 20-session average (₹'.number_format($sma20, 2).').'];
        }
        if ($sma50 !== null) {
            $points[] = $last >= $sma50 ? [0.3, 'Trading above its 50-session average (₹'.number_format($sma50, 2).').'] : [-0.3, 'Trading below its 50-session average (₹'.number_format($sma50, 2).').'];
        }
        $points[] = match (true) {
            $fromHigh >= -3 => [0.4, 'Within '.number_format(abs($fromHigh), 1).'% of its recent high.'],
            $fromHigh <= -20 => [-0.5, number_format(abs($fromHigh), 1).'% below its recent high.'],
            $fromHigh <= -12 => [-0.25, number_format(abs($fromHigh), 1).'% below its recent high.'],
            default => [0.0, number_format(abs($fromHigh), 1).'% below its recent high.'],
        };
        if ($highDays >= 3) {
            $points[] = [0.5, "Appeared on the 52-week-high list on {$highDays} of the last 30 days."];
        }
        if ($volumeRatio !== null && $volumeRatio >= 1.8) {
            $points[] = $dayChange >= 0
                ? [0.3, 'Latest session volume was '.number_format($volumeRatio, 1).'x its recent average on a rising day.']
                : [-0.3, 'Latest session volume was '.number_format($volumeRatio, 1).'x its recent average on a falling day.'];
        }

        return [
            'available' => true,
            'score' => $this->clamp(array_sum(array_column($points, 0))),
            'headline' => $this->trendHeadline($ret20 ?? $ret5, $sma20, $last),
            'points' => array_map(fn (array $point): array => ['impact' => $point[0], 'text' => $point[1]], $points),
            'metrics' => [
                'last_close' => round($last, 2),
                'as_of' => $lastDate,
                'sessions_of_data' => $count,
                'return_5d' => $ret5 !== null ? round($ret5, 2) : null,
                'return_20d' => $ret20 !== null ? round($ret20, 2) : null,
                'return_60d' => $ret60 !== null ? round($ret60, 2) : null,
                'sma_20' => $sma20 !== null ? round($sma20, 2) : null,
                'sma_50' => $sma50 !== null ? round($sma50, 2) : null,
                'from_recent_high_pct' => round($fromHigh, 2),
                'volume_vs_average' => $volumeRatio !== null ? round($volumeRatio, 2) : null,
                'days_on_52w_high_list' => $highDays,
                'days_as_volume_gainer' => $gainerDays,
            ],
            'series' => array_map(
                fn ($bar): array => [substr((string) $bar->bar_date, 0, 10), round((float) $bar->close, 2)],
                $bars->slice(-60)->values()->all()
            ),
        ];
    }

    private function trendHeadline(?float $reference, ?float $sma20, float $last): string
    {
        if ($reference === null) {
            return 'Early price history only.';
        }
        $direction = $reference >= 4 ? 'rising' : ($reference <= -4 ? 'falling' : 'range-bound');
        $position = $sma20 === null ? '' : ($last >= $sma20 ? ', above its 20-session average' : ', below its 20-session average');

        return ucfirst($direction).$position.'.';
    }

    // ---- institutional --------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function institutional(Stock $stock): array
    {
        $months = $this->mutualFunds->availableMonths();
        if ($months->count() < 2) {
            return $this->unavailable('Mutual fund holding data is not loaded yet.');
        }

        $newer = $months[0];
        $older = $months[1];
        $activity = $this->mutualFunds->stockActivity($stock->id, null, $older->holding_month, $newer->holding_month, null, null, null, $this->fundNames->unlinkedNamesFor($stock));
        $totals = $activity['totals'];
        $buying = (int) $totals['buying_funds'];
        $selling = (int) $totals['selling_funds'];

        if ($buying + $selling + (int) $totals['unchanged_funds'] === 0) {
            return $this->unavailable('No mutual fund holds this stock in the latest two months.');
        }

        $active = $buying + $selling;
        $net = $active > 0 ? ($buying - $selling) / $active : 0.0;
        $score = $this->clamp(2 * $net * min(1.0, $active / 5));

        $houses = collect($activity['amcs']);
        $buyers = $houses->filter(fn (array $house): bool => $house['net_delta'] > 0.005)->sortByDesc('net_delta')->take(5)->values()->all();
        $sellers = $houses->filter(fn (array $house): bool => $house['net_delta'] < -0.005)->sortBy('net_delta')->take(5)->values()->all();
        $period = $older->month_label.' → '.$newer->month_label;

        $points = [['impact' => round($score, 2), 'text' => "{$buying} fund schemes raised their weight and {$selling} cut it ({$period})."]];
        if ($totals['new_entries'] > 0) {
            $points[] = ['impact' => 0.2, 'text' => $totals['new_entries'].' scheme(s) bought it for the first time.'];
        }
        if ($totals['exits'] > 0) {
            $points[] = ['impact' => -0.2, 'text' => $totals['exits'].' scheme(s) exited the stock completely.'];
        }
        $unitsNet = (int) $houses->sum('shares_change');
        if (($score < 0 && $unitsNet > 0) || ($score > 0 && $unitsNet < 0)) {
            $points[] = ['impact' => 0.0, 'text' => 'Note: weights moved one way but total shares held moved the other way, so part of the change reflects price moves rather than trading.'];
        }

        return [
            'available' => true,
            'score' => $score,
            'headline' => $score >= 0.5 ? 'Fund houses are net adding.' : ($score <= -0.5 ? 'Fund houses are net trimming.' : 'Fund-house activity is mixed.'),
            'points' => $points,
            'metrics' => [
                'period' => $period,
                'schemes_buying' => $buying,
                'schemes_selling' => $selling,
                'schemes_unchanged' => (int) $totals['unchanged_funds'],
                'fund_houses' => (int) $totals['fund_houses'],
                'net_weight_change_pp' => (float) $totals['net_delta'],
                'net_units_change' => $unitsNet,
            ],
            'top_buyers' => array_map(fn (array $house): array => ['name' => $house['amc'], 'net_delta' => $house['net_delta'], 'schemes' => $house['buying']], $buyers),
            'top_sellers' => array_map(fn (array $house): array => ['name' => $house['amc'], 'net_delta' => $house['net_delta'], 'schemes' => $house['selling']], $sellers),
        ];
    }

    // ---- deals ----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function deals(Stock $stock, CarbonImmutable $asOf): array
    {
        $events = StockEvent::query()
            ->where('stock_id', $stock->id)
            ->whereIn('source', [StockEvent::SOURCE_BULK_DEAL, StockEvent::SOURCE_BLOCK_DEAL])
            ->whereDate('event_date', '>=', $asOf->subDays(30)->toDateString())
            ->orderByDesc('event_date')
            ->get();

        if ($events->isEmpty()) {
            return $this->unavailable('No bulk or block deals in the last 30 days.');
        }

        $scored = $events->filter(fn (StockEvent $event): bool => $event->importance >= 2);
        $list = $events->take(8)->map(fn (StockEvent $event): array => [
            'date' => $event->event_date->toDateString(),
            'kind' => $event->source === StockEvent::SOURCE_BLOCK_DEAL ? 'Block' : 'Bulk',
            'headline' => $event->headline,
            'sentiment' => $event->sentiment,
            'importance' => $event->importance,
            'client_type' => $event->meta['client_type'] ?? null,
            'net_value_cr' => $event->meta['net_value_cr'] ?? null,
            'reason' => $event->sentiment_reason,
        ])->values()->all();

        if ($scored->isEmpty()) {
            return ['available' => false, 'score' => 0.0, 'headline' => 'Only intraday trading-firm activity: no signal.', 'points' => [], 'metrics' => ['deals_30d' => $events->count()], 'deals' => $list];
        }

        $score = $this->clamp($this->weightedSentiment($scored->map(fn (StockEvent $event): array => [(float) $event->sentiment, $event->importance, $asOf->diffInDays($event->event_date, true), 7.0])->all(), 2.0));
        $buyValue = (float) $scored->filter(fn (StockEvent $event): bool => ($event->meta['direction'] ?? '') === 'BUY')->sum(fn (StockEvent $event): float => (float) ($event->meta['net_value_cr'] ?? 0));
        $sellValue = (float) $scored->filter(fn (StockEvent $event): bool => ($event->meta['direction'] ?? '') === 'SELL')->sum(fn (StockEvent $event): float => (float) ($event->meta['net_value_cr'] ?? 0));

        return [
            'available' => true,
            'score' => $score,
            'headline' => $buyValue > $sellValue * 1.5 ? 'Large investors have been net buyers.' : ($sellValue > $buyValue * 1.5 ? 'Large investors have been net sellers.' : 'Large-deal activity is balanced.'),
            'points' => [['impact' => $score, 'text' => 'Net bought ₹'.number_format($buyValue, 1).' Cr and net sold ₹'.number_format($sellValue, 1).' Cr in meaningful bulk/block deals over 30 days.']],
            'metrics' => ['deals_30d' => $events->count(), 'meaningful_deals' => $scored->count(), 'bought_cr' => round($buyValue, 2), 'sold_cr' => round($sellValue, 2)],
            'deals' => $list,
        ];
    }

    // ---- news -----------------------------------------------------------------------

    /**
     * News and official exchange filings about the company, plus its sector's news.
     * A filing counts one and a half times as much as a headline: it is the
     * company's own statement, not a journalist's reading of it.
     *
     * @return array<string, mixed>
     */
    private function news(Stock $stock, CarbonImmutable $asOf): array
    {
        $since = $asOf->subDays(14)->toDateString();
        $stockNews = StockEvent::query()->where('stock_id', $stock->id)->where('source', StockEvent::SOURCE_NEWS)
            ->whereDate('event_date', '>=', $since)->whereNotNull('sentiment')->orderByDesc('published_at')->get();
        $filings = StockEvent::query()->where('stock_id', $stock->id)->where('source', StockEvent::SOURCE_ANNOUNCEMENT)
            ->whereDate('event_date', '>=', $since)->whereNotNull('sentiment')->orderByDesc('published_at')->get();
        $sectorNews = $stock->sector
            ? StockEvent::query()->where('sector', $stock->sector)->where('source', StockEvent::SOURCE_SECTOR_NEWS)
                ->whereDate('event_date', '>=', $since)->whereNotNull('sentiment')->orderByDesc('published_at')->get()
            : collect();

        if ($stockNews->isEmpty() && $sectorNews->isEmpty() && $filings->isEmpty()) {
            return $this->unavailable('No recent news has been collected yet. Use Refresh to fetch it.');
        }

        $samples = [];
        foreach ($stockNews as $event) {
            $samples[] = [(float) $event->sentiment, $event->importance, $asOf->diffInDays($event->event_date, true), 5.0, 1.0];
        }
        // Routine paperwork (importance 1) carries no signal and is left out of the score.
        foreach ($filings->where('importance', '>=', 2) as $event) {
            $samples[] = [(float) $event->sentiment, $event->importance, $asOf->diffInDays($event->event_date, true), 7.0, 1.5];
        }
        foreach ($sectorNews as $event) {
            $samples[] = [(float) $event->sentiment, $event->importance, $asOf->diffInDays($event->event_date, true), 5.0, 0.4];
        }
        $score = $this->clamp($this->weightedSentiment($samples, 3.0));

        $format = fn (StockEvent $event): array => [
            'date' => $event->event_date->toDateString(),
            'headline' => $event->headline,
            'url' => $event->url,
            'publisher' => $event->publisher,
            'sentiment' => $event->sentiment,
            'importance' => $event->importance,
            'category' => $event->category,
            'reason' => $event->sentiment_reason,
            'classified_by' => $event->classified_by,
        ];
        $positive = $stockNews->where('sentiment', '>', 0)->count();
        $negative = $stockNews->where('sentiment', '<', 0)->count();
        $meaningfulFilings = $filings->where('importance', '>=', 2);

        return [
            'available' => true,
            'score' => $score,
            'headline' => $score >= 0.5 ? 'News and filings are positive.' : ($score <= -0.5 ? 'News and filings are negative.' : 'News and filings are mixed or neutral.'),
            'points' => [['impact' => $score, 'text' => "{$stockNews->count()} recent headlines about the company ({$positive} positive, {$negative} negative), {$meaningfulFilings->count()} exchange filings of substance and {$sectorNews->count()} headlines about its sector."]],
            'metrics' => [
                'company_headlines' => $stockNews->count(),
                'sector_headlines' => $sectorNews->count(),
                'filings' => $meaningfulFilings->count(),
                'positive' => $positive,
                'negative' => $negative,
            ],
            'company_news' => $stockNews->take(10)->map($format)->values()->all(),
            'filings' => $meaningfulFilings->take(10)->map($format)->values()->all(),
            'sector_news' => $sectorNews->take(6)->map($format)->values()->all(),
        ];
    }

    // ---- the last week at a glance ---------------------------------------------------

    /**
     * Everything that happened around the stock in the last seven days, from
     * every source, newest first and grouped by day.
     *
     * @return array<string, mixed>
     */
    private function week(Stock $stock, CarbonImmutable $asOf): array
    {
        $from = $asOf->subDays(6)->startOfDay();
        $events = StockEvent::query()
            ->where(function ($query) use ($stock): void {
                $query->where('stock_id', $stock->id);
                if ($stock->sector) {
                    $query->orWhere(fn ($sector) => $sector->whereNull('stock_id')->where('sector', $stock->sector)->where('source', StockEvent::SOURCE_SECTOR_NEWS));
                }
            })
            ->whereDate('event_date', '>=', $from->toDateString())
            ->orderByDesc('event_date')
            ->orderByDesc('published_at')
            ->orderByDesc('importance')
            ->get();

        $bySource = [];
        $tally = ['positive' => 0, 'negative' => 0, 'neutral' => 0, 'unscored' => 0];
        $days = [];
        foreach ($events as $event) {
            $label = $this->sourceLabel($event);
            $bySource[$label] = ($bySource[$label] ?? 0) + 1;
            $tally[$event->sentiment === null ? 'unscored' : ($event->sentiment > 0 ? 'positive' : ($event->sentiment < 0 ? 'negative' : 'neutral'))]++;

            $date = $event->event_date->toDateString();
            $days[$date]['date'] = $date;
            $days[$date]['label'] = $event->event_date->isToday() ? 'Today' : ($event->event_date->isYesterday() ? 'Yesterday' : $event->event_date->format('D, d M'));
            $days[$date]['items'][] = [
                'type' => match ($event->source) {
                    StockEvent::SOURCE_ANNOUNCEMENT => 'filing',
                    StockEvent::SOURCE_BULK_DEAL, StockEvent::SOURCE_BLOCK_DEAL => 'deal',
                    StockEvent::SOURCE_SECTOR_NEWS => 'sector',
                    default => 'news',
                },
                'source' => $label,
                'headline' => $event->headline,
                'url' => $event->url,
                'sentiment' => $event->sentiment,
                'importance' => $event->importance,
                'category' => $event->category,
                'reason' => $event->sentiment_reason,
                'time' => $event->published_at?->timezone('Asia/Kolkata')->format('H:i'),
            ];
        }
        arsort($bySource);

        return [
            'from' => $from->toDateString(),
            'to' => $asOf->toDateString(),
            'total' => $events->count(),
            'by_source' => $bySource,
            'sentiment' => $tally,
            'days' => array_values($days),
            'oldest_collected' => StockEvent::query()->where('stock_id', $stock->id)->where('source', StockEvent::SOURCE_ANNOUNCEMENT)->min('event_date'),
        ];
    }

    private function sourceLabel(StockEvent $event): string
    {
        return match ($event->source) {
            StockEvent::SOURCE_ANNOUNCEMENT => ($event->publisher ?: 'Exchange').' filing',
            StockEvent::SOURCE_BULK_DEAL, StockEvent::SOURCE_BLOCK_DEAL => 'NSE deal',
            default => $event->publisher ?: 'News',
        };
    }

    /**
     * Places worth opening for more detail. Screener and Google Finance
     * cannot be read automatically (no public feed, and their terms rule it
     * out), so they are offered as links instead.
     *
     * @return list<array{label: string, url: string, note: string}>
     */
    private function links(Stock $stock): array
    {
        $symbol = rawurlencode($stock->symbol);
        $scrip = StockEvent::query()->where('stock_id', $stock->id)->where('publisher', 'BSE')->whereNotNull('meta')->latest('id')->value('meta');
        $scripCode = is_string($scrip) ? (json_decode($scrip, true)['scrip_code'] ?? null) : ($scrip['scrip_code'] ?? null);
        $name = rawurlencode((string) ($stock->company_name ?: $stock->symbol));

        return array_values(array_filter([
            ['label' => 'Google Finance', 'url' => "https://www.google.com/finance/quote/{$symbol}:NSE", 'note' => 'Price, charts and news'],
            ['label' => 'Yahoo Finance', 'url' => "https://finance.yahoo.com/quote/{$symbol}.NS", 'note' => 'Quote, financials and analyst views'],
            ['label' => 'Moneycontrol', 'url' => "https://www.google.com/search?q=site%3Amoneycontrol.com+{$name}", 'note' => 'Opens a search of Moneycontrol'],
            ['label' => 'Screener', 'url' => "https://www.screener.in/company/{$symbol}/", 'note' => 'Ratios, financials and shareholding'],
            ['label' => 'NSE', 'url' => "https://www.nseindia.com/get-quotes/equity?symbol={$symbol}", 'note' => 'Quote, filings and deals'],
            ['label' => 'BSE', 'url' => $scripCode ? "https://www.bseindia.com/stock-share-price/-/{$symbol}/{$scripCode}/" : 'https://www.bseindia.com/corporates/ann.html', 'note' => 'Corporate announcements'],
        ]));
    }

    // ---- shared ---------------------------------------------------------------------

    /**
     * Importance- and recency-weighted mean sentiment, shrunk towards 0 when
     * there is little evidence.
     *
     * @param  list<array{0: float, 1: int, 2: float|int, 3: float, 4?: float}>  $samples  [sentiment, importance, age in days, half-life in days, extra weight]
     */
    private function weightedSentiment(array $samples, float $fullEvidenceAt): float
    {
        $weighted = 0.0;
        $total = 0.0;
        $evidence = 0.0;
        foreach ($samples as $sample) {
            [$sentiment, $importance, $age, $halfLife] = $sample;
            $extra = $sample[4] ?? 1.0;
            $weight = $importance * (0.5 ** (max(0, $age) / $halfLife)) * $extra;
            $weighted += $sentiment * $weight;
            $total += $weight;
            $evidence += $extra;
        }

        return $total > 0 ? ($weighted / $total) * min(1.0, $evidence / $fullEvidenceAt) : 0.0;
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailable(string $reason): array
    {
        return ['available' => false, 'score' => 0.0, 'headline' => $reason, 'points' => [], 'metrics' => []];
    }

    private function clamp(float $value): float
    {
        return round(max(-2.0, min(2.0, $value)), 2);
    }

    /**
     * @param  array<string, array<string, mixed>>  $components
     */
    private function summary(string $label, array $components): string
    {
        $names = ['trend' => 'Price trend', 'institutional' => 'Fund houses', 'news' => 'News', 'deals' => 'Large deals'];
        $parts = [];
        foreach ($components as $name => $component) {
            if ($component['available']) {
                $parts[] = $names[$name].': '.lcfirst(rtrim($component['headline'], '.')).'.';
            }
        }

        return $parts === []
            ? 'There is not enough data on this stock yet. Refresh to collect news and deals.'
            : "{$label}. ".implode(' ', $parts);
    }

    /**
     * The most important things to look at, automatically picked.
     *
     * @param  array<string, array<string, mixed>>  $components
     * @return list<array{tone: string, area: string, text: string, importance: int, date: ?string, url: ?string}>
     */
    private function highlights(array $components): array
    {
        $items = [];
        $tone = static fn (float|int|null $value): string => $value === null || abs($value) < 0.001 ? 'neutral' : ($value > 0 ? 'positive' : 'negative');

        foreach ($components['trend']['points'] ?? [] as $point) {
            if (abs($point['impact']) >= 0.4) {
                $items[] = ['tone' => $tone($point['impact']), 'area' => 'Trend', 'text' => $point['text'], 'importance' => abs($point['impact']) >= 0.5 ? 4 : 3, 'date' => null, 'url' => null];
            }
        }
        foreach ($components['institutional']['points'] ?? [] as $point) {
            if ($point['text'] !== '' && ($point['impact'] != 0.0 || str_starts_with($point['text'], 'Note'))) {
                $items[] = ['tone' => $tone($point['impact']), 'area' => 'Fund houses', 'text' => $point['text'], 'importance' => 4, 'date' => null, 'url' => null];
            }
        }
        foreach ($components['deals']['deals'] ?? [] as $deal) {
            if ($deal['importance'] >= 3 && $deal['sentiment'] !== 0) {
                $items[] = ['tone' => $tone($deal['sentiment']), 'area' => $deal['kind'].' deal', 'text' => $deal['headline'], 'importance' => $deal['importance'], 'date' => $deal['date'], 'url' => null];
            }
        }
        foreach ($components['news']['filings'] ?? [] as $filing) {
            if ($filing['importance'] >= 3 && $filing['sentiment'] !== 0) {
                $items[] = ['tone' => $tone($filing['sentiment']), 'area' => ($filing['publisher'] ?? 'Exchange').' filing', 'text' => preg_replace('/^(NSE|BSE) filing:\s*/', '', $filing['headline']), 'importance' => (int) $filing['importance'], 'date' => $filing['date'], 'url' => $filing['url']];
            }
        }
        foreach (array_merge($components['news']['company_news'] ?? [], array_slice($components['news']['sector_news'] ?? [], 0, 2)) as $article) {
            if ($article['importance'] >= 3 || abs((int) $article['sentiment']) >= 2) {
                $items[] = ['tone' => $tone($article['sentiment']), 'area' => ucfirst($article['category'] === 'general' ? 'News' : $article['category']), 'text' => $article['headline'], 'importance' => (int) $article['importance'], 'date' => $article['date'], 'url' => $article['url']];
            }
        }

        usort($items, static fn (array $left, array $right): int => [$right['importance'], (string) $right['date']] <=> [$left['importance'], (string) $left['date']]);

        return array_slice($items, 0, 8);
    }
}
