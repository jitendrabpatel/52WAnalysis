<?php

namespace Tests\Feature;

use App\Models\OhlcvBar;
use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\StockEvent;
use App\Models\StockInsight;
use App\Models\User;
use App\Services\Auth\SingleDeviceSession;
use App\Services\FeatureAccess;
use App\Services\Insights\AnnouncementFeedImporter;
use App\Services\Insights\AnnouncementRules;
use App\Services\Insights\InsightRefresher;
use App\Services\Insights\StockInsightService;
use App\Services\SystemSyncService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InsightScannerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['services.groq.key' => 'test-key', 'services.groq.max_retry_wait_seconds' => 0]);
        Http::preventStrayRequests();
    }

    private function pro(): User
    {
        return User::factory()->subscribed('PRO')->create(['password' => 'secret-pass']);
    }

    private function stock(string $symbol = 'ACME', string $name = 'Acme Limited', array $extra = []): Stock
    {
        return Stock::create(array_merge(['symbol' => $symbol, 'company_name' => $name, 'series' => 'EQ', 'asset_class' => 'EQUITY', 'sector' => 'Chemicals'], $extra));
    }

    private function holding(User $user, ?Stock $stock = null, int $quantity = 10): Stock
    {
        $stock ??= Stock::query()->where('symbol', 'ACME')->first() ?? $this->stock();
        $portfolio = Portfolio::query()->firstOrCreate(['user_id' => $user->id, 'name' => 'Main'], ['portfolio_type' => 'EQUITY', 'currency' => 'INR']);
        PortfolioTransaction::create([
            'portfolio_id' => $portfolio->id, 'stock_id' => $stock->id, 'asset_type' => 'EQUITY', 'transaction_type' => 'BUY', 'instrument_key' => 'STOCK:'.$stock->id,
            'instrument_name' => $stock->company_name, 'symbol' => $stock->symbol, 'transaction_date' => now()->subMonth()->toDateString(), 'quantity' => $quantity, 'unit_price' => 100, 'amount' => $quantity * 100,
        ]);
        if (! OhlcvBar::query()->where('stock_id', $stock->id)->exists()) {
            foreach (range(0, 29) as $i) {
                OhlcvBar::create(['stock_id' => $stock->id, 'bar_date' => now()->subDays(29 - $i)->toDateString(), 'open' => 100, 'high' => 100, 'low' => 100, 'close' => 100 + $i * 0.3, 'volume' => 1000, 'source' => 'T']);
            }
        }

        return $stock;
    }

    private function nse(array $items): string
    {
        $xml = '<rss version="2.0"><channel>';
        foreach ($items as [$company, $subject, $link]) {
            $xml .= "<item><title>{$company}</title><link>{$link}</link><description>{$company} has informed the Exchange about {$subject} |SUBJECT: {$subject}</description><pubDate>".now('Asia/Kolkata')->format('d-M-Y H:i:s').'</pubDate></item>';
        }

        return $xml.'</channel></rss>';
    }

    private function bse(array $items): string
    {
        $xml = "\xEF\xBB\xBF".'<?xml version="1.0" encoding="utf-8"?><rss version="2.0"><channel>';
        foreach ($items as [$company, $code, $text, $link]) {
            $xml .= "<item><title>{$company} ({$code})</title><link>{$link}</link><scripcode>{$code}</scripcode><description>{$text}</description><pubDate>".now('Asia/Kolkata')->format('d-M-Y H:i:s').'</pubDate></item>';
        }

        return $xml.'</channel></rss>';
    }

    private function fakeAll(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'nsearchives.nseindia.com/content/RSS/Online_announcements.xml' => Http::response($this->nse([['Acme Limited', 'Bagging/Receiving of orders/contracts', 'https://nse/acme-order.pdf']])),
            'www.bseindia.com/data/xml/announcements.xml' => Http::response($this->bse([['Acme Ltd', '500999', 'Resignation of Mr. Rao - Chief Financial Officer of the Company', 'https://bse/acme-cfo.pdf']])),
            'nsearchives.nseindia.com/content/equities/*' => Http::response("Date,Symbol,Security Name,Client Name,Buy/Sell,Quantity Traded,Trade Price / Wght. Avg. Price,Remarks\n"),
            'feeds.finance.yahoo.com/*' => Http::response('<rss version="2.0"><channel><item><title>Acme shares rise on strong demand</title><link>https://yahoo/acme-1</link><guid>y1</guid><pubDate>'.now()->subHours(3)->toRfc7231String().'</pubDate></item></channel></rss>'),
            'news.google.com/rss/search*' => Http::response('<rss version="2.0"><channel><item><title>Acme Limited wins export deal - Moneycontrol</title><link>https://news/acme-1</link><guid>g1</guid><pubDate>'.now()->subHours(5)->toRfc7231String().'</pubDate><source url="https://moneycontrol.com">Moneycontrol</source></item></channel></rss>'),
            'api.groq.com/*' => function (Request $request) {
                $headlines = json_decode($request['messages'][1]['content'], true)['headlines'];

                return Http::response(['choices' => [['message' => ['content' => json_encode(['items' => array_map(fn (array $item): array => ['id' => $item['id'], 'sentiment' => 1, 'importance' => 3, 'category' => 'general', 'reason' => 'Looks positive'], $headlines)])]]]]);
            },
        ]);
    }

    // ---- exchange filings ------------------------------------------------------------------

    public function test_filings_are_matched_by_official_name_typed_and_routine_ones_are_settled_without_the_model(): void
    {
        $acme = $this->stock('ACME', 'Acme Limited');
        $importer = app(AnnouncementFeedImporter::class);

        $storedNse = $importer->importNse($this->nse([
            ['Acme Limited', 'Bagging/Receiving of orders/contracts', 'https://nse/1.pdf'],
            ['Acme Limited', 'Trading Window-XBRL', 'https://nse/2.pdf'],
            ['Acme Limited', 'Shareholding Pattern', 'https://nse/3.pdf'],
            ['Some Mutual Fund', 'Declaration of NAV', 'https://nse/4.pdf'],
            ['Unknown Company Limited', 'Outcome of Board Meeting', 'https://nse/5.pdf'],
        ]));
        $storedBse = $importer->importBse($this->bse([['Acme Ltd', '500999', 'Resignation of Mr. Rao - Chief Financial Officer', 'https://bse/1.pdf'], ['Acme Fund Scheme', '9000', 'MF NAV as on 24-11-2026', 'https://bse/2.pdf']]));

        $this->assertSame(3, $storedNse, 'Only the three Acme filings are stored.');
        $this->assertSame(1, $storedBse);
        $events = StockEvent::query()->where('stock_id', $acme->id)->get()->keyBy('url');

        $order = $events['https://nse/1.pdf'];
        $this->assertSame(['order', 4, null, 'NSE'], [$order->category, $order->importance, $order->sentiment, $order->publisher]);
        $this->assertSame('NSE filing: Bagging/Receiving of orders/contracts', $order->headline);

        $window = $events['https://nse/2.pdf'];
        $this->assertSame([1, 0, 'rules'], [$window->importance, $window->sentiment, $window->classified_by], 'Routine paperwork never reaches the model.');

        $this->assertSame(['shareholding', 0], [$events['https://nse/3.pdf']->category, $events['https://nse/3.pdf']->sentiment]);

        $cfo = $events['https://bse/1.pdf'];
        $this->assertSame(['management', 'BSE'], [$cfo->category, $cfo->publisher]);
        $this->assertSame('500999', $cfo->meta['scrip_code']);
    }

    public function test_re_importing_a_feed_adds_nothing_and_keeps_scores_already_given(): void
    {
        $this->stock();
        $importer = app(AnnouncementFeedImporter::class);
        $feed = $this->nse([['Acme Limited', 'Bagging/Receiving of orders/contracts', 'https://nse/1.pdf']]);

        $this->assertSame(1, $importer->importNse($feed));
        StockEvent::query()->update(['sentiment' => 2, 'classified_by' => 'llm']);
        $this->assertSame(0, $importer->importNse($feed));

        $this->assertSame(1, StockEvent::query()->count());
        $this->assertSame(2, StockEvent::query()->first()->sentiment, 'A second read must not wipe the model\'s assessment.');
    }

    public function test_filing_times_are_read_as_indian_time_and_stored_in_utc(): void
    {
        $this->stock();
        $xml = '<rss version="2.0"><channel><item><title>Acme Limited</title><link>https://nse/t.pdf</link><description>Acme has informed the Exchange about Dividend |SUBJECT: Dividend</description><pubDate>25-Nov-2026 01:30:00</pubDate></item></channel></rss>';

        app(AnnouncementFeedImporter::class)->importNse($xml);

        $event = StockEvent::query()->firstOrFail();
        $this->assertSame('2026-11-25', $event->event_date->toDateString(), 'The Indian calendar day is kept.');
        $this->assertSame('2026-11-24 20:00:00', $event->published_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_both_feeds_are_downloaded_at_most_every_few_minutes_and_failures_are_reported_per_feed(): void
    {
        $this->stock();
        $this->fakeAll();

        $first = app(AnnouncementFeedImporter::class)->import();
        $second = app(AnnouncementFeedImporter::class)->import();

        $this->assertSame([1, 1], [$first['nse']['items'], $first['bse']['items']]);
        $this->assertTrue($second['nse']['ok']);
        $this->assertSame('Checked a few minutes ago.', $second['nse']['note']);
        Http::assertSentCount(2);

        Cache::flush();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['nsearchives.nseindia.com/*' => Http::response('Denied', 403), 'www.bseindia.com/*' => Http::response('<html>nope</html>')]);

        $failed = app(AnnouncementFeedImporter::class)->import();

        $this->assertFalse($failed['nse']['ok']);
        $this->assertFalse($failed['bse']['ok']);
        $this->assertStringContainsString('not available', $failed['nse']['note']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: int|null}>
     */
    public static function subjects(): array
    {
        return [
            'order win' => ['Bagging/Receiving of orders/contracts', 'order', 4, null],
            'results' => ['Outcome of Board Meeting', 'results', 4, null],
            'record date is a dividend event not paperwork' => ['Record Date Updates', 'dividend', 3, null],
            'resignation' => ['Change in Directors/ Key Managerial Personnel/ Auditor', 'management', 4, null],
            'shareholding' => ['Shareholding Pattern', 'shareholding', 3, 0],
            'sast disclosure' => ['Disclosure under Regulation 29(1) of SEBI (SAST)', 'shareholding', 4, null],
            'buyback' => ['Buy-back of equity shares', 'buyback', 4, null],
            'routine call updates' => ['Analysts/Institutional Investor Meet/Con. Call Updates', 'general', 1, 0],
            'trading window beats insider keyword' => ['Closure of trading window - insider trading code', 'general', 1, 0],
            'board meeting date' => ['Board Meeting Intimation', 'board_meeting', 3, 0],
        ];
    }

    #[DataProvider('subjects')]
    public function test_filing_subjects_map_to_the_right_category_importance_and_routine_status(string $subject, string $category, int $importance, ?int $sentiment): void
    {
        $result = (new AnnouncementRules)->classify($subject);

        $this->assertSame([$category, $importance, $sentiment], [$result['category'], $result['importance'], $result['sentiment']], $subject);
    }

    // ---- scanning one stock on demand ---------------------------------------------------------

    public function test_scanning_a_stock_reports_which_sources_answered_and_scores_everything_new(): void
    {
        $user = $this->pro();
        $stock = $this->holding($user);
        $this->fakeAll();

        $response = $this->actingAs($user)->postJson(route('insights.stock.scan', $stock->symbol))->assertOk()->assertJsonPath('state', 'done');

        $sources = collect($response->json('result.sources'))->keyBy('key');
        foreach (['nse', 'bse', 'deals', 'google', 'press', 'yahoo', 'sector', 'ai'] as $key) {
            $this->assertTrue($sources[$key]['ok'], "{$key} should have answered");
        }
        $this->assertSame(1, $sources['nse']['items']);
        $this->assertSame(1, $sources['yahoo']['items']);
        $this->assertSame(2, $response->json('result.new_filings'));
        $this->assertDatabaseHas('stock_events', ['stock_id' => $stock->id, 'publisher' => 'Yahoo Finance', 'source' => 'news', 'sentiment' => 1]);
        $this->assertDatabaseHas('stock_events', ['stock_id' => $stock->id, 'publisher' => 'Moneycontrol', 'source' => 'news', 'sentiment' => 1]);
        $this->assertDatabaseHas('stock_insights', ['stock_id' => $stock->id]);
    }

    public function test_the_scan_endpoint_needs_the_plan_and_refuses_overlapping_scans(): void
    {
        $user = $this->pro();
        $stock = $this->holding($user);

        app(FeatureAccess::class)->save('portfolio_insights', true, ['starter' => false]);
        $this->actingAs(User::factory()->subscribed('STARTER')->create())->postJson(route('insights.stock.scan', $stock->symbol))->assertRedirect();

        Cache::lock("insights.scan.lock.{$stock->id}", 60)->get();
        Http::fake();
        $this->actingAs($user)->postJson(route('insights.stock.scan', $stock->symbol))->assertStatus(202)->assertJsonPath('state', 'running');
        Http::assertNothingSent();
    }

    public function test_a_scan_that_blows_up_says_so_without_leaking_details(): void
    {
        $user = $this->pro();
        $stock = $this->holding($user);
        $this->mock(InsightRefresher::class)->shouldReceive('refresh')->andThrow(new \RuntimeException('database password is hunter2'));

        $this->actingAs($user)->postJson(route('insights.stock.scan', $stock->symbol))
            ->assertStatus(500)
            ->assertJsonPath('state', 'failed')
            ->assertJsonMissing(['message' => 'database password is hunter2']);
    }

    // ---- the report ---------------------------------------------------------------------------------

    public function test_the_report_shows_the_week_by_source_with_links_to_every_site_and_scans_automatically_when_stale(): void
    {
        $user = $this->pro();
        $stock = $this->holding($user);
        $this->fakeAll();
        app(AnnouncementFeedImporter::class)->import(true);
        StockEvent::create(['stock_id' => $stock->id, 'source' => 'news', 'headline' => 'Acme in the press', 'event_date' => now()->subDays(2)->toDateString(), 'published_at' => now()->subDays(2), 'sentiment' => 1, 'importance' => 3, 'category' => 'general', 'classified_by' => 'llm', 'publisher' => 'Moneycontrol', 'url' => 'https://mc/1', 'external_id' => 'mc1']);
        StockEvent::create(['stock_id' => $stock->id, 'source' => 'news', 'headline' => 'Ancient history', 'event_date' => now()->subDays(20)->toDateString(), 'sentiment' => 1, 'importance' => 3, 'external_id' => 'old1', 'publisher' => 'Mint']);

        $this->actingAs($user)->get(route('insights.stock', ['stock' => $stock->symbol, 'portfolio' => Portfolio::first()->id]))
            ->assertOk()
            ->assertSee('This week at a glance')
            ->assertSee('NSE filing · 1', false)
            ->assertSee('BSE filing · 1', false)
            ->assertSee('Moneycontrol · 1', false)
            ->assertSee('Acme in the press')
            ->assertSee('Bagging/Receiving of orders/contracts')
            ->assertDontSee('Ancient history')
            ->assertSee('https://www.google.com/finance/quote/ACME:NSE', false)
            ->assertSee('https://finance.yahoo.com/quote/ACME.NS', false)
            ->assertSee('https://www.screener.in/company/ACME/', false)
            ->assertSee('https://www.nseindia.com/get-quotes/equity?symbol=ACME', false)
            ->assertSee('https://www.bseindia.com/stock-share-price/-/ACME/500999/', false)
            ->assertSee('site%3Amoneycontrol.com', false)
            ->assertSee('data-auto="1"', false)
            ->assertSee('Checking the latest from the exchanges');
    }

    public function test_a_recently_scanned_stock_does_not_rescan_on_open(): void
    {
        $user = $this->pro();
        $stock = $this->holding($user);
        StockInsight::create(['stock_id' => $stock->id, 'score' => 0, 'label' => 'Neutral', 'report' => [], 'generated_at' => now()->subMinutes(30)]);

        $this->actingAs($user)->get(route('insights.stock', $stock->symbol))
            ->assertOk()
            ->assertSee('data-auto="0"', false)
            ->assertSee('Sources are up to date');
    }

    public function test_exchange_filings_move_the_news_score_and_routine_ones_do_not(): void
    {
        $user = $this->pro();
        $stock = $this->holding($user);
        $make = fn (string $id, int $sentiment, int $importance): StockEvent => StockEvent::create(['stock_id' => $stock->id, 'source' => 'announcement', 'publisher' => 'NSE', 'headline' => "NSE filing: {$id}", 'event_date' => now()->toDateString(), 'published_at' => now(), 'sentiment' => $sentiment, 'importance' => $importance, 'category' => 'order', 'classified_by' => 'llm', 'url' => "https://nse/{$id}", 'external_id' => $id]);

        $make('routine', 0, 1);
        $service = app(StockInsightService::class);
        $this->assertSame(0.0, $service->build($stock)['components']['news']['score']);
        $this->assertSame(0, $service->build($stock)['components']['news']['metrics']['filings']);

        $make('big-order', 2, 5);
        $make('second-order', 2, 4);
        $news = $service->build($stock)['components']['news'];

        $this->assertSame(2, $news['metrics']['filings']);
        $this->assertGreaterThan(1.0, $news['score']);
        $this->assertSame('NSE filing: big-order', $news['filings'][0]['headline']);
        $highlights = array_column($service->build($stock)['highlights'], 'text');
        $this->assertContains('big-order', $highlights, 'Important filings become highlights, without the exchange prefix.');
    }

    // ---- the daily automatic scan ---------------------------------------------------------------------------

    private function signIn(User $user): void
    {
        $this->mock(SystemSyncService::class)->shouldReceive('needsDailySyncToday')->andReturn(false);
        $response = $this->post(route('login.post'), ['email' => $user->email, 'password' => 'secret-pass'])->assertRedirect();
        // Like a browser, keep the device cookie the sign-in set (one device per subscriber).
        $this->withCredentials()->withCookie(SingleDeviceSession::COOKIE, (string) $response->getCookie(SingleDeviceSession::COOKIE)?->getValue());
    }

    public function test_signing_in_scans_the_users_holdings_once_per_day(): void
    {
        $user = $this->pro();
        $stock = $this->holding($user);
        $this->fakeAll();

        $this->signIn($user);

        $user->refresh();
        $this->assertSame(now('Asia/Kolkata')->toDateString(), $user->insights_scanned_on->toDateString());
        $state = $this->actingAs($user)->getJson(route('insights.daily.status'))->assertOk()->json();
        $this->assertSame('done', $state['state']);
        $this->assertSame(1, $state['result']['stocks']);
        $this->assertSame(2, $state['result']['new_filings']);
        $this->assertDatabaseHas('stock_insights', ['stock_id' => $stock->id]);

        // Signing in again the same day must not scan again.
        auth()->logout();
        Cache::forget("insights.daily.state.{$user->id}");
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake();
        $this->signIn($user);
        Http::assertNothingSent();
        $this->assertSame('idle', $this->actingAs($user->fresh())->getJson(route('insights.daily.status'))->json('state'));
    }

    public function test_the_daily_scan_is_skipped_without_the_plan_or_without_holdings_or_when_everything_was_sold(): void
    {
        $this->fakeAll();

        app(FeatureAccess::class)->save('portfolio_insights', true, ['starter' => false]);
        $starter = User::factory()->subscribed('STARTER')->create(['password' => 'secret-pass']);
        $this->holding($starter);
        $this->signIn($starter);
        $this->assertNull($starter->fresh()->insights_scanned_on);
        auth()->logout();

        $empty = $this->pro();
        $this->signIn($empty);
        $this->assertNull($empty->fresh()->insights_scanned_on);
        auth()->logout();

        $seller = $this->pro();
        $stock = $this->holding($seller);
        PortfolioTransaction::create(['portfolio_id' => Portfolio::query()->where('user_id', $seller->id)->value('id'), 'stock_id' => $stock->id, 'asset_type' => 'EQUITY', 'transaction_type' => 'SELL', 'instrument_key' => 'STOCK:'.$stock->id, 'instrument_name' => 'Acme', 'symbol' => 'ACME', 'transaction_date' => now()->toDateString(), 'quantity' => 10, 'unit_price' => 110, 'amount' => 1100]);
        $this->signIn($seller);
        $this->assertNull($seller->fresh()->insights_scanned_on);
    }

    public function test_opening_the_portfolio_the_next_day_also_triggers_the_scan_for_users_who_stay_signed_in(): void
    {
        $user = $this->pro();
        $this->holding($user);
        $user->forceFill(['insights_scanned_on' => now('Asia/Kolkata')->subDay()->toDateString()])->save();
        $this->fakeAll();

        $this->actingAs($user)->get(route('portfolio.index'))->assertOk();

        $this->assertSame(now('Asia/Kolkata')->toDateString(), $user->fresh()->insights_scanned_on->toDateString());
        $this->assertSame('done', $this->actingAs($user)->getJson(route('insights.daily.status'))->json('state'));
    }

    public function test_a_failed_daily_scan_is_retried_on_the_next_visit(): void
    {
        $user = $this->pro();
        $this->holding($user);
        $this->mock(InsightRefresher::class)->shouldReceive('refresh')->andThrow(new \RuntimeException('boom'));

        $this->actingAs($user)->get(route('portfolio.index'))->assertOk();

        $this->assertNull($user->fresh()->insights_scanned_on, 'The day is not marked done, so the next visit tries again.');
        $this->assertSame('failed', $this->actingAs($user)->getJson(route('insights.daily.status'))->json('state'));
    }

    public function test_the_portfolio_page_reports_todays_scan_and_follows_one_in_progress(): void
    {
        $user = $this->pro();
        $stock = $this->holding($user);
        $user->forceFill(['insights_scanned_on' => now('Asia/Kolkata')->toDateString()])->save();
        StockInsight::create(['stock_id' => $stock->id, 'score' => 0.2, 'label' => 'Neutral', 'generated_at' => now(), 'report' => ['confidence_label' => 'High', 'summary' => 'Neutral.', 'highlights' => [], 'week' => ['total' => 7]]]);

        Cache::put("insights.daily.state.{$user->id}", ['state' => 'running', 'stage' => 'Collecting news', 'done' => 0, 'total' => 1], 600);
        $this->actingAs($user)->get(route('portfolio.index'))->assertOk()->assertSee('data-daily-state="running"', false)->assertSee('7 items this week');

        Cache::put("insights.daily.state.{$user->id}", ['state' => 'done', 'result' => ['new_filings' => 5, 'new_headlines' => 12, 'stocks' => 1]], 600);
        $this->actingAs($user)->get(route('portfolio.index'))
            ->assertSee('Today\'s scan finished: 5 new filings and 12 new headlines.', false)
            ->assertSee('scanned automatically once a day when you sign in');
    }

    public function test_one_users_scan_status_is_never_shown_to_another(): void
    {
        $first = $this->pro();
        $second = $this->pro();
        Cache::put("insights.daily.state.{$first->id}", ['state' => 'done', 'result' => ['new_filings' => 9]], 600);

        $this->assertSame('idle', $this->actingAs($second)->getJson(route('insights.daily.status'))->json('state'));
        $this->assertSame('done', $this->actingAs($first)->getJson(route('insights.daily.status'))->json('state'));
    }

    // ---- command ---------------------------------------------------------------------------------------------------

    public function test_the_announcement_command_reports_each_exchange_and_fails_when_one_is_down(): void
    {
        $this->stock();
        $this->fakeAll();

        $this->artisan('insights:fetch-announcements', ['--force' => true])
            ->expectsOutputToContain('NSE: 1 new filings stored.')
            ->expectsOutputToContain('BSE: 1 new filings stored.')
            ->assertSuccessful();

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['nsearchives.nseindia.com/*' => Http::response('Denied', 403), 'www.bseindia.com/*' => Http::response($this->bse([]))]);
        Cache::flush();
        $this->artisan('insights:fetch-announcements', ['--force' => true])->assertFailed();
    }
}
