<?php

namespace App\Services\Brokers;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Fyers API v3: OAuth 2.0 authorization-code flow. The client signs in on
 * Fyers' own site; we exchange the returned auth_code (proved with a SHA-256
 * of "app_id:app_secret") for an access token that expires at 6:30 AM.
 *
 * Endpoint hosts and the holdings/profile paths follow Fyers' official SDK:
 * the documentation pages name the calls but not their URLs, so they can be
 * overridden with FYERS_API_URL if Fyers moves them.
 *
 * @see https://fyers.in/api-docs/v3/api/authentication/individual-app/
 * @see https://fyers.in/api-docs/v3/api/account/holdings/
 */
class FyersProvider extends AbstractBrokerProvider
{
    /** Error codes Fyers documents for a missing, invalid or expired token. */
    private const TOKEN_ERROR_CODES = [-8, -15, -16, -17];

    /** Symbol suffixes that mark ordinary company shares (not mutual funds or bonds). */
    private const SHARE_SERIES = ['EQ', 'BE', 'BZ', 'SM', 'ST'];

    public function key(): string
    {
        return 'fyers';
    }

    public function isConfigured(): bool
    {
        return filled($this->config['app_id'] ?? null) && filled($this->config['app_secret'] ?? null);
    }

    public function authorizationUrl(string $state, string $redirectUri): string
    {
        return $this->apiUrl().'/generate-authcode?'.http_build_query([
            'client_id' => $this->config['app_id'],
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'state' => $state,
        ]);
    }

    public function completeLogin(array $callbackParameters, string $redirectUri): BrokerSession
    {
        $authCode = (string) ($callbackParameters['auth_code'] ?? '');
        if ($authCode === '' || ($callbackParameters['s'] ?? 'ok') === 'error') {
            throw new BrokerException('Fyers did not complete the login. Please try connecting again.');
        }

        $appId = (string) $this->config['app_id'];
        $response = $this->send(fn (): Response => $this->http()->post($this->apiUrl().'/validate-authcode', [
            'grant_type' => 'authorization_code',
            'appIdHash' => hash('sha256', $appId.':'.$this->config['app_secret']),
            'code' => $authCode,
        ]));

        if ($response->json('s') !== 'ok' || blank($response->json('access_token'))) {
            throw new BrokerException('Fyers rejected the login. Please try connecting again.');
        }
        $token = (string) $response->json('access_token');

        $profile = $this->send(fn (): Response => $this->authorised($token)->get($this->apiUrl().'/profile'));
        $this->assertOk($profile);
        $fyId = (string) $profile->json('data.fy_id');
        if ($fyId === '') {
            throw new BrokerException('Fyers did not return your account details.');
        }

        return new BrokerSession(
            accessToken: $token,
            brokerUserId: $fyId,
            userName: $profile->json('data.name') ?: $profile->json('data.display_name'),
            email: null,
            expiresAt: $this->nextExpiry(6, 30),
        );
    }

    public function holdings(string $accessToken): array
    {
        $response = $this->send(fn (): Response => $this->authorised($accessToken)->get($this->apiUrl().'/holdings'));
        $this->assertOk($response);

        $rows = [];
        foreach ((array) $response->json('holdings', []) as $holding) {
            // Symbols look like "NSE:IDEA-EQ": exchange, ticker and series.
            $full = (string) ($holding['symbol'] ?? '');
            if (! str_contains($full, ':')) {
                continue;
            }
            [$exchange, $instrument] = explode(':', $full, 2);
            $series = str_contains($instrument, '-') ? strtoupper(substr($instrument, strrpos($instrument, '-') + 1)) : '';
            if (! in_array($series, self::SHARE_SERIES, true)) {
                continue;
            }

            // remainingQuantity is already net of anything sold today; shares still in
            // T+1 settlement appear here once delivered.
            $rows[] = new BrokerHolding(
                symbol: strtoupper(substr($instrument, 0, (int) strrpos($instrument, '-'))),
                isin: $holding['isin'] ?? null,
                name: null,
                exchange: strtoupper($exchange),
                quantity: (float) ($holding['remainingQuantity'] ?? $holding['quantity'] ?? 0),
                averagePrice: (float) ($holding['costPrice'] ?? 0),
                lastPrice: (float) ($holding['ltp'] ?? 0),
            );
        }

        return $this->consolidate($rows);
    }

    public function revoke(string $accessToken): void
    {
        // Fyers documents no logout call; the token expires at 6:30 AM by itself.
    }

    protected function failureFor(Response $response): BrokerException
    {
        if (in_array((int) $response->json('code'), self::TOKEN_ERROR_CODES, true)) {
            return new BrokerAuthException('Fyers no longer accepts this login. Please connect again.');
        }
        if ((int) $response->json('code') === -429 || $response->status() === 429) {
            return new BrokerException('Fyers is rate limiting requests. Please wait a minute and try again.');
        }

        return parent::failureFor($response);
    }

    /**
     * Fyers can report a failure inside an HTTP 200 body ({"s":"error","code":-15,...}).
     *
     * @throws BrokerException
     */
    private function assertOk(Response $response): void
    {
        if ($response->json('s') === 'error') {
            throw $this->failureFor($response);
        }
    }

    private function authorised(string $accessToken): PendingRequest
    {
        return $this->http()->withHeaders(['Authorization' => $this->config['app_id'].':'.$accessToken]);
    }

    private function apiUrl(): string
    {
        return rtrim((string) ($this->config['api_url'] ?? 'https://api-t1.fyers.in/api/v3'), '/');
    }
}
