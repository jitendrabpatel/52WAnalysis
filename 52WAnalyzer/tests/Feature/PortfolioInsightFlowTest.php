<?php

namespace Tests\Feature;

use App\Models\OhlcvBar;
use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\StockEvent;
use App\Models\StockInsight;
use App\Models\User;
use App\Services\FeatureAccess;
use App\Services\Insights\PortfolioInsightOverview;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PortfolioInsightFlowTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['services.groq.key' => 'test-key']);
        Http::preventStrayRequests();
    }

    private function pro(): User
    {
        return User::factory()->subscribed('PRO')->create();
    }

    private function stock(string $symbol, string $name, array $extra = []): Stock
    {
        return Stock::create(array_merge(['symbol' => $symbol, 'company_name' => $name, 'series' => 'EQ', 'asset_class' => 'EQUITY', 'sector' => 'Chemicals'], $extra));
    }

    /**
     * @return array{0: Portfolio, 1: Stock}
     */
    private function portfolioHolding(User $user, string $symbol = 'ACME', string $name = 'Acme Limited', float $price = 120, int $quantity = 10, float $cost = 100): array
    {
        $stock = $this->stock($symbol, $name);
        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Main '.$symbol, 'portfolio_type' => 'EQUITY', 'currency' => 'INR']);
        PortfolioTransaction::create([
            'portfolio_id' => $portfolio->id, 'stock_id' => $stock->id, 'asset_type' => 'EQUITY', 'transaction_type' => 'BUY', 'instrument_key' => 'STOCK:'.$stock->id,
            'instrument_name' => $name, 'symbol' => $symbol, 'transaction_date' => now()->subMonth()->toDateString(), 'quantity' => $quantity, 'unit_price' => $cost, 'amount' => $quantity * $cost,
        ]);
        foreach (range(0, 59) as $i) {
            OhlcvBar::create(['stock_id' => $stock->id, 'bar_date' => now()->subDays(59 - $i)->toDateString(), 'open' => $price, 'high' => $price, 'low' => $price, 'close' => $price - (59 - $i) * 0.2, 'volume' => 1000, 'source' => 'T']);
        }

        return [$portfolio, $stock];
    }

    private function fakeSources(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $rss = '<?xml version="1.0"?><rss version="2.0"><channel><item><title>Acme Limited wins Rs 900 crore order - Wire</title><link>https://news/acme-1</link><guid>acme-1</guid><pubDate>'.now()->subHours(5)->toRfc7231String().'</pubDate><source url="https://w.example">Wire</source></item></channel></rss>';
        Http::fake([
            'news.google.com/rss/search*' => Http::response($rss),
            'feeds.finance.yahoo.com/*' => Http::response('<?xml version="1.0"?><rss version="2.0"><channel></channel></rss>'),
            'nsearchives.nseindia.com/content/RSS/Online_announcements.xml' => Http::response('<rss version="2.0"><channel><item><title>Acme Limited</title><link>https://nsearchives.nseindia.com/corporate/acme_order.pdf</link><description>Acme Limited has informed the Exchange about Bagging/Receiving of orders/contracts |SUBJECT: Bagging/Receiving of orders/contracts</description><pubDate>'.now()->format('d-M-Y H:i:s').'</pubDate></item><item><title>Some Mutual Fund</title><link>https://x/nav.pdf</link><description>Some Fund has informed the Exchange about NAV |SUBJECT: Declaration of NAV</description><pubDate>'.now()->format('d-M-Y H:i:s').'</pubDate></item></channel></rss>'),
            'www.bseindia.com/data/xml/announcements.xml' => Http::response('<rss version="2.0"><channel><item><title>Acme Ltd (500999)</title><link>https://www.bseindia.com/xml-data/corpfiling/acme.pdf</link><scripcode>500999</scripcode><description>Resignation of Mr. Rao - Chief Financial Officer of the Company</description><pubDate>'.now()->format('d-M-Y H:i:s').'</pubDate></item></channel></rss>'),
            'nsearchives.nseindia.com/content/equities/bulk.csv' => Http::response("Date,Symbol,Security Name,Client Name,Buy/Sell,Quantity Traded,Trade Price / Wght. Avg. Price,Remarks\n".now()->format('d-M-Y').',ACME,Acme Ltd,SBI MUTUAL FUND,BUY,400000,120.00,-'),
            'nsearchives.nseindia.com/content/equities/block.csv' => Http::response("Date,Symbol,Security Name,Client Name,Buy/Sell,Quantity Traded,Trade Price / Wght. Avg. Price\n"),
            'api.groq.com/*' => function (Request $request) {
                $headlines = json_decode($request['messages'][1]['content'], true)['headlines'];
                $items = array_map(fn (array $headline): array => ['id' => $headline['id'], 'sentiment' => 2, 'importance' => 4, 'category' => 'order', 'reason' => 'Large order win'], $headlines);

                return Http::response(['choices' => [['message' => ['content' => json_encode(['items' => $items])]]]]);
            },
        ]);
    }

    // ---- access ---------------------------------------------------------------------------

    public function test_the_analyser_is_open_to_signed_in_users_until_an_admin_switches_a_plan_off(): void
    {
        $owner = $this->pro();
        [$portfolio, $stock] = $this->portfolioHolding($owner);

        $this->get(route('insights.stock', $stock->symbol))->assertRedirect(route('login'));

        $starter = User::factory()->subscribed('STARTER')->create();
        $this->actingAs($starter)->get(route('insights.stock', $stock->symbol))->assertOk();

        app(FeatureAccess::class)->save('portfolio_insights', true, ['starter' => false]);
        $this->actingAs($starter)->get(route('insights.stock', $stock->symbol))->assertRedirect(route('dashboard'));
        $this->actingAs($starter)->postJson(route('insights.refresh', $portfolio))->assertRedirect();

        $this->actingAs($owner)->get(route('insights.stock', $stock->symbol))->assertOk();
    }

    public function test_the_panel_is_hidden_from_plans_without_it_and_shown_to_pro_with_the_disclaimer(): void
    {
        $user = $this->pro();
        [$portfolio] = $this->portfolioHolding($user);

        $this->actingAs($user)->get(route('portfolio.index'))
            ->assertOk()
            ->assertSee('360° portfolio analyser')
            ->assertSee('Refresh 360°')
            ->assertSee('For information only, not investment advice')
            ->assertSee(route('insights.refresh', $portfolio), false);

        app(FeatureAccess::class)->save('portfolio_insights', true, ['starter' => false]);
        $starter = User::factory()->subscribed('STARTER')->create();
        $this->actingAs($starter)->get(route('portfolio.index'))->assertOk()->assertDontSee('360° portfolio analyser');
    }

    // ---- refresh ---------------------------------------------------------------------------

    public function test_refresh_collects_news_and_deals_scores_them_and_reports_done(): void
    {
        $user = $this->pro();
        [$portfolio, $stock] = $this->portfolioHolding($user);
        $this->fakeSources();

        $this->actingAs($user)->postJson(route('insights.refresh', $portfolio))
            ->assertStatus(202)
            ->assertJsonPath('state', 'running')
            ->assertJsonPath('total', 1);

        $status = $this->actingAs($user)->getJson(route('insights.status', $portfolio))->assertOk()->json();
        $this->assertSame('done', $status['state']);
        $this->assertSame(1, $status['result']['stocks']);
        $this->assertGreaterThanOrEqual(1, $status['result']['new_headlines']);
        $this->assertSame(2, $status['result']['new_filings'], 'One NSE and one BSE filing for Acme; the mutual-fund NAV notice is dropped.');
        $this->assertSame($status['result']['new_headlines'] + 2, $status['result']['classified_by_model']);
        $sources = collect($status['result']['sources'])->keyBy('key');
        foreach (['nse', 'bse', 'deals', 'google', 'press', 'yahoo', 'sector', 'ai'] as $key) {
            $this->assertTrue($sources[$key]['ok'], "Source {$key} should have answered.");
        }
        $this->assertSame(1, $sources['nse']['items']);
        $this->assertSame(1, $sources['bse']['items']);
        $this->assertDatabaseHas('stock_events', ['stock_id' => $stock->id, 'source' => 'announcement', 'publisher' => 'NSE', 'category' => 'order', 'sentiment' => 2]);
        $this->assertDatabaseHas('stock_events', ['stock_id' => $stock->id, 'source' => 'announcement', 'publisher' => 'BSE', 'url' => 'https://www.bseindia.com/xml-data/corpfiling/acme.pdf']);
        $this->assertDatabaseMissing('stock_events', ['headline' => 'NSE filing: Declaration of NAV']);

        $this->assertDatabaseHas('stock_events', ['stock_id' => $stock->id, 'source' => 'news', 'sentiment' => 2, 'classified_by' => 'llm', 'category' => 'order']);
        $this->assertDatabaseHas('stock_events', ['stock_id' => $stock->id, 'source' => 'bulk_deal']);
        $insight = StockInsight::query()->where('stock_id', $stock->id)->firstOrFail();
        $this->assertTrue($insight->report['components']['news']['available']);
        $this->assertTrue($insight->report['components']['deals']['available']);
    }

    public function test_a_failing_news_source_and_model_do_not_stop_the_refresh_and_are_reported(): void
    {
        $user = $this->pro();
        [$portfolio, $stock] = $this->portfolioHolding($user);
        Http::fake([
            'news.google.com/*' => Http::response('boom', 500),
            'feeds.finance.yahoo.com/*' => Http::response('boom', 500),
            'www.bseindia.com/*' => Http::response('boom', 500),
            'nsearchives.nseindia.com/*' => Http::response('Denied', 403),
            'api.groq.com/*' => Http::response('down', 503),
        ]);

        $this->actingAs($user)->postJson(route('insights.refresh', $portfolio))->assertStatus(202);

        $status = $this->actingAs($user)->getJson(route('insights.status', $portfolio))->json();
        $this->assertSame('done', $status['state']);
        $this->assertNotEmpty($status['result']['warnings']);
        $sources = collect($status['result']['sources'])->keyBy('key');
        foreach (['nse', 'bse', 'deals', 'google', 'press', 'yahoo'] as $key) {
            $this->assertFalse($sources[$key]['ok'], "Source {$key} was down.");
        }
        $this->assertDatabaseHas('stock_insights', ['stock_id' => $stock->id]);
    }

    public function test_only_the_owner_can_refresh_or_poll_and_an_empty_portfolio_is_rejected(): void
    {
        $owner = $this->pro();
        [$portfolio] = $this->portfolioHolding($owner);
        $empty = Portfolio::create(['user_id' => $owner->id, 'name' => 'Empty', 'portfolio_type' => 'EQUITY', 'currency' => 'INR']);
        $intruder = $this->pro();

        $this->actingAs($intruder)->postJson(route('insights.refresh', $portfolio))->assertNotFound();
        $this->actingAs($intruder)->getJson(route('insights.status', $portfolio))->assertNotFound();
        $this->actingAs($owner)->postJson(route('insights.refresh', $empty))->assertStatus(422)->assertJsonPath('state', 'failed');
    }

    public function test_a_refresh_already_in_progress_is_not_started_twice(): void
    {
        $user = $this->pro();
        [$portfolio] = $this->portfolioHolding($user);
        Cache::lock('insights.refresh.lock.'.$portfolio->id, 60)->get();
        Http::fake();

        $this->actingAs($user)->postJson(route('insights.refresh', $portfolio))->assertOk();

        Http::assertNothingSent();
    }

    // ---- the stock report ---------------------------------------------------------------------

    public function test_the_report_page_shows_every_section_the_position_and_the_disclaimer(): void
    {
        $user = $this->pro();
        [$portfolio, $stock] = $this->portfolioHolding($user, price: 120, quantity: 10, cost: 100);
        StockEvent::create(['stock_id' => $stock->id, 'source' => 'news', 'headline' => 'Acme wins big order', 'event_date' => now()->toDateString(), 'published_at' => now(), 'sentiment' => 2, 'importance' => 5, 'category' => 'order', 'classified_by' => 'llm', 'external_id' => 'n1', 'url' => 'https://news/n1', 'publisher' => 'Wire', 'sentiment_reason' => 'Large order']);

        $this->actingAs($user)->get(route('insights.stock', ['stock' => $stock->symbol, 'portfolio' => $portfolio->id]))
            ->assertOk()
            ->assertSee('Acme Limited')
            ->assertSee('Overall reading')
            ->assertSee('Key highlights')
            ->assertSee('Acme wins big order')
            ->assertSee('https://news/n1', false)
            ->assertSee('rel="noopener noreferrer nofollow"', false)
            ->assertSee('Price trend')
            ->assertSee('What fund houses are doing')
            ->assertSee('Bulk &amp; block deals', false)
            ->assertSee('Your position in Main ACME')
            ->assertSee('AI-assessed')
            ->assertSee('not investment advice')
            ->assertSee('Exchange filings are collected from the day this app started watching them');
    }

    public function test_the_report_ignores_a_portfolio_that_belongs_to_someone_else_and_404s_unknown_stocks(): void
    {
        $owner = $this->pro();
        [$portfolio, $stock] = $this->portfolioHolding($owner);
        $other = $this->pro();

        $this->actingAs($other)->get(route('insights.stock', ['stock' => $stock->symbol, 'portfolio' => $portfolio->id]))
            ->assertOk()
            ->assertDontSee('Your position in');
        $this->actingAs($other)->get('/stocks/NOSUCHSTOCK/insights')->assertNotFound();
    }

    public function test_refreshing_one_stock_pulls_fresh_data_and_reports_back(): void
    {
        $user = $this->pro();
        [, $stock] = $this->portfolioHolding($user);
        $this->fakeSources();

        $this->actingAs($user)->post(route('insights.stock.refresh', $stock->symbol))
            ->assertRedirect()
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'ACME'));

        $this->assertDatabaseHas('stock_events', ['stock_id' => $stock->id, 'source' => 'news', 'sentiment' => 2]);
    }

    // ---- the portfolio overview -----------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function position(Stock $stock, float $value, float $cost = 1000): array
    {
        return ['asset_type' => 'EQUITY', 'stock_id' => $stock->id, 'symbol' => $stock->symbol, 'instrument_name' => $stock->company_name, 'market_value' => $value, 'cost_basis' => $cost, 'unrealized_pnl' => $value - $cost];
    }

    private function insight(Stock $stock, string $label, float $score): void
    {
        StockInsight::create(['stock_id' => $stock->id, 'score' => $score, 'label' => $label, 'generated_at' => now(), 'report' => ['confidence_label' => 'High', 'summary' => "{$label}.", 'highlights' => [['tone' => $score < 0 ? 'negative' : 'positive', 'text' => "{$stock->symbol} highlight"]]]]);
    }

    public function test_the_overview_weights_holdings_and_raises_neutral_review_flags(): void
    {
        $big = $this->stock('BIG', 'Big Weak Limited');
        $small = $this->stock('SMALL', 'Small Strong Limited');
        $unknown = $this->stock('UNK', 'Unanalysed Limited');
        $this->insight($big, 'Weakening', -1.2);
        $this->insight($small, 'Strengthening', 1.1);

        $overview = app(PortfolioInsightOverview::class)->for([
            $this->position($big, 6000), $this->position($small, 3000), $this->position($unknown, 1000),
            ['asset_type' => 'MUTUAL_FUND', 'stock_id' => null, 'symbol' => null, 'instrument_name' => 'A fund', 'market_value' => 5000, 'cost_basis' => 4000, 'unrealized_pnl' => 1000],
        ]);

        $this->assertSame(60.0, $overview['pulse']['Weakening']);
        $this->assertSame(30.0, $overview['pulse']['Strengthening']);
        $this->assertSame(10.0, $overview['pulse']['Not analysed']);
        $this->assertSame(2, $overview['analysed']);
        $this->assertSame(1, $overview['pending']);
        $this->assertSame('BIG', $overview['rows'][0]['symbol'], 'The weakest reading is listed first.');
        $texts = implode(' | ', array_column($overview['flags'], 'text'));
        $this->assertStringContainsString('Big Weak Limited is 60% of your portfolio and currently reads as Weakening', $texts);
        $this->assertStringContainsString('60% of your portfolio is in stocks that currently read as Weakening', $texts);
        $this->assertStringContainsString('10% of your portfolio has not been analysed yet', $texts);
        $this->assertStringNotContainsStringIgnoringCase('sell', $texts, 'Flags must never tell the user to trade.');
        $this->assertStringNotContainsStringIgnoringCase('buy ', $texts);
    }

    public function test_the_portfolio_page_shows_readings_flags_and_links_to_each_report(): void
    {
        $user = $this->pro();
        [$portfolio, $stock] = $this->portfolioHolding($user);
        $this->insight($stock, 'Weakening', -1.0);

        $this->actingAs($user)->get(route('portfolio.index', ['portfolio' => $portfolio->id]))
            ->assertOk()
            ->assertSee('WEAKENING')
            ->assertSee('ACME highlight')
            ->assertSee('100%')
            ->assertSee('may be worth reviewing the size of this position')
            ->assertSee(route('insights.stock', ['stock' => 'ACME', 'portfolio' => $portfolio->id]), false);
    }

    // ---- commands ------------------------------------------------------------------------------------

    public function test_the_scheduled_commands_run(): void
    {
        $user = $this->pro();
        $this->portfolioHolding($user);
        $this->fakeSources();

        $this->artisan('insights:fetch-deals')->expectsOutputToContain('1 deal rows into 1 events')->assertSuccessful();
        $this->artisan('insights:refresh')->expectsOutputToContain('Refreshed 1 stocks')->assertSuccessful();

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['nsearchives.nseindia.com/*' => Http::response('Denied', 403)]);
        $this->artisan('insights:fetch-deals')->assertFailed();
    }

    public function test_the_stock_directory_command_fills_names_from_the_exchange_list(): void
    {
        $stock = $this->stock('RELIANCE', 'RELIANCE', ['sector' => null]);
        Http::fake([
            'nsearchives.nseindia.com/content/equities/EQUITY_L.csv' => Http::response("SYMBOL,NAME OF COMPANY, SERIES, DATE OF LISTING, PAID UP VALUE, MARKET LOT, ISIN NUMBER, FACE VALUE\nRELIANCE,Reliance Industries Limited,EQ,29-NOV-1995,10,1,INE002A01018,10"),
            'www.niftyindices.com/*' => Http::response("Company Name,Industry,Symbol,Series,ISIN Code\nReliance Industries Ltd.,Oil Gas & Consumable Fuels,RELIANCE,EQ,INE002A01018"),
        ]);

        $this->artisan('stocks:sync-names')->expectsOutputToContain('Added 0 missing stocks; filled 1 names, 1 ISINs and 1 sectors')->assertSuccessful();

        $this->assertSame('Reliance Industries Limited', $stock->fresh()->company_name);
        $this->assertSame('Oil Gas & Consumable Fuels', $stock->fresh()->sector);
    }
}
