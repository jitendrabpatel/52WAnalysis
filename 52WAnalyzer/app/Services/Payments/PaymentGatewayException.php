<?php

namespace App\Services\Payments;

use RuntimeException;

/**
 * A gateway call failed. $authFailed is true when the gateway rejected the keys.
 */
class PaymentGatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $authFailed = false)
    {
        parent::__construct($message);
    }
}
