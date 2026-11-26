<?php

namespace App\Services\Brokers;

use Carbon\CarbonInterface;

/**
 * The result of a completed broker login.
 */
final class BrokerSession
{
    public function __construct(
        public readonly string $accessToken,
        public readonly string $brokerUserId,
        public readonly ?string $userName,
        public readonly ?string $email,
        public readonly ?CarbonInterface $expiresAt,
    ) {}
}
