<?php

namespace App\Services\Brokers;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * DhanHQ partner flow. Dhan issues a partner id and secret to approved
 * platforms; the client then signs in on auth.dhan.co (PIN and OTP are typed
 * there, never here) and Dhan redirects back with a one-time tokenId that we
 * trade for the client's access token.
 *
 * Dhan's individual "API key" flow is not used: it requires every client to
 * create their own developer app, which is not workable for a platform.
 *
 * Dhan does not send a "state" value back, so this provider relies on the
 * pending-login check only (see usesStateParameter()).
 *
 * @see https://dhanhq.co/docs/v2/authentication/
 * @see https://dhanhq.co/docs/v2/portfolio/
 */
class DhanProvider extends AbstractBrokerProvider
{
    private const AUTH_URL = 'https://auth.dhan.co';

    private const API_URL = 'https://api.dhan.co/v2';

    public function key(): string
    {
        return 'dhan';
    }

    public function isConfigured(): bool
    {
        return filled($this->config['partner_id'] ?? null) && filled($this->config['partner_secret'] ?? null);
    }

    public function usesStateParameter(): bool
    {
        return false;
    }

    /**
     * Dhan needs a fresh "consent" created server-side for every login attempt.
     *
     * @throws BrokerException
     */
    public function authorizationUrl(string $state, string $redirectUri): string
    {
        $response = $this->send(fn (): Response => $this->http()->withHeaders($this->partnerHeaders())->post(self::AUTH_URL.'/partner/generate-consent'));

        $consentId = (string) $response->json('consentId');
        if ($consentId === '') {
            throw new BrokerException('Dhan could not start the login. Please try again.');
        }

        return self::AUTH_URL.'/consent-login?'.http_build_query(['consentId' => $consentId]);
    }

    public function completeLogin(array $callbackParameters, string $redirectUri): BrokerSession
    {
        $tokenId = (string) ($callbackParameters['tokenId'] ?? '');
        if ($tokenId === '') {
            throw new BrokerException('Dhan did not complete the login. Please try connecting again.');
        }

        $response = $this->send(fn (): Response => $this->http()
            ->withHeaders($this->partnerHeaders())
            ->get(self::AUTH_URL.'/partner/consume-consent', ['tokenId' => $tokenId]));

        if (blank($response->json('accessToken')) || blank($response->json('dhanClientId'))) {
            throw new BrokerException('Dhan returned an unexpected login response.');
        }

        return new BrokerSession(
            accessToken: (string) $response->json('accessToken'),
            brokerUserId: (string) $response->json('dhanClientId'),
            userName: $response->json('dhanClientName'),
            email: null,
            expiresAt: $this->expiry((string) $response->json('expiryTime')),
        );
    }

    public function holdings(string $accessToken): array
    {
        $response = $this->send(fn (): Response => $this->http()->withHeaders(['access-token' => $accessToken])->get(self::API_URL.'/holdings'));

        $rows = [];
        foreach ((array) $response->json() as $holding) {
            if (! is_array($holding)) {
                continue;
            }
            $symbol = strtoupper((string) ($holding['tradingSymbol'] ?? ''));
            if ($symbol === '') {
                continue;
            }

            // Dhan reports exchange "ALL" for holdings, which live on the NSE/BSE cash market.
            $exchange = strtoupper((string) ($holding['exchange'] ?? 'NSE'));
            $rows[] = new BrokerHolding(
                symbol: $symbol,
                isin: $holding['isin'] ?? null,
                name: null,
                exchange: $exchange === 'ALL' ? 'NSE' : $exchange,
                quantity: (float) ($holding['totalQty'] ?? 0),
                averagePrice: (float) ($holding['avgCostPrice'] ?? 0),
                // The holdings call carries no market price; ours come from the daily archive.
                lastPrice: 0.0,
            );
        }

        return $this->consolidate($rows);
    }

    public function revoke(string $accessToken): void
    {
        // Dhan documents no logout call; the token expires on its own (expiryTime).
    }

    protected function failureFor(Response $response): BrokerException
    {
        $code = (string) $response->json('errorCode');
        if ($code === 'DH-901' || in_array($code, ['807', '808', '809'], true)) {
            return new BrokerAuthException('Dhan no longer accepts this login. Please connect again.');
        }
        if ($code === 'DH-904' || $code === '805') {
            return new BrokerException('Dhan is rate limiting requests. Please wait a minute and try again.');
        }

        return parent::failureFor($response);
    }

    /**
     * @return array<string, string>
     */
    private function partnerHeaders(): array
    {
        return ['partner_id' => (string) $this->config['partner_id'], 'partner_secret' => (string) $this->config['partner_secret']];
    }

    /**
     * Dhan's expiryTime is an ISO timestamp in Indian time; fall back to 24 hours.
     */
    private function expiry(string $value): CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value, 'Asia/Kolkata')->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return CarbonImmutable::now()->addHours(24);
        }
    }
}
