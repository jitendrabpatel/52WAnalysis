<?php

namespace App\Services\Brokers;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;

/**
 * Angel One SmartAPI "Publisher Login": the client signs in on Angel One's own
 * site and is sent back to our redirect URL with a JWT. That token is then used
 * as a Bearer token for the portfolio API.
 *
 * Holdings and error codes follow Angel One's documentation (getAllHolding,
 * Error Codes). The login redirect and profile call are NOT in the pages we
 * were given; they follow Angel One's published SDK behaviour and are
 * overridable with ANGELONE_LOGIN_URL / ANGELONE_API_URL. Verify them on the
 * first real login.
 *
 * @see https://smartapi.angelone.in/docs
 */
class AngelOneProvider extends AbstractBrokerProvider implements DirectLoginProvider
{
    /** Marks a token created by the administrator's direct login, which uses its own API key. */
    private const DIRECT_PREFIX = 'direct:';

    /** Error codes Angel One documents for a missing, invalid or expired session. */
    private const SESSION_ERROR_CODES = ['AG8001', 'AG8002', 'AG8003', 'AB8050', 'AB8051', 'AB1010', 'AB1011'];

    /** Symbol suffixes that mark ordinary company shares (not ETFs, bonds or mutual funds). */
    private const SHARE_SERIES = ['EQ', 'BE', 'BZ', 'SM', 'ST'];

    public function key(): string
    {
        return 'angelone';
    }

    public function isConfigured(): bool
    {
        return filled($this->config['api_key'] ?? null) || $this->supportsDirectLogin();
    }

    public function supportsDirectLogin(): bool
    {
        $direct = (array) ($this->config['direct'] ?? []);

        return filled($direct['api_key'] ?? null) && filled($direct['client_code'] ?? null)
            && filled($direct['pin'] ?? null) && filled($direct['totp_secret'] ?? null);
    }

    public function directLogin(): BrokerSession
    {
        if (! $this->supportsDirectLogin()) {
            throw new BrokerException('The Angel One administrator login is not set up in .env.');
        }
        $direct = (array) $this->config['direct'];

        try {
            $totp = Totp::now((string) $direct['totp_secret']);
        } catch (InvalidArgumentException) {
            throw new BrokerException('The Angel One TOTP secret in .env is not valid.');
        }

        $response = $this->send(fn (): Response => $this->headers($this->http(), (string) $direct['api_key'])
            ->post($this->apiUrl().'/rest/auth/angelbroking/user/v1/loginByPassword', [
                'clientcode' => $direct['client_code'],
                'password' => $direct['pin'],
                'totp' => $totp,
            ]));
        if ($response->json('status') === false) {
            // Only the administrator sees this, so Angel One's own reason (wrong MPIN, wrong TOTP...) is shown.
            $reason = (string) ($response->json('message') ?: 'login refused');
            $code = (string) $response->json('errorcode');

            throw new BrokerException("Angel One refused the administrator login: {$reason}".($code !== '' ? " ({$code})" : '').'. Check ANGELONE_CLIENT_CODE, ANGELONE_PIN and ANGELONE_TOTP_SECRET in .env.');
        }

        $jwt = (string) $response->json('data.jwtToken');
        if ($jwt === '') {
            throw new BrokerException('Angel One did not return a login token.');
        }
        $token = self::DIRECT_PREFIX.$jwt;

        $profile = $this->send(fn (): Response => $this->authorised($token)->get($this->apiUrl().'/rest/secure/angelbroking/user/v1/getProfile'));
        $this->assertOk($profile);

        return new BrokerSession(
            accessToken: $token,
            brokerUserId: (string) ($profile->json('data.clientcode') ?: $direct['client_code']),
            userName: $profile->json('data.name') ?: null,
            email: $profile->json('data.email') ?: null,
            expiresAt: $this->expiryOf($jwt),
        );
    }

    public function authorizationUrl(string $state, string $redirectUri): string
    {
        // The redirect URL itself is the one registered on the SmartAPI app, so it is not sent.
        return rtrim((string) ($this->config['login_url'] ?? 'https://smartapi.angelone.in/publisher-login'), '?').'?'.http_build_query([
            'api_key' => $this->config['api_key'],
            'state' => $state,
        ]);
    }

    public function completeLogin(array $callbackParameters, string $redirectUri): BrokerSession
    {
        $token = (string) ($callbackParameters['auth_token'] ?? '');
        if ($token === '') {
            throw new BrokerException('Angel One did not complete the login. Please try connecting again.');
        }

        $profile = $this->send(fn (): Response => $this->authorised($token)->get($this->apiUrl().'/rest/secure/angelbroking/user/v1/getProfile'));
        $this->assertOk($profile);
        $clientCode = (string) $profile->json('data.clientcode');
        if ($clientCode === '') {
            throw new BrokerException('Angel One did not return your account details.');
        }

        return new BrokerSession(
            accessToken: $token,
            brokerUserId: $clientCode,
            userName: $profile->json('data.name') ?: null,
            email: $profile->json('data.email') ?: null,
            expiresAt: $this->expiryOf($token),
        );
    }

    public function holdings(string $accessToken): array
    {
        $response = $this->send(fn (): Response => $this->authorised($accessToken)->get($this->apiUrl().'/rest/secure/angelbroking/portfolio/v1/getAllHolding'));
        $this->assertOk($response);

        $rows = [];
        foreach ((array) $response->json('data.holdings', []) as $holding) {
            // Symbols look like "TATASTEEL-EQ": ticker and series.
            $full = strtoupper((string) ($holding['tradingsymbol'] ?? ''));
            $dash = strrpos($full, '-');
            $series = $dash === false ? '' : substr($full, $dash + 1);
            if ($dash === false || ! in_array($series, self::SHARE_SERIES, true)) {
                continue;
            }

            $rows[] = new BrokerHolding(
                symbol: substr($full, 0, $dash),
                isin: $holding['isin'] ?? null,
                name: null,
                exchange: strtoupper((string) ($holding['exchange'] ?? 'NSE')),
                quantity: (float) ($holding['quantity'] ?? 0),
                averagePrice: (float) ($holding['averageprice'] ?? 0),
                lastPrice: (float) ($holding['ltp'] ?? 0),
            );
        }

        return $this->consolidate($rows);
    }

    public function revoke(string $accessToken): void
    {
        // The token is a short-lived session JWT; it lapses by itself.
    }

    protected function failureFor(Response $response): BrokerException
    {
        if (in_array((string) $response->json('errorcode'), self::SESSION_ERROR_CODES, true)) {
            return new BrokerAuthException('Angel One no longer accepts this login. Please connect again.');
        }

        return parent::failureFor($response);
    }

    /**
     * Angel One can report a failure inside an HTTP 200 body ({"status":false,"errorcode":"AG8002",...}).
     *
     * @throws BrokerException
     */
    private function assertOk(Response $response): void
    {
        if ($response->json('status') === false) {
            throw $this->failureFor($response);
        }
    }

    private function authorised(string $token): PendingRequest
    {
        $direct = str_starts_with($token, self::DIRECT_PREFIX);
        $key = $direct ? (string) ($this->config['direct']['api_key'] ?? '') : (string) $this->config['api_key'];

        return $this->headers($this->http()->withToken($direct ? substr($token, strlen(self::DIRECT_PREFIX)) : $token), $key);
    }

    private function headers(PendingRequest $request, string $apiKey): PendingRequest
    {
        return $request->withHeaders([
            'X-UserType' => 'USER',
            'X-SourceID' => 'WEB',
            'X-ClientLocalIP' => (string) ($this->config['client_local_ip'] ?? '127.0.0.1'),
            'X-ClientPublicIP' => (string) ($this->config['client_public_ip'] ?? '127.0.0.1'),
            'X-MACAddress' => (string) ($this->config['mac_address'] ?? '00:00:00:00:00:00'),
            'X-PrivateKey' => $apiKey,
        ]);
    }

    /**
     * The JWT's own expiry when readable, otherwise the end of the Indian trading day.
     */
    private function expiryOf(string $token): CarbonImmutable
    {
        $payload = explode('.', $token)[1] ?? '';
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), false), true);
        if (is_array($claims) && is_numeric($claims['exp'] ?? null)) {
            return CarbonImmutable::createFromTimestamp((int) $claims['exp'], config('app.timezone'));
        }

        return $this->nextExpiry(23, 59);
    }

    private function apiUrl(): string
    {
        return rtrim((string) ($this->config['api_url'] ?? 'https://apiconnect.angelone.in'), '/');
    }
}
