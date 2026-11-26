<?php

namespace Tests\Feature;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use App\Models\BrokerConnection;
use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\User;
use App\Services\Brokers\BrokerManager;
use App\Services\FeatureAccess;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BrokerIntegrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'brokers.providers.zerodha.api_key' => 'kitekey',
            'brokers.providers.zerodha.api_secret' => 'kitesecret',
            'brokers.providers.upstox.client_id' => 'upx-id',
            'brokers.providers.upstox.client_secret' => 'upx-secret',
        ]);
        Http::preventStrayRequests();
    }

    /**
     * Http::fake() keeps earlier stubs, so start each scenario from a clean client.
     */
    private function freshHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function brokers(): BrokerManager
    {
        return app(BrokerManager::class);
    }

    private function proUser(): User
    {
        $this->openBrokerSyncToClients();

        return User::factory()->subscribed('PRO')->create();
    }

    /**
     * Broker sync is admin-only by default; the scenarios below test it as clients would use it once opened.
     */
    private function openBrokerSyncToClients(): void
    {
        app(FeatureAccess::class)->save('broker_sync', true, ['free' => true, 'trial' => true, 'starter' => true, 'pro' => true, 'elite' => true]);
    }

    private function stock(string $symbol, string $name): Stock
    {
        return Stock::create(['symbol' => $symbol, 'company_name' => $name, 'series' => 'EQ', 'asset_class' => 'EQUITY']);
    }

    /**
     * @return array<string, mixed>
     */
    private function kiteHolding(string $symbol, int $quantity, float $average, array $extra = []): array
    {
        return array_merge([
            'tradingsymbol' => $symbol, 'exchange' => 'NSE', 'isin' => 'INE000000000', 'quantity' => $quantity,
            't1_quantity' => 0, 'collateral_quantity' => 0, 'average_price' => $average, 'last_price' => $average * 1.1,
        ], $extra);
    }

    private function fakeKite(array $holdings, string $userId = 'AB1234'): void
    {
        $this->freshHttp();
        Http::fake([
            'api.kite.trade/session/token' => Http::response(['status' => 'success', 'data' => [
                'access_token' => 'kite-access-token', 'user_id' => $userId, 'user_name' => 'Asha Trader', 'email' => 'asha@example.com',
            ]]),
            'api.kite.trade/portfolio/holdings' => Http::response(['status' => 'success', 'data' => $holdings]),
        ]);
    }

    private function connectAndImport(User $user): BrokerConnection
    {
        $this->startLogin($user);
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'zerodha', 'request_token' => 'rt', 'state' => 'good-state']));
        $connection = BrokerConnection::query()->latest('id')->firstOrFail();
        $this->actingAs($user)->post(route('brokers.sync', $connection));

        return $connection->fresh();
    }

    private function startLogin(User $user, string $provider = 'zerodha', string $state = 'good-state'): void
    {
        $this->withSession(["broker_login.{$provider}" => [
            'state' => $state, 'user_id' => $user->id, 'expires_at' => now()->addMinutes(5)->timestamp,
        ]]);
    }

    // ---- providers --------------------------------------------------------------------

    public function test_zerodha_login_url_carries_the_api_key_and_the_state(): void
    {
        $url = $this->brokers()->provider('zerodha')->authorizationUrl('st4te', 'https://app.test/brokers/zerodha/callback');

        $this->assertStringStartsWith('https://kite.zerodha.com/connect/login?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('3', $query['v']);
        $this->assertSame('kitekey', $query['api_key']);
        $this->assertSame('state=st4te', $query['redirect_params']);
    }

    public function test_zerodha_signs_the_token_exchange_with_the_documented_checksum(): void
    {
        $this->fakeKite([]);

        $session = $this->brokers()->provider('zerodha')->completeLogin(['request_token' => 'rt123', 'status' => 'success'], 'unused');

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.kite.trade/session/token'
                && $request->hasHeader('X-Kite-Version', '3')
                && $request['api_key'] === 'kitekey'
                && $request['request_token'] === 'rt123'
                && $request['checksum'] === hash('sha256', 'kitekey'.'rt123'.'kitesecret');
        });
        $this->assertSame('kite-access-token', $session->accessToken);
        $this->assertSame('AB1234', $session->brokerUserId);
        $this->assertTrue($session->expiresAt->isFuture());
        $this->assertSame('06:00', $session->expiresAt->timezone('Asia/Kolkata')->format('H:i'));
    }

    public function test_zerodha_holdings_add_t1_and_pledged_shares_merge_duplicates_and_use_the_token_header(): void
    {
        $this->fakeKite([
            $this->kiteHolding('RELIANCE', 10, 2500, ['t1_quantity' => 2, 'collateral_quantity' => 3]),
            $this->kiteHolding('INFY', 10, 1000),
            $this->kiteHolding('INFY', 30, 1400, ['product' => 'MTF']),
            $this->kiteHolding('SOLD', 0, 50),
        ]);

        $holdings = collect($this->brokers()->provider('zerodha')->holdings('tok'))->keyBy('symbol');

        $this->assertCount(2, $holdings);
        $this->assertEquals(15, $holdings['RELIANCE']->quantity);
        $this->assertEquals(40, $holdings['INFY']->quantity);
        $this->assertEqualsWithDelta(1300.0, $holdings['INFY']->averagePrice, 0.001);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'token kitekey:tok'));
    }

    public function test_zerodha_token_exception_means_the_login_expired(): void
    {
        Http::fake(['api.kite.trade/portfolio/holdings' => Http::response(['status' => 'error', 'message' => 'Incorrect api_key or access_token.', 'error_type' => 'TokenException'], 403)]);

        $this->expectException(BrokerAuthException::class);
        $this->brokers()->provider('zerodha')->holdings('stale');
    }

    public function test_upstox_oauth_exchange_and_holdings(): void
    {
        $provider = $this->brokers()->provider('upstox');
        $url = $provider->authorizationUrl('st4te', 'https://app.test/cb');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://api.upstox.com/v2/login/authorization/dialog?', $url);
        $this->assertSame(['code', 'upx-id', 'https://app.test/cb', 'st4te'], [$query['response_type'], $query['client_id'], $query['redirect_uri'], $query['state']]);

        Http::fake([
            'api.upstox.com/v2/login/authorization/token' => Http::response(['access_token' => 'upx-token', 'user_id' => 'UP99', 'user_name' => 'Ravi', 'email' => 'r@example.com']),
            'api.upstox.com/v2/portfolio/long-term-holdings' => Http::response(['status' => 'success', 'data' => [
                ['trading_symbol' => 'TCS', 'exchange' => 'NSE', 'isin' => 'INE467B01029', 'company_name' => 'TCS', 'quantity' => 4, 't1_quantity' => 1, 'average_price' => 3000.5, 'last_price' => 3100],
            ]]),
        ]);

        $session = $provider->completeLogin(['code' => 'abc'], 'https://app.test/cb');
        $holdings = $provider->holdings('upx-token');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/login/authorization/token')
            && $request['grant_type'] === 'authorization_code' && $request['code'] === 'abc'
            && $request['client_secret'] === 'upx-secret' && $request['redirect_uri'] === 'https://app.test/cb');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'long-term-holdings') && $request->hasHeader('Authorization', 'Bearer upx-token'));
        $this->assertSame('UP99', $session->brokerUserId);
        $this->assertSame('03:30', $session->expiresAt->timezone('Asia/Kolkata')->format('H:i'));
        $this->assertEquals(5, $holdings[0]->quantity);
    }

    public function test_upstox_invalid_token_is_an_auth_failure_but_a_server_error_is_not(): void
    {
        $provider = $this->brokers()->provider('upstox');

        Http::fake(['api.upstox.com/*' => Http::response(['status' => 'error', 'errors' => [['errorCode' => 'UDAPI100050']]], 401)]);
        try {
            $provider->holdings('old');
            $this->fail('Expected BrokerAuthException');
        } catch (BrokerAuthException) {
            $this->addToAssertionCount(1);
        }

        $this->freshHttp();
        Http::fake(['api.upstox.com/*' => Http::response('oops', 503)]);
        try {
            $provider->holdings('tok');
            $this->fail('Expected BrokerException');
        } catch (BrokerException $exception) {
            $this->assertNotInstanceOf(BrokerAuthException::class, $exception);
            $this->assertStringNotContainsString('tok', $exception->getMessage());
        }
    }

    // ---- access ---------------------------------------------------------------------

    public function test_broker_sync_is_admin_only_until_an_admin_opens_it_to_clients(): void
    {
        $this->get(route('brokers.connect', 'zerodha'))->assertRedirect(route('login'));

        $pro = User::factory()->subscribed('PRO')->create();
        $this->actingAs($pro)->get(route('brokers.connect', 'zerodha'))->assertRedirect(route('dashboard'));
        $this->actingAs($pro)->get(route('portfolio.index'))->assertOk()->assertDontSee('Broker connections');

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('brokers.connect', 'zerodha'))->assertRedirect();
        $this->assertStringNotContainsString(route('dashboard'), (string) $this->actingAs($admin)->get(route('brokers.connect', 'zerodha'))->headers->get('Location'));
    }

    public function test_connect_sends_the_user_to_the_broker_and_remembers_the_state(): void
    {
        $user = $this->proUser();

        $response = $this->actingAs($user)->get(route('brokers.connect', 'zerodha'));

        $response->assertRedirectContains('https://kite.zerodha.com/connect/login');
        $session = session('broker_login.zerodha');
        $this->assertSame($user->id, $session['user_id']);
        $this->assertSame(40, strlen($session['state']));
        $this->assertStringContainsString(rawurlencode('state='.$session['state']), $response->headers->get('Location'));
    }

    public function test_connect_explains_when_the_platform_has_no_keys_for_that_broker(): void
    {
        config(['brokers.providers.zerodha.api_key' => null]);

        $this->actingAs($this->proUser())->get(route('brokers.connect', 'zerodha'))
            ->assertRedirect(route('brokers.index'))
            ->assertSessionHas('error');
        $this->actingAs($this->proUser())->get(route('brokers.connect', 'nobroker'))->assertNotFound();
    }

    // ---- callback security ------------------------------------------------------------

    public function test_callback_rejects_a_wrong_missing_expired_or_foreign_state_and_stores_nothing(): void
    {
        $user = $this->proUser();
        $this->fakeKite([$this->kiteHolding('RELIANCE', 1, 100)]);

        $this->startLogin($user);
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'zerodha', 'request_token' => 'rt', 'state' => 'forged']))
            ->assertRedirect(route('portfolio.index'))->assertSessionHas('error');

        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'zerodha', 'request_token' => 'rt']))
            ->assertSessionHas('error');

        $this->withSession(['broker_login.zerodha' => ['state' => 'good-state', 'user_id' => $user->id, 'expires_at' => now()->subMinute()->timestamp]]);
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'zerodha', 'request_token' => 'rt', 'state' => 'good-state']))
            ->assertSessionHas('error');

        $other = $this->proUser();
        $this->startLogin($other);
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'zerodha', 'request_token' => 'rt', 'state' => 'good-state']))
            ->assertSessionHas('error');

        $this->assertSame(0, BrokerConnection::query()->count());
        Http::assertNothingSent();
    }

    public function test_state_can_only_be_used_once(): void
    {
        $user = $this->proUser();
        $this->fakeKite([$this->kiteHolding('RELIANCE', 1, 100)]);
        $this->stock('RELIANCE', 'Reliance Industries');
        $this->startLogin($user);

        $query = ['provider' => 'zerodha', 'request_token' => 'rt', 'state' => 'good-state'];
        $this->actingAs($user)->get(route('brokers.callback', $query))->assertSessionHas('success');
        $this->actingAs($user)->get(route('brokers.callback', $query))->assertSessionHas('error');
    }

    // ---- connect + sync ---------------------------------------------------------------

    public function test_a_successful_login_stores_an_encrypted_token_then_waits_for_the_review_before_importing(): void
    {
        $user = $this->proUser();
        $reliance = $this->stock('RELIANCE', 'Reliance Industries');
        $this->stock('TCS', 'Tata Consultancy Services');
        $this->fakeKite([
            $this->kiteHolding('RELIANCE', 10, 2500),
            $this->kiteHolding('TCS', 4, 3000.5),
            $this->kiteHolding('NOTLISTED', 7, 10),
        ]);
        $this->startLogin($user);

        $response = $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'zerodha', 'request_token' => 'rt', 'state' => 'good-state']));

        $connection = BrokerConnection::query()->firstOrFail();
        $response->assertRedirect(route('brokers.review', $connection));
        $this->assertSame('AB1234', $connection->broker_user_id);
        $this->assertSame('kite-access-token', $connection->access_token);
        $this->assertNotSame('kite-access-token', DB::table('broker_connections')->value('access_token'), 'Token must be encrypted at rest.');
        $this->assertArrayNotHasKey('access_token', $connection->toArray());
        $this->assertSame(0, Portfolio::query()->count(), 'Nothing is imported before the client confirms.');

        $this->actingAs($user)->post(route('brokers.sync', $connection))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '2 holdings imported') && str_contains($message, 'NOTLISTED'))
            ->assertSessionHas('broker_done');

        $connection->refresh();
        $portfolio = Portfolio::query()->findOrFail($connection->portfolio_id);
        $this->assertSame($user->id, $portfolio->user_id);
        $this->assertCount(2, $portfolio->transactions);
        $this->assertDatabaseHas('portfolio_transactions', [
            'portfolio_id' => $portfolio->id, 'stock_id' => $reliance->id, 'transaction_type' => 'BUY',
            'quantity' => 10, 'unit_price' => 2500, 'external_id' => 'broker:zerodha:NSE:RELIANCE',
        ]);
    }

    public function test_resync_replaces_broker_rows_but_keeps_transactions_added_by_hand(): void
    {
        $user = $this->proUser();
        $this->stock('RELIANCE', 'Reliance Industries');
        $this->stock('TCS', 'Tata Consultancy Services');
        $this->fakeKite([$this->kiteHolding('RELIANCE', 10, 2500), $this->kiteHolding('TCS', 4, 3000)]);
        $connection = $this->connectAndImport($user);

        PortfolioTransaction::create([
            'portfolio_id' => $connection->portfolio_id, 'asset_type' => 'EQUITY', 'transaction_type' => 'BUY', 'instrument_key' => 'STOCK:1',
            'instrument_name' => 'Manual', 'symbol' => 'RELIANCE', 'transaction_date' => '2026-01-01', 'quantity' => 1, 'unit_price' => 1, 'amount' => 1, 'external_id' => null,
        ]);

        $this->fakeKite([$this->kiteHolding('RELIANCE', 12, 2600)]);
        $this->actingAs($user)->post(route('brokers.sync', $connection))->assertSessionHas('success');

        $rows = PortfolioTransaction::query()->where('portfolio_id', $connection->portfolio_id)->get();
        $this->assertSame(2, $rows->count(), 'TCS was sold; the manual row is kept.');
        $this->assertEquals(12, $rows->firstWhere('external_id', 'broker:zerodha:NSE:RELIANCE')->quantity);
        $this->assertNotNull($rows->firstWhere('external_id', null));
        $this->assertSame(1, Portfolio::query()->count(), 'The same portfolio is reused.');
    }

    public function test_an_expired_session_is_flagged_and_never_sent_to_the_broker(): void
    {
        $user = $this->proUser();
        $connection = BrokerConnection::create([
            'user_id' => $user->id, 'provider' => 'zerodha', 'broker_user_id' => 'AB1234', 'access_token' => 'old',
            'token_expires_at' => now()->subHour(), 'status' => 'connected',
        ]);

        $this->actingAs($user)->post(route('brokers.sync', $connection))->assertSessionHas('warning');

        $this->assertSame('expired', $connection->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_the_broker_rejecting_the_token_marks_the_connection_expired(): void
    {
        $user = $this->proUser();
        $connection = BrokerConnection::create([
            'user_id' => $user->id, 'provider' => 'zerodha', 'broker_user_id' => 'AB1234', 'access_token' => 'revoked',
            'token_expires_at' => now()->addHours(3), 'status' => 'connected',
        ]);
        Http::fake(['api.kite.trade/*' => Http::response(['status' => 'error', 'error_type' => 'TokenException', 'message' => 'x'], 403)]);

        $this->actingAs($user)->post(route('brokers.sync', $connection))->assertSessionHas('warning');

        $this->assertSame('expired', $connection->fresh()->status);
    }

    public function test_a_broker_outage_is_reported_without_losing_the_connection(): void
    {
        $user = $this->proUser();
        $connection = BrokerConnection::create([
            'user_id' => $user->id, 'provider' => 'zerodha', 'broker_user_id' => 'AB1234', 'access_token' => 'tok',
            'token_expires_at' => now()->addHours(3), 'status' => 'connected',
        ]);
        Http::fake(['api.kite.trade/*' => Http::response('down', 503)]);

        $this->actingAs($user)->post(route('brokers.sync', $connection))->assertSessionHas('error');

        $this->assertSame('error', $connection->fresh()->status);
        $this->assertStringNotContainsString('tok', (string) $connection->fresh()->last_error);
    }

    // ---- ownership + disconnect -------------------------------------------------------

    public function test_users_cannot_sync_or_disconnect_someone_elses_broker_account(): void
    {
        $owner = $this->proUser();
        $connection = BrokerConnection::create([
            'user_id' => $owner->id, 'provider' => 'zerodha', 'broker_user_id' => 'AB1234', 'access_token' => 'tok', 'token_expires_at' => now()->addHour(),
        ]);
        $intruder = $this->proUser();

        $this->actingAs($intruder)->post(route('brokers.sync', $connection))->assertNotFound();
        $this->actingAs($intruder)->delete(route('brokers.destroy', $connection))->assertNotFound();
        $this->assertDatabaseHas('broker_connections', ['id' => $connection->id]);
    }

    public function test_disconnect_revokes_the_token_deletes_it_and_keeps_the_portfolio(): void
    {
        $user = $this->proUser();
        $this->stock('RELIANCE', 'Reliance Industries');
        $this->fakeKite([$this->kiteHolding('RELIANCE', 10, 2500)]);
        $connection = $this->connectAndImport($user);
        $portfolioId = $connection->portfolio_id;
        $this->freshHttp();
        Http::fake(['api.kite.trade/session/token*' => Http::response(['status' => 'success', 'data' => true])]);

        $this->actingAs($user)->delete(route('brokers.destroy', $connection))->assertSessionHas('success');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_contains($request->url(), 'access_token=kite-access-token'));
        $this->assertDatabaseMissing('broker_connections', ['id' => $connection->id]);
        $this->assertDatabaseHas('portfolios', ['id' => $portfolioId]);
        $this->assertDatabaseHas('portfolio_transactions', ['portfolio_id' => $portfolioId]);
    }

    // ---- guided wizard ----------------------------------------------------------------

    public function test_step_one_lists_the_brokers_and_requires_a_signed_in_plan_member(): void
    {
        $this->get(route('brokers.index'))->assertRedirect(route('login'));

        $this->actingAs($this->proUser())->get(route('brokers.index'))
            ->assertOk()
            ->assertSee('Add your portfolio from your broker')
            ->assertSee('Zerodha (Kite Connect)')
            ->assertSee('Upstox')
            ->assertSee('upload a holdings file (CSV)')
            ->assertSee(route('brokers.start', 'zerodha'), false);
    }

    public function test_step_one_marks_unconfigured_brokers_as_unavailable(): void
    {
        config(['brokers.providers.upstox.client_id' => null]);

        $this->actingAs($this->proUser())->get(route('brokers.index'))
            ->assertOk()
            ->assertSee('Not available yet')
            ->assertDontSee(route('brokers.start', 'upstox'), false);
        $this->actingAs($this->proUser())->get(route('brokers.start', 'upstox'))
            ->assertRedirect(route('brokers.index'))->assertSessionHas('error');
    }

    public function test_step_two_explains_the_process_and_asks_for_consent(): void
    {
        $this->actingAs($this->proUser())->get(route('brokers.start', 'zerodha'))
            ->assertOk()
            ->assertSee('Connect Zerodha')
            ->assertSee('We will never')
            ->assertSee('Place, change or cancel any order')
            ->assertSee('name="consent"', false)
            ->assertSee(route('brokers.authorize', 'zerodha'), false);
    }

    public function test_the_login_cannot_start_without_ticking_consent_and_consent_is_recorded(): void
    {
        $user = $this->proUser();

        $this->actingAs($user)->post(route('brokers.authorize', 'zerodha'))
            ->assertSessionHasErrors('consent');
        $this->assertNull(session('broker_login.zerodha'));

        $this->actingAs($user)->post(route('brokers.authorize', 'zerodha'), ['consent' => '1'])
            ->assertRedirectContains('https://kite.zerodha.com/connect/login');
        $this->assertNotNull(session('broker_login.zerodha.consented_at'));

        $this->fakeKite([$this->kiteHolding('RELIANCE', 1, 100)]);
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'zerodha', 'request_token' => 'rt', 'state' => session('broker_login.zerodha.state')]));
        $this->assertNotNull(BrokerConnection::query()->firstOrFail()->consented_at);
    }

    public function test_the_review_step_shows_what_will_be_imported_without_writing_anything(): void
    {
        $user = $this->proUser();
        $this->stock('RELIANCE', 'Reliance Industries');
        $this->fakeKite([$this->kiteHolding('RELIANCE', 10, 2500), $this->kiteHolding('NOTLISTED', 3, 40)]);
        $connection = BrokerConnection::create([
            'user_id' => $user->id, 'provider' => 'zerodha', 'broker_user_id' => 'AB1234', 'broker_user_name' => 'Asha Trader',
            'access_token' => 'tok', 'token_expires_at' => now()->addHours(5),
        ]);

        $this->actingAs($user)->get(route('brokers.review', $connection))
            ->assertOk()
            ->assertSee('Review your Zerodha holdings')
            ->assertSee('Nothing has been added yet')
            ->assertSee('Reliance Industries')
            ->assertSee('₹25,000.00')
            ->assertSee('Not in our database')
            ->assertSee('Import 1 holding')
            ->assertSee('Zerodha (Kite Connect) · AB1234');

        $this->assertSame(0, Portfolio::query()->count());
        $this->assertSame(0, PortfolioTransaction::query()->count());
    }

    public function test_the_review_step_protects_ownership_and_handles_an_expired_login(): void
    {
        $owner = $this->proUser();
        $connection = BrokerConnection::create([
            'user_id' => $owner->id, 'provider' => 'zerodha', 'broker_user_id' => 'AB1234', 'access_token' => 'tok', 'token_expires_at' => now()->addHour(),
        ]);

        $this->actingAs($this->proUser())->get(route('brokers.review', $connection))->assertNotFound();

        $connection->forceFill(['token_expires_at' => now()->subMinute()])->save();
        $this->actingAs($owner)->get(route('brokers.review', $connection))
            ->assertRedirect(route('brokers.start', 'zerodha'))
            ->assertSessionHas('warning');
    }

    public function test_reconnecting_an_account_already_in_use_refreshes_without_another_review(): void
    {
        $user = $this->proUser();
        $this->stock('RELIANCE', 'Reliance Industries');
        $this->fakeKite([$this->kiteHolding('RELIANCE', 10, 2500)]);
        $first = $this->connectAndImport($user);

        $this->fakeKite([$this->kiteHolding('RELIANCE', 11, 2550)]);
        $this->startLogin($user);
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'zerodha', 'request_token' => 'rt2', 'state' => 'good-state']))
            ->assertRedirect(route('portfolio.index', ['portfolio' => $first->portfolio_id]))
            ->assertSessionHas('success');

        $this->assertSame(1, BrokerConnection::query()->count());
        $this->assertEquals(11, PortfolioTransaction::query()->where('portfolio_id', $first->portfolio_id)->value('quantity'));
    }

    public function test_the_portfolio_page_offers_the_guided_start_and_the_all_set_banner(): void
    {
        $user = $this->proUser();

        $this->actingAs($user)->get(route('portfolio.index'))
            ->assertOk()
            ->assertSee('Add your portfolio in 4 easy steps')
            ->assertSee(route('brokers.index'), false);

        $this->actingAs($user)->withSession(['broker_done' => 'Zerodha (Kite Connect)'])->get(route('portfolio.index'))
            ->assertSee('You are all set')
            ->assertSee('Zerodha (Kite Connect) portfolio is ready');
    }

    // ---- UI + scheduler ---------------------------------------------------------------

    public function test_portfolio_page_shows_the_broker_panel_without_exposing_tokens(): void
    {
        $user = $this->proUser();
        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Zerodha', 'portfolio_type' => 'EQUITY', 'currency' => 'INR']);
        BrokerConnection::create([
            'user_id' => $user->id, 'provider' => 'zerodha', 'broker_user_id' => 'AB1234', 'broker_user_name' => 'Asha Trader',
            'access_token' => 'super-secret-token', 'token_expires_at' => now()->addHours(5), 'status' => 'connected', 'portfolio_id' => $portfolio->id,
        ]);

        $this->actingAs($user)->get(route('portfolio.index'))
            ->assertOk()
            ->assertSee('Broker connections')
            ->assertSee('never see or store your broker password', false)
            ->assertSee('Asha Trader')
            ->assertSee('Sync now')
            ->assertDontSee('super-secret-token')
            ->assertSee(route('brokers.start', 'upstox'), false);
    }

    public function test_clients_see_manual_entry_only_while_broker_sync_is_admin_only(): void
    {
        $this->actingAs(User::factory()->subscribed('STARTER')->create())->get(route('portfolio.index'))
            ->assertOk()
            ->assertDontSee('Broker connections')
            ->assertDontSee(route('brokers.connect', 'zerodha'), false);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('portfolio.index'))->assertOk()->assertSee('Broker connections');
    }

    public function test_the_scheduled_sync_expires_stale_logins_and_refreshes_valid_ones(): void
    {
        $user = $this->proUser();
        $this->stock('RELIANCE', 'Reliance Industries');
        $stale = BrokerConnection::create(['user_id' => $user->id, 'provider' => 'zerodha', 'broker_user_id' => 'OLD1', 'access_token' => 'a', 'token_expires_at' => now()->subHour()]);
        $valid = BrokerConnection::create(['user_id' => $user->id, 'provider' => 'zerodha', 'broker_user_id' => 'NEW1', 'access_token' => 'b', 'token_expires_at' => now()->addHours(4)]);
        Http::fake(['api.kite.trade/portfolio/holdings' => Http::response(['status' => 'success', 'data' => [$this->kiteHolding('RELIANCE', 5, 2000)]])]);

        $this->artisan('brokers:sync')->expectsOutputToContain('Synced 1, failed 0, newly expired 1')->assertSuccessful();

        $this->assertSame('expired', $stale->fresh()->status);
        $this->assertNotNull($valid->fresh()->last_synced_at);
        Http::assertSentCount(1);
    }

    public function test_admins_can_hold_broker_sync_from_feature_access(): void
    {
        $user = $this->proUser();
        app(FeatureAccess::class)->save('broker_sync', false, ['trial' => true, 'pro' => true, 'elite' => true]);

        $this->actingAs($user)->get(route('brokers.connect', 'zerodha'))->assertRedirect(route('dashboard'));
        $this->actingAs($user)->get(route('portfolio.index'))->assertOk()->assertDontSee('Broker connections');
    }

    public function test_behind_a_tunnel_pages_keep_their_assets_on_https_only_when_proxies_are_trusted(): void
    {
        $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'demo.example.test', 'X-Forwarded-Port' => '443'];

        // Untrusted: the app ignores the forwarded headers, so assets stay on the plain-http APP_URL,
        // which an https page's browser blocks as mixed content.
        $this->withHeaders($headers)->get(route('risk-calculator.index'))
            ->assertOk()
            ->assertSee('http://localhost:8000/build/assets/', false)
            ->assertDontSee('https://demo.example.test/build/assets/', false);

        TrustProxies::at('*');
        try {
            $this->withHeaders($headers)->get(route('risk-calculator.index'))
                ->assertOk()
                ->assertSee('https://demo.example.test/build/assets/', false);
        } finally {
            TrustProxies::flushState();
        }
    }
}
