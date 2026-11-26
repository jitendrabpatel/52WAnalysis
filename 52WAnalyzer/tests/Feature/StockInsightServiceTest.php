<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\MutualFundHolding;
use App\Models\OhlcvBar;
use App\Models\Stock;
use App\Models\StockEvent;
use App\Models\StockInsight;
use App\Services\Insights\StockInsightService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class StockInsightServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private StockInsightService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->service = app(StockInsightService::class);
    }

    private function stock(string $symbol = 'ACME', array $extra = []): Stock
    {
        return Stock::create(array_merge(['symbol' => $symbol, 'company_name' => 'Acme Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY', 'sector' => 'Chemicals'], $extra));
    }

    /**
     * @param  list<float>  $closes  oldest first
     * @param  list<int>  $volumes
     */
    private function bars(Stock $stock, array $closes, array $volumes = []): void
    {
        $count = count($closes);
        foreach ($closes as $index => $close) {
            OhlcvBar::create([
                'stock_id' => $stock->id, 'bar_date' => now()->subDays($count - 1 - $index)->toDateString(),
                'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close, 'volume' => $volumes[$index] ?? 1000, 'source' => 'T',
            ]);
        }
    }

    private function event(Stock $stock, string $source, int $sentiment, int $importance, array $extra = []): StockEvent
    {
        static $counter = 0;

        return StockEvent::create(array_merge([
            'stock_id' => $stock->id, 'source' => $source, 'headline' => 'Event '.++$counter, 'event_date' => now()->toDateString(), 'published_at' => now(),
            'sentiment' => $sentiment, 'importance' => $importance, 'category' => 'general', 'classified_by' => 'llm', 'external_id' => 'e'.$counter,
            'url' => 'https://example.com/'.$counter, 'publisher' => 'Wire',
        ], $extra));
    }

    private function holding(string $scheme, string $month, string $label, float $weight, ?int $stockId, string $name = 'Acme Ltd.', string $amc = 'X AMC'): void
    {
        MutualFundHolding::create([
            'scheme_code' => crc32($scheme) % 100000, 'scheme_name' => $scheme, 'category' => 'Large Cap', 'amc' => $amc, 'stock_id' => $stockId,
            'stock_key' => 'K:'.$name, 'stock_name' => $name, 'month_label' => $label, 'holding_month' => $month, 'shares' => 100, 'weight_pct' => $weight, 'value_cr' => 1,
        ]);
    }

    // ---- trend -------------------------------------------------------------------------

    public function test_a_steadily_rising_stock_scores_strongly_positive_on_trend(): void
    {
        $stock = $this->stock();
        $this->bars($stock, array_map(fn (int $i): float => 100 + $i * 0.5, range(0, 59)), array_fill(0, 59, 1000) + [59 => 4000]);
        Daily52wHigh::create(['stock_id' => $stock->id, 'trade_date' => now()->subDays(1), 'ltp' => 129, 'p_change' => 1, 'consecutive_days' => 4]);
        Daily52wHigh::create(['stock_id' => $stock->id, 'trade_date' => now()->subDays(2), 'ltp' => 128, 'p_change' => 1, 'consecutive_days' => 3]);
        Daily52wHigh::create(['stock_id' => $stock->id, 'trade_date' => now()->subDays(3), 'ltp' => 127, 'p_change' => 1, 'consecutive_days' => 2]);

        $trend = $this->service->build($stock)['components']['trend'];

        $this->assertTrue($trend['available']);
        $this->assertGreaterThan(1.5, $trend['score']);
        $this->assertSame(129.5, $trend['metrics']['last_close']);
        $this->assertEqualsWithDelta(8.37, $trend['metrics']['return_20d'], 0.05);
        $this->assertSame(3, $trend['metrics']['days_on_52w_high_list']);
        $this->assertEqualsWithDelta(4.0, $trend['metrics']['volume_vs_average'], 0.01);
        $this->assertCount(60, $trend['series']);
        $this->assertStringContainsString('above its 20-session average', implode(' ', array_column($trend['points'], 'text')));
    }

    public function test_a_falling_stock_scores_negative_and_a_short_history_is_unavailable(): void
    {
        $falling = $this->stock('FALL');
        $this->bars($falling, array_map(fn (int $i): float => 150 - $i * 0.8, range(0, 59)));
        $short = $this->stock('NEW');
        $this->bars($short, [10, 11, 12]);

        $report = $this->service->build($falling);

        $this->assertLessThan(-1.0, $report['components']['trend']['score']);
        $this->assertSame('Weakening', $report['label']);
        $this->assertFalse($this->service->build($short)['components']['trend']['available']);
    }

    // ---- fund houses ---------------------------------------------------------------------

    public function test_fund_house_activity_scores_from_schemes_adding_versus_cutting(): void
    {
        $stock = $this->stock();
        foreach (['S1', 'S2', 'S3', 'S4', 'S5', 'S6'] as $index => $scheme) {
            $house = $index < 3 ? 'Alpha AMC' : ($index < 5 ? 'Beta AMC' : 'Gamma AMC');
            $this->holding($scheme, '2026-09-01', 'Sep-26', 2.0, $stock->id, 'Acme Ltd.', $house);
            $this->holding($scheme, '2026-10-01', 'Oct-26', $index === 5 ? 1.0 : 3.0, $stock->id, 'Acme Ltd.', $house);
        }

        $component = $this->service->build($stock)['components']['institutional'];

        $this->assertTrue($component['available']);
        $this->assertSame(5, $component['metrics']['schemes_buying']);
        $this->assertSame(1, $component['metrics']['schemes_selling']);
        $this->assertGreaterThan(1.0, $component['score']);
        $this->assertSame('Alpha AMC', $component['top_buyers'][0]['name']);
        $this->assertSame('Gamma AMC', $component['top_sellers'][0]['name']);
    }

    public function test_fund_rows_without_a_stock_id_are_found_through_the_official_company_name(): void
    {
        $stock = $this->stock('ACME', ['company_name' => 'Acme Industries Limited']);
        foreach (['S1', 'S2'] as $scheme) {
            $this->holding($scheme, '2026-09-01', 'Sep-26', 2.0, null, 'Acme Industries Ltd.');
            $this->holding($scheme, '2026-10-01', 'Oct-26', 4.0, null, 'Acme Industries Ltd.');
        }

        $component = $this->service->build($stock)['components']['institutional'];

        $this->assertTrue($component['available']);
        $this->assertSame(2, $component['metrics']['schemes_buying']);
    }

    public function test_without_fund_data_the_component_is_unavailable_with_a_reason(): void
    {
        $component = $this->service->build($this->stock())['components']['institutional'];

        $this->assertFalse($component['available']);
        $this->assertStringContainsString('not loaded', $component['headline']);
    }

    // ---- deals and news ----------------------------------------------------------------------

    public function test_deals_weigh_importance_and_ignore_trading_firm_noise(): void
    {
        $stock = $this->stock();
        $this->event($stock, 'block_deal', 2, 5, ['meta' => ['client_type' => 'institution', 'direction' => 'BUY', 'net_value_cr' => 120.0]]);
        $this->event($stock, 'bulk_deal', 2, 4, ['meta' => ['client_type' => 'institution', 'direction' => 'BUY', 'net_value_cr' => 40.0]]);
        $this->event($stock, 'bulk_deal', 0, 1, ['meta' => ['client_type' => 'trading_firm', 'direction' => 'SELL', 'net_value_cr' => 900.0]]);

        $deals = $this->service->build($stock)['components']['deals'];

        $this->assertTrue($deals['available']);
        $this->assertSame(2.0, $deals['score']);
        $this->assertSame(160.0, $deals['metrics']['bought_cr']);
        $this->assertSame(0.0, $deals['metrics']['sold_cr'], 'The 900 Cr trading-firm line must not count.');
        $this->assertSame(3, $deals['metrics']['deals_30d']);
        $this->assertStringContainsString('net buyers', $deals['headline']);
    }

    public function test_only_trading_firm_activity_means_no_deal_signal(): void
    {
        $stock = $this->stock();
        $this->event($stock, 'bulk_deal', 0, 1, ['meta' => ['client_type' => 'trading_firm', 'direction' => 'BUY', 'net_value_cr' => 10.0]]);

        $deals = $this->service->build($stock)['components']['deals'];

        $this->assertFalse($deals['available']);
        $this->assertStringContainsString('no signal', $deals['headline']);
    }

    public function test_news_sentiment_is_shrunk_when_evidence_is_thin_and_grows_with_more_headlines(): void
    {
        $stock = $this->stock();
        $this->event($stock, 'news', 2, 5);
        $thin = $this->service->build($stock)['components']['news']['score'];

        $this->event($stock, 'news', 2, 4);
        $this->event($stock, 'news', 2, 3);
        $solid = $this->service->build($stock)['components']['news']['score'];

        $this->assertEqualsWithDelta(0.67, $thin, 0.02, 'One headline is weak evidence.');
        $this->assertSame(2.0, $solid);
    }

    public function test_old_news_counts_for_less_and_sector_news_counts_for_less_than_company_news(): void
    {
        $stock = $this->stock();
        $this->event($stock, 'news', 2, 3, ['event_date' => now()->subDays(13)->toDateString()]);
        $this->event($stock, 'news', -2, 3);
        $this->event($stock, 'news', -2, 3);
        $mixed = $this->service->build($stock)['components']['news']['score'];

        $this->assertLessThan(-0.5, $mixed, 'Fresh bad news outweighs a stale good headline.');

        StockEvent::create(['stock_id' => null, 'sector' => 'Chemicals', 'source' => 'sector_news', 'headline' => 'Sector soars', 'event_date' => now()->toDateString(), 'published_at' => now(), 'sentiment' => 2, 'importance' => 5, 'classified_by' => 'llm', 'external_id' => 'sector-1']);
        $withSector = $this->service->build($stock)['components']['news'];

        $this->assertGreaterThan($mixed, $withSector['score']);
        $this->assertSame(1, $withSector['metrics']['sector_headlines']);
        $this->assertSame('Sector soars', $withSector['sector_news'][0]['headline']);
    }

    public function test_unscored_headlines_are_ignored_until_classified(): void
    {
        $stock = $this->stock();
        StockEvent::create(['stock_id' => $stock->id, 'source' => 'news', 'headline' => 'Unscored', 'event_date' => now()->toDateString(), 'external_id' => 'u1', 'importance' => 2]);

        $this->assertFalse($this->service->build($stock)['components']['news']['available']);
    }

    // ---- overall reading ----------------------------------------------------------------------

    public function test_the_overall_score_averages_only_the_components_that_have_data(): void
    {
        $stock = $this->stock();
        $this->bars($stock, array_map(fn (int $i): float => 100 + $i * 0.5, range(0, 59)));

        $onlyTrend = $this->service->build($stock);

        $this->assertSame($onlyTrend['components']['trend']['score'], $onlyTrend['score'], 'Missing components must not drag the score towards zero.');
        $this->assertSame(0.35, $onlyTrend['confidence']);
        $this->assertSame('Low', $onlyTrend['confidence_label']);

        $this->event($stock, 'news', -2, 5);
        $this->event($stock, 'news', -2, 5);
        $this->event($stock, 'news', -2, 5);
        $withNews = $this->service->build($stock);

        $expected = (0.35 * $withNews['components']['trend']['score'] + 0.25 * $withNews['components']['news']['score']) / 0.60;
        $this->assertEqualsWithDelta($expected, $withNews['score'], 0.01);
        $this->assertSame('Medium', $withNews['confidence_label']);
    }

    public function test_a_stock_with_no_data_says_so_instead_of_inventing_a_reading(): void
    {
        $report = $this->service->build($this->stock());

        $this->assertSame('Not enough data', $report['label']);
        $this->assertSame(0.0, $report['score']);
        $this->assertSame([], $report['highlights']);
        $this->assertStringContainsString('not enough data', $report['summary']);
    }

    public function test_highlights_surface_the_most_important_items_with_their_links(): void
    {
        $stock = $this->stock();
        $this->bars($stock, array_map(fn (int $i): float => 100 + $i * 0.6, range(0, 59)));
        $this->event($stock, 'news', 2, 5, ['headline' => 'Record quarterly profit announced', 'category' => 'results']);
        $this->event($stock, 'news', 0, 1, ['headline' => 'Minor chatter']);

        $highlights = $this->service->build($stock)['highlights'];

        $this->assertLessThanOrEqual(8, count($highlights));
        $headlines = array_column($highlights, 'text');
        $this->assertContains('Record quarterly profit announced', $headlines);
        $this->assertNotContains('Minor chatter', $headlines);
        $record = collect($highlights)->firstWhere('text', 'Record quarterly profit announced');
        $this->assertSame('positive', $record['tone']);
        $this->assertNotNull($record['url']);
        $this->assertSame(5, $highlights[0]['importance'], 'The most important item comes first.');
    }

    public function test_refresh_stores_the_report_and_replaces_it_next_time(): void
    {
        $stock = $this->stock();
        $this->bars($stock, array_map(fn (int $i): float => 100 + $i * 0.5, range(0, 59)));

        $first = $this->service->refresh($stock);
        $this->service->refresh($stock);

        $this->assertSame(1, StockInsight::query()->count());
        $this->assertSame($first->id, StockInsight::query()->first()->id);
        $this->assertSame($stock->id, StockInsight::query()->first()->report['stock']['id']);
        $this->assertContains($first->label, ['Strengthening', 'Neutral', 'Weakening']);
    }
}
