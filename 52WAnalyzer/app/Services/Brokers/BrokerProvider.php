<?php

namespace App\Services\Brokers;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;

/**
 * What a broker integration must offer. Adding a broker means implementing
 * this interface and listing the class in config/brokers.php.
 */
interface BrokerProvider
{
    public function key(): string;

    public function label(): string;

    /**
     * Whether the platform's API credentials for this broker are set.
     */
    public function isConfigured(): bool;

    /**
     * Whether the broker hands our anti-forgery "state" value back on the
     * callback. Brokers that do not (Dhan) rely on the pending-login check alone.
     */
    public function usesStateParameter(): bool;

    /**
     * The broker's own login page. $state must come back unchanged on the callback.
     */
    public function authorizationUrl(string $state, string $redirectUri): string;

    /**
     * Exchange the callback parameters (the one-time code the broker returned)
     * for an access token.
     *
     * @param  array<string, mixed>  $callbackParameters
     *
     * @throws BrokerException
     */
    public function completeLogin(array $callbackParameters, string $redirectUri): BrokerSession;

    /**
     * Current long-term holdings, one entry per instrument.
     *
     * @return list<BrokerHolding>
     *
     * @throws BrokerAuthException when the token is no longer valid
     * @throws BrokerException on any other failure
     */
    public function holdings(string $accessToken): array;

    /**
     * Invalidate the token at the broker. Best effort: failures are ignored by callers.
     */
    public function revoke(string $accessToken): void;
}
