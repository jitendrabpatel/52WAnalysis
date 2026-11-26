<?php

namespace App\Services\Brokers;

use App\Exceptions\BrokerException;

/**
 * A broker that also allows the platform owner to sign in to their OWN account
 * with credentials kept in .env (client code, PIN and a TOTP secret), without
 * the redirect login. Offered to administrators only.
 */
interface DirectLoginProvider
{
    /**
     * Whether every credential needed for the direct login is set.
     */
    public function supportsDirectLogin(): bool;

    /**
     * @throws BrokerException
     */
    public function directLogin(): BrokerSession;
}
