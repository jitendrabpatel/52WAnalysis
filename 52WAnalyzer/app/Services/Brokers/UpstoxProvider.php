<?php

namespace App\Services\Brokers;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Upstox API v2: standard OAuth 2.0 authorization-code flow. The access token
 * is valid until 3:30 AM the next day.
 *
 * @see https://upstox.com/developer/api-documentation/authentication/
 * @see https://upstox.com/developer/api-documentation/get-holdings/
 */
class UpstoxProvider extends AbstractBrokerProvider
{
    private const API_URL = 'https://api.upstox.com/v2';

    public function key(): string
    {
        return 'upstox';
    }

    public function isConfigured(): bool
    {
        return filled($this->config['client_id'] ?? null) && filled($this->config['client_secret'] ?? null);
    }

    public function authorizationUrl(string $state, string $redirectUri): string
    {
        return self::API_URL.'/login/authorization/dialog?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->config['client_id'],
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ]);
    }

    public function completeLogin(array $callbackParameters, string $redirectUri): BrokerSession
    {
        $code = (string) ($callbackParameters['code'] ?? '');
        if ($code === '') {
            throw new BrokerException('Upstox did not complete the login. Please try connecting again.');
        }

        $response = $this->send(fn (): Response => $this->http()
            ->asForm()
            ->post(self::API_URL.'/login/authorization/token', [
                'code' => $code,
                'client_id' => $this->config['client_id'],
                'client_secret' => $this->config['client_secret'],
                'redirect_uri' => $redirectUri,
                'grant_type' => 'authorization_code',
            ]));

        if (blank($response->json('access_token')) || blank($response->json('user_id'))) {
            throw new BrokerException('Upstox returned an unexpected login response.');
        }

        return new BrokerSession(
            accessToken: (string) $response->json('access_token'),
            brokerUserId: (string) $response->json('user_id'),
            userName: $response->json('user_name'),
            email: $response->json('email'),
            expiresAt: $this->nextExpiry(3, 30),
        );
    }

    public function holdings(string $accessToken): array
    {
        $response = $this->send(fn (): Response => $this->authorised($accessToken)->get(self::API_URL.'/portfolio/long-term-holdings'));

        $rows = [];
        foreach ((array) $response->json('data', []) as $holding) {
            $symbol = strtoupper((string) ($holding['trading_symbol'] ?? $holding['tradingsymbol'] ?? ''));
            if ($symbol === '') {
                continue;
            }

            $rows[] = new BrokerHolding(
                symbol: $symbol,
                isin: $holding['isin'] ?? null,
                name: $holding['company_name'] ?? null,
                exchange: strtoupper((string) ($holding['exchange'] ?? 'NSE')),
                quantity: (float) ($holding['quantity'] ?? 0) + (float) ($holding['t1_quantity'] ?? 0),
                averagePrice: (float) ($holding['average_price'] ?? 0),
                lastPrice: (float) ($holding['last_price'] ?? 0),
            );
        }

        return $this->consolidate($rows);
    }

    public function revoke(string $accessToken): void
    {
        try {
            $this->authorised($accessToken)->delete(self::API_URL.'/logout');
        } catch (\Throwable) {
            // Best effort: the token also dies by itself at 3:30 AM.
        }
    }

    protected function failureFor(Response $response): BrokerException
    {
        // UDAPI100050: "Invalid token used to access API".
        if (str_contains($response->body(), 'UDAPI100050')) {
            return new BrokerAuthException('Upstox no longer accepts this login. Please connect again.');
        }

        return parent::failureFor($response);
    }

    private function authorised(string $accessToken): PendingRequest
    {
        return $this->http()->withToken($accessToken);
    }
}
