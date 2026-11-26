<?php

namespace Tests\Feature;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use App\Models\BrokerConnection;
use App\Models\Portfolio;
use App\Models\Stock;
use App\Models\User;
use App\Services\Brokers\BrokerManager;
use App\Services\FeatureAccess;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FyersAndDhanTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'brokers.providers.fyers.app_id' => 'ABCD-100',
            'brokers.providers.fyers.app_secret' => 'fyers-secret',
            'brokers.providers.dhan.partner_id' => 'partner-1',
            'brokers.providers.dhan.partner_secret' => 'partner-secret',
        ]);
        Http::preventStrayRequests();
    }

    private function brokers(): BrokerManager
    {
        return app(BrokerManager::class);
    }

    private function fresh(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function pro(): User
    {
        app(FeatureAccess::class)->save('broker_sync', true, ['free' => true, 'trial' => true, 'starter' => true, 'pro' => true, 'elite' => true]);

        return User::factory()->subscribed('PRO')->create();
    }

    // ---- Fyers --------------------------------------------------------------------------

    public function test_fyers_login_url_follows_the_documented_authorization_request(): void
    {
        $url = $this->brokers()->provider('fyers')->authorizationUrl('st4te', 'https://app.test/brokers/fyers/callback');

        $this->assertStringStartsWith('https://api-t1.fyers.in/api/v3/generate-authcode?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['ABCD-100', 'https://app.test/brokers/fyers/callback', 'code', 'st4te'], [$query['client_id'], $query['redirect_uri'], $query['response_type'], $query['state']]);
    }

    public function test_fyers_exchanges_the_auth_code_with_the_sha256_app_hash_and_reads_the_profile(): void
    {
        Http::fake([
            'api-t1.fyers.in/api/v3/validate-authcode' => Http::response(['s' => 'ok', 'code' => 200, 'access_token' => 'fy-token', 'refresh_token' => 'fy-refresh']),
            'api-t1.fyers.in/api/v3/profile' => Http::response(['s' => 'ok', 'code' => 200, 'data' => ['fy_id' => 'XY12345', 'name' => 'Asha Trader']]),
        ]);

        $session = $this->brokers()->provider('fyers')->completeLogin(['auth_code' => 'ac-1', 's' => 'ok', 'code' => '200', 'state' => 'x'], 'unused');

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/validate-authcode')
            && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'ac-1'
            && $request['appIdHash'] === hash('sha256', 'ABCD-100:fyers-secret'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/profile') && $request->hasHeader('Authorization', 'ABCD-100:fy-token'));
        $this->assertSame(['fy-token', 'XY12345', 'Asha Trader'], [$session->accessToken, $session->brokerUserId, $session->userName]);
        $this->assertSame('06:30', $session->expiresAt->timezone('Asia/Kolkata')->format('H:i'));
        $this->assertTrue($session->expiresAt->isFuture());
    }

    public function test_fyers_rejects_an_incomplete_or_failed_callback_before_calling_the_broker(): void
    {
        Http::fake();

        foreach ([[], ['s' => 'error', 'auth_code' => 'x'], ['code' => '200']] as $parameters) {
            try {
                $this->brokers()->provider('fyers')->completeLogin($parameters, 'unused');
                $this->fail('Expected a BrokerException.');
            } catch (BrokerException) {
                $this->addToAssertionCount(1);
            }
        }
        Http::assertNothingSent();
    }

    public function test_fyers_holdings_keep_only_company_shares_and_strip_the_exchange_and_series(): void
    {
        Http::fake(['api-t1.fyers.in/api/v3/holdings' => Http::response(['s' => 'ok', 'code' => 200, 'overall' => ['count_total' => 4], 'holdings' => [
            ['symbol' => 'NSE:IDEA-EQ', 'isin' => 'INE669E01016', 'quantity' => 10, 'remainingQuantity' => 8, 'costPrice' => 6.5, 'ltp' => 7.9, 'qty_t1' => 0],
            ['symbol' => 'NSE:M&M-EQ', 'quantity' => 2, 'remainingQuantity' => 2, 'costPrice' => 2500, 'ltp' => 2600],
            ['symbol' => 'NSE:SOMEFUND-MF', 'quantity' => 100, 'remainingQuantity' => 100, 'costPrice' => 10, 'ltp' => 11],
            ['symbol' => 'BSE:ABC-BE', 'quantity' => 5, 'costPrice' => 50, 'ltp' => 51],
            ['symbol' => 'garbage', 'quantity' => 1],
        ]])]);

        $holdings = collect($this->brokers()->provider('fyers')->holdings('fy-token'))->keyBy('symbol');

        $this->assertEqualsCanonicalizing(['IDEA', 'M&M', 'ABC'], $holdings->keys()->all());
        $this->assertSame(8.0, $holdings['IDEA']->quantity, 'remainingQuantity is already net of today\'s sales.');
        $this->assertSame([6.5, 7.9, 'NSE', 'INE669E01016'], [$holdings['IDEA']->averagePrice, $holdings['IDEA']->lastPrice, $holdings['IDEA']->exchange, $holdings['IDEA']->isin]);
        $this->assertSame('BSE', $holdings['ABC']->exchange);
        $this->assertSame(5.0, $holdings['ABC']->quantity, 'Falls back to quantity when remainingQuantity is absent.');
    }

    public function test_fyers_token_error_codes_mean_the_login_expired_even_inside_an_http_200(): void
    {
        foreach ([-8, -15, -16, -17] as $code) {
            $this->fresh();
            Http::fake(['api-t1.fyers.in/*' => Http::response(['s' => 'error', 'code' => $code, 'message' => 'x'], 200)]);
            try {
                $this->brokers()->provider('fyers')->holdings('stale');
                $this->fail("Expected BrokerAuthException for {$code}.");
            } catch (BrokerAuthException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->fresh();
        Http::fake(['api-t1.fyers.in/*' => Http::response(['s' => 'error', 'code' => -429, 'message' => 'slow'], 429)]);
        try {
            $this->brokers()->provider('fyers')->holdings('tok');
            $this->fail('Expected a BrokerException.');
        } catch (BrokerException $exception) {
            $this->assertNotInstanceOf(BrokerAuthException::class, $exception);
            $this->assertStringContainsString('rate limiting', $exception->getMessage());
        }
    }

    // ---- Dhan ---------------------------------------------------------------------------

    public function test_dhan_creates_a_consent_for_every_login_and_sends_the_user_to_dhans_own_page(): void
    {
        Http::fake(['auth.dhan.co/partner/generate-consent' => Http::response(['consentId' => 'consent-123', 'consentStatus' => 'GENERATED'])]);

        $url = $this->brokers()->provider('dhan')->authorizationUrl('ignored', 'https://app.test/brokers/dhan/callback');

        $this->assertSame('https://auth.dhan.co/consent-login?consentId=consent-123', $url);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->hasHeader('partner_id', 'partner-1') && $request->hasHeader('partner_secret', 'partner-secret'));
        $this->assertFalse($this->brokers()->provider('dhan')->usesStateParameter());
    }

    public function test_dhan_trades_the_token_id_for_an_access_token_with_its_own_expiry(): void
    {
        Http::fake(['auth.dhan.co/partner/consume-consent*' => Http::response([
            'dhanClientId' => '1000000001', 'dhanClientName' => 'JOHN DOE', 'dhanClientUcc' => 'CEFE4265', 'givenPowerOfAttorney' => true,
            'accessToken' => 'dhan-token', 'expiryTime' => '2030-09-23T12:37:23',
        ])]);

        $session = $this->brokers()->provider('dhan')->completeLogin(['tokenId' => 'tok-1'], 'unused');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_contains($request->url(), 'tokenId=tok-1') && $request->hasHeader('partner_secret', 'partner-secret'));
        $this->assertSame(['dhan-token', '1000000001', 'JOHN DOE'], [$session->accessToken, $session->brokerUserId, $session->userName]);
        $this->assertSame('2030-09-23 12:37:23', $session->expiresAt->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'), 'expiryTime is Indian time.');
    }

    public function test_dhan_holdings_use_the_access_token_header_and_treat_exchange_all_as_nse(): void
    {
        Http::fake(['api.dhan.co/v2/holdings' => Http::response([
            ['exchange' => 'ALL', 'tradingSymbol' => 'HDFC', 'securityId' => '1330', 'isin' => 'INE001A01036', 'totalQty' => 1000, 'dpQty' => 900, 't1Qty' => 100, 'availableQty' => 900, 'collateralQty' => 0, 'avgCostPrice' => 2655.0],
            ['exchange' => 'NSE', 'tradingSymbol' => 'INFY', 'totalQty' => 0, 'avgCostPrice' => 1500],
            ['tradingSymbol' => ''],
        ])]);

        $holdings = $this->brokers()->provider('dhan')->holdings('dhan-token');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('access-token', 'dhan-token'));
        $this->assertCount(1, $holdings, 'Zero-quantity and unnamed rows are dropped.');
        $this->assertSame(['HDFC', 'NSE', 1000.0, 2655.0], [$holdings[0]->symbol, $holdings[0]->exchange, $holdings[0]->quantity, $holdings[0]->averagePrice]);
    }

    public function test_dhan_authentication_errors_and_a_failed_consent_are_handled_safely(): void
    {
        Http::fake(['api.dhan.co/*' => Http::response(['errorType' => 'Invalid_Authentication', 'errorCode' => 'DH-901', 'errorMessage' => 'Client ID or user generated access token is invalid or expired.'], 401)]);
        try {
            $this->brokers()->provider('dhan')->holdings('stale');
            $this->fail('Expected BrokerAuthException.');
        } catch (BrokerAuthException) {
            $this->addToAssertionCount(1);
        }

        $this->fresh();
        Http::fake(['auth.dhan.co/*' => Http::response('partner not approved', 403)]);
        $this->expectException(BrokerException::class);
        $this->brokers()->provider('dhan')->authorizationUrl('s', 'r');
    }

    // ---- the guided flow works for the new brokers --------------------------------------

    public function test_the_wizard_lists_the_new_brokers_with_their_own_login_hints(): void
    {
        $this->actingAs($this->pro())->get(route('brokers.index'))
            ->assertOk()
            ->assertSee('Fyers')
            ->assertSee('You will log in with your Fyers client ID, PIN and 2-factor code.')
            ->assertSee('Dhan')
            ->assertSee('You will log in with your Dhan client ID, PIN and OTP.')
            ->assertSee(route('brokers.start', 'fyers'), false)
            ->assertSee(route('brokers.start', 'dhan'), false);
    }

    public function test_an_unconfigured_new_broker_tells_admins_exactly_what_to_set_up(): void
    {
        config(['brokers.providers.dhan.partner_id' => null, 'brokers.providers.fyers.app_id' => null]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('brokers.index'))
            ->assertOk()
            ->assertSee('/brokers/dhan/callback')
            ->assertSee('apply for partner access first')
            ->assertSee('/brokers/fyers/callback');
        $this->actingAs($admin)->get(route('portfolio.index'))->assertSee('FYERS_APP_ID, FYERS_APP_SECRET')->assertSee('DHAN_PARTNER_ID, DHAN_PARTNER_SECRET');
    }

    public function test_a_fyers_login_goes_end_to_end_through_the_callback_with_state_checking(): void
    {
        $user = $this->pro();
        Stock::create(['symbol' => 'IDEA', 'company_name' => 'Vodafone Idea Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        Http::fake([
            'api-t1.fyers.in/api/v3/validate-authcode' => Http::response(['s' => 'ok', 'code' => 200, 'access_token' => 'fy-token']),
            'api-t1.fyers.in/api/v3/profile' => Http::response(['s' => 'ok', 'data' => ['fy_id' => 'XY12345', 'name' => 'Asha']]),
            'api-t1.fyers.in/api/v3/holdings' => Http::response(['s' => 'ok', 'holdings' => [['symbol' => 'NSE:IDEA-EQ', 'remainingQuantity' => 8, 'costPrice' => 6.5, 'ltp' => 7.9]]]),
        ]);

        $this->actingAs($user)->post(route('brokers.authorize', 'fyers'), ['consent' => '1'])->assertRedirectContains('https://api-t1.fyers.in/api/v3/generate-authcode');
        $state = session('broker_login.fyers.state');

        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'fyers', 'auth_code' => 'ac', 's' => 'ok', 'state' => 'forged']))->assertSessionHas('error');
        $this->assertSame(0, BrokerConnection::query()->count());

        $this->actingAs($user)->post(route('brokers.authorize', 'fyers'), ['consent' => '1']);
        $state = session('broker_login.fyers.state');
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'fyers', 'auth_code' => 'ac', 's' => 'ok', 'state' => $state]))
            ->assertRedirect(route('brokers.review', BrokerConnection::query()->firstOrFail()));

        $connection = BrokerConnection::query()->firstOrFail();
        $this->assertSame(['fyers', 'XY12345'], [$connection->provider, $connection->broker_user_id]);
        $this->actingAs($user)->post(route('brokers.sync', $connection))->assertSessionHas('success');
        $this->assertSame(1, Portfolio::query()->firstOrFail()->transactions()->count());
    }

    public function test_dhan_works_without_a_state_value_but_still_needs_a_login_started_by_this_user(): void
    {
        $user = $this->pro();
        Stock::create(['symbol' => 'HDFC', 'company_name' => 'HDFC Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        Http::fake([
            'auth.dhan.co/partner/generate-consent' => Http::response(['consentId' => 'c-1']),
            'auth.dhan.co/partner/consume-consent*' => Http::response(['dhanClientId' => '1000000001', 'dhanClientName' => 'JOHN', 'accessToken' => 'dhan-token', 'expiryTime' => '2030-01-01T10:00:00']),
            'api.dhan.co/v2/holdings' => Http::response([['exchange' => 'ALL', 'tradingSymbol' => 'HDFC', 'totalQty' => 5, 'avgCostPrice' => 2000]]),
        ]);

        // A tokenId arriving with no login started by this user is refused.
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'dhan', 'tokenId' => 'attacker-token']))->assertSessionHas('error');
        $this->assertSame(0, BrokerConnection::query()->count());

        $this->actingAs($user)->post(route('brokers.authorize', 'dhan'), ['consent' => '1'])->assertRedirect('https://auth.dhan.co/consent-login?consentId=c-1');
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'dhan', 'tokenId' => 'tok-1']))->assertRedirect();

        $connection = BrokerConnection::query()->firstOrFail();
        $this->assertSame(['dhan', '1000000001'], [$connection->provider, $connection->broker_user_id]);

        // The pending login is single use: replaying the callback does nothing.
        $this->actingAs($user)->get(route('brokers.callback', ['provider' => 'dhan', 'tokenId' => 'tok-1']))->assertSessionHas('error');
        $this->assertSame(1, BrokerConnection::query()->count());
    }

    public function test_when_dhan_cannot_create_a_consent_the_client_sees_a_clear_message(): void
    {
        $user = $this->pro();
        Http::fake(['auth.dhan.co/*' => Http::response('partner not approved', 403)]);

        $this->actingAs($user)->post(route('brokers.authorize', 'dhan'), ['consent' => '1'])
            ->assertRedirect(route('brokers.index'))
            ->assertSessionHas('error');
        $this->assertNull(session('broker_login.dhan'));
    }
}
