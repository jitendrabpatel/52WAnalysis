<?php

namespace App\Services\Brokers;

/**
 * One instrument held at a broker, normalised across brokers.
 */
final class BrokerHolding
{
    public function __construct(
        public readonly string $symbol,
        public readonly ?string $isin,
        public readonly ?string $name,
        public readonly string $exchange,
        public readonly float $quantity,
        public readonly float $averagePrice,
        public readonly float $lastPrice,
    ) {}
}
