<?php

namespace App\Services\Billing;

use RuntimeException;

/**
 * A checkout could not be started or confirmed. $status is the HTTP status to answer with.
 */
class BillingException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
