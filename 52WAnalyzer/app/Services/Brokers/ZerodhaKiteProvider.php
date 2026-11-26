<?php

namespace App\Services\Brokers;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Zerodha Kite Connect v3. The user logs in on kite.zerodha.com; we exchange
 * the returned one-time request_token (signed with our API secret) for an
 * access token that expires at 6 AM the next day.
 *
 * @see https://kite.trade/docs/connect/v3/user/
 * @see https://kite.trade/docs/connect/v3/portfolio/
 */
class ZerodhaKiteProvider extends AbstractBrokerProvider
{
    private const LOGIN_URL = 'https://kite.zerodha.com/connect/login';

    private const API_URL = 'https://api.kite.trade';

    public function key(): string
    {
        return 'zerodha';
    }

    public function isConfigured(): bool
    {
        return filled($this->config['api_key'] ?? null) && filled($this->config['api_secret'] ?? null);
    }

    public function authorizationUrl(string $state, string $redirectUri): string
    {
        // Kite uses the redirect URL registered in its console; redirect_params
        // are handed back to it, which is how our anti-forgery state returns.
        return self::LOGIN_URL.'?'.http_build_query([
            'v' => 3,
            'api_key' => $this->config['api_key'],
            'redirect_params' => 'state='.$state,
        ]);
    }

    public function completeLogin(array $callbackParameters, string $redirectUri): BrokerSession
    {
        $requestToken = (string) ($callbackParameters['request_token'] ?? '');
        if ($requestToken === '' || ($callbackParameters['status'] ?? 'success') === 'error') {
            throw new BrokerException('Zerodha did not complete the login. Please try connecting again.');
        }

        $apiKey = (string) $this->config['api_key'];
        $response = $this->send(fn (): Response => $this->http()
            ->withHeaders(['X-Kite-Version' => '3'])
            ->asForm()
            ->post(self::API_URL.'/session/token', [
                'api_key' => $apiKey,
                'request_token' => $requestToken,
                'checksum' => hash('sha256', $apiKey.$requestToken.$this->config['api_secret']),
            ]));

        $data = $response->json('data');
        if (! is_array($data) || blank($data['access_token'] ?? null) || blank($data['user_id'] ?? null)) {
            throw new BrokerException('Zerodha returned an unexpected login response.');
        }

        return new BrokerSession(
            accessToken: (string) $data['access_token'],
            brokerUserId: (string) $data['user_id'],
            userName: $data['user_name'] ?? null,
            email: $data['email'] ?? null,
            expiresAt: $this->nextExpiry(6, 0),
        );
    }

    public function holdings(string $accessToken): array
    {
        $response = $this->send(fn (): Response => $this->authorised($accessToken)->get(self::API_URL.'/portfolio/holdings'));

        $rows = [];
        foreach ((array) $response->json('data', []) as $holding) {
            // Delivered (T+2), T+1 and pledged (collateral) shares are all still owned.
            $quantity = (float) ($holding['quantity'] ?? 0)
                + (float) ($holding['t1_quantity'] ?? 0)
                + (float) ($holding['collateral_quantity'] ?? 0);

            $rows[] = new BrokerHolding(
                symbol: strtoupper((string) ($holding['tradingsymbol'] ?? '')),
                isin: $holding['isin'] ?? null,
                name: null,
                exchange: strtoupper((string) ($holding['exchange'] ?? 'NSE')),
                quantity: $quantity,
                averagePrice: (float) ($holding['average_price'] ?? 0),
                lastPrice: (float) ($holding['last_price'] ?? 0),
            );
        }

        return $this->consolidate(array_values(array_filter($rows, static fn (BrokerHolding $row): bool => $row->symbol !== '')));
    }

    public function revoke(string $accessToken): void
    {
        try {
            $this->http()
                ->withHeaders(['X-Kite-Version' => '3'])
                ->delete(self::API_URL.'/session/token?'.http_build_query([
                    'api_key' => $this->config['api_key'],
                    'access_token' => $accessToken,
                ]));
        } catch (\Throwable) {
            // Best effort: the token also dies by itself at 6 AM.
        }
    }

    protected function failureFor(Response $response): BrokerException
    {
        // Kite reports expired or invalidated sessions as a TokenException (HTTP 403).
        if ($response->json('error_type') === 'TokenException') {
            return new BrokerAuthException('Zerodha no longer accepts this login. Please connect again.');
        }

        return parent::failureFor($response);
    }

    private function authorised(string $accessToken): PendingRequest
    {
        return $this->http()->withHeaders([
            'X-Kite-Version' => '3',
            'Authorization' => 'token '.$this->config['api_key'].':'.$accessToken,
        ]);
    }
}
