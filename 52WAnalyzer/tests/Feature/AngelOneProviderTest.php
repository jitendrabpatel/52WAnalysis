<?php

namespace Tests\Feature;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use App\Models\BrokerConnection;
use App\Models\Stock;
use App\Models\User;
use App\Services\Brokers\BrokerManager;
use App\Services\Brokers\BrokerProvider;
use App\Services\Brokers\Totp;
use App\Services\FeatureAccess;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AngelOneProviderTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'brokers.providers.angelone.api_key' => 'ao-key',
            'brokers.providers.angelone.client_public_ip' => '203.0.113.5',
        ]);
        Http::preventStrayRequests();
    }

    private function provider(): BrokerProvider
    {
        return app(BrokerManager::class)->provider('angelone');
    }

    private function jwt(int $exp): string
    {
        return 'h.'.rtrim(strtr(base64_encode(json_encode(['exp' => $exp])), '+/', '-_'), '=').'.s';
    }

    public function test_login_url_carries_the_api_key_and_state(): void
    {
        $url = $this->provider()->authorizationUrl('st4te', 'https://app.test/brokers/angelone/callback');

        $this->assertStringStartsWith('https://smartapi.angelone.in/publisher-login?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['ao-key', 'st4te'], [$query['api_key'], $query['state']]);
    }

    public function test_login_completes_with_profile_and_token_expiry(): void
    {
        $exp = now()->addHours(5)->getTimestamp();
        Http::fake(['apiconnect.angelone.in/*getProfile' => Http::response([
            'status' => true, 'data' => ['clientcode' => 'A123', 'name' => 'Asha', 'email' => 'a@example.test'],
        ])]);

        $session = $this->provider()->completeLogin(['auth_token' => $this->jwt($exp)], 'x');

        $this->assertSame(['A123', 'Asha'], [$session->brokerUserId, $session->userName]);
        $this->assertSame($exp, $session->expiresAt->getTimestamp());
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-PrivateKey', 'ao-key')
            && $request->hasHeader('X-ClientPublicIP', '203.0.113.5')
            && str_starts_with($request->header('Authorization')[0], 'Bearer '));
    }

    public function test_holdings_keep_shares_only_and_use_documented_fields(): void
    {
        Http::fake(['apiconnect.angelone.in/*getAllHolding' => Http::response([
            'status' => true, 'message' => 'SUCCESS', 'errorcode' => '',
            'data' => ['holdings' => [
                ['tradingsymbol' => 'TATASTEEL-EQ', 'exchange' => 'NSE', 'isin' => 'INE081A01020', 'quantity' => 2, 'averageprice' => 111.87, 'ltp' => 130.15],
                ['tradingsymbol' => 'LIQUIDBEES-EQ', 'exchange' => 'NSE', 'isin' => 'X', 'quantity' => 0, 'averageprice' => 1, 'ltp' => 1],
                ['tradingsymbol' => 'GOLDBOND-GB', 'exchange' => 'NSE', 'isin' => 'Y', 'quantity' => 3, 'averageprice' => 1, 'ltp' => 1],
            ], 'totalholding' => ['totalholdingvalue' => 1]],
        ])]);

        $holdings = $this->provider()->holdings('token');

        $this->assertCount(1, $holdings);
        $this->assertSame(['TATASTEEL', 'INE081A01020', 2.0, 111.87, 130.15], [
            $holdings[0]->symbol, $holdings[0]->isin, $holdings[0]->quantity, $holdings[0]->averagePrice, $holdings[0]->lastPrice,
        ]);
    }

    public function test_an_expired_session_in_a_200_body_asks_the_user_to_reconnect(): void
    {
        Http::fake(['apiconnect.angelone.in/*' => Http::response(['status' => false, 'message' => 'Token Expired', 'errorcode' => 'AG8002'])]);

        $this->expectException(BrokerAuthException::class);
        $this->provider()->holdings('stale');
    }

    public function test_totp_matches_the_rfc_6238_test_vector(): void
    {
        // RFC 6238 appendix B: SHA-1 secret "12345678901234567890", time 59 => 94287082 (8 digits).
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

        $this->assertSame('94287082', Totp::now($secret, 59, 8));
        $this->assertSame('287082', Totp::now($secret, 59));
        $this->assertSame('287082', Totp::now(strtolower(chunk_split($secret, 8, ' ')), 59), 'Spaces and case in the secret are ignored.');
    }

    private function enableDirectLogin(): void
    {
        config(['brokers.providers.angelone.direct' => [
            'api_key' => 'direct-key', 'client_code' => 'A1234', 'pin' => '9999', 'totp_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
        ]]);
        app(FeatureAccess::class)->save('broker_sync', true, ['pro' => true]);
    }

    private function fakeDirectLogin(): void
    {
        $exp = now()->addHours(8)->getTimestamp();
        Http::fake([
            'apiconnect.angelone.in/*loginByPassword' => Http::response(['status' => true, 'data' => ['jwtToken' => $this->jwt($exp), 'refreshToken' => 'r', 'feedToken' => 'f']]),
            'apiconnect.angelone.in/*getProfile' => Http::response(['status' => true, 'data' => ['clientcode' => 'A1234', 'name' => 'Owner', 'email' => 'o@example.test']]),
            'apiconnect.angelone.in/*getAllHolding' => Http::response(['status' => true, 'data' => ['holdings' => [
                ['tradingsymbol' => 'TATASTEEL-EQ', 'exchange' => 'NSE', 'isin' => 'INE081A01020', 'quantity' => 2, 'averageprice' => 111.87, 'ltp' => 130.15],
            ]]]),
        ]);
    }

    public function test_direct_login_signs_in_with_a_generated_totp_and_uses_its_own_api_key_afterwards(): void
    {
        $this->enableDirectLogin();
        $this->fakeDirectLogin();

        $session = $this->provider()->directLogin();
        $this->provider()->holdings($session->accessToken);

        $this->assertSame(['A1234', 'Owner'], [$session->brokerUserId, $session->userName]);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'loginByPassword')
            && $request['clientcode'] === 'A1234' && $request['password'] === '9999' && preg_match('/^\d{6}$/', $request['totp']) === 1
            && $request->hasHeader('X-PrivateKey', 'direct-key'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'getAllHolding') && $request->hasHeader('X-PrivateKey', 'direct-key'));
    }

    public function test_only_admins_can_use_the_direct_login_and_it_imports_the_portfolio(): void
    {
        $this->enableDirectLogin();
        $this->fakeDirectLogin();
        Stock::create(['symbol' => 'TATASTEEL', 'company_name' => 'Tata Steel Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY', 'isin' => 'INE081A01020']);

        $pro = User::factory()->subscribed('PRO')->create();
        $this->actingAs($pro)->post(route('brokers.direct', 'angelone'))->assertNotFound();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('brokers.direct', 'angelone'))->assertRedirect();

        $connection = BrokerConnection::query()->where('user_id', $admin->id)->firstOrFail();
        $this->assertSame(['angelone', 'A1234', 'connected'], [$connection->provider, $connection->broker_user_id, $connection->status]);
        $this->assertStringStartsWith('direct:', $connection->access_token);
        $this->assertNotNull($connection->consented_at);
    }

    public function test_a_refused_direct_login_tells_the_admin_why(): void
    {
        $this->enableDirectLogin();
        Http::fake(['apiconnect.angelone.in/*' => Http::response(['status' => false, 'message' => 'Invalid client ID or MPIN', 'errorcode' => 'AB1007', 'data' => null])]);

        try {
            $this->provider()->directLogin();
            $this->fail('Expected the login to be refused.');
        } catch (BrokerException $exception) {
            $this->assertStringContainsString('Invalid client ID or MPIN (AB1007)', $exception->getMessage());
        }
    }

    public function test_direct_login_is_unavailable_until_every_credential_is_set(): void
    {
        config(['brokers.providers.angelone.direct' => ['api_key' => 'k', 'client_code' => 'A1', 'pin' => '', 'totp_secret' => 'GEZDGNBVGY3TQOJQ']]);
        app(FeatureAccess::class)->save('broker_sync', true, ['pro' => true]);

        $this->assertFalse($this->provider()->supportsDirectLogin());
        $this->actingAs(User::factory()->create(['role' => 'admin']))->post(route('brokers.direct', 'angelone'))->assertNotFound();
    }
}
