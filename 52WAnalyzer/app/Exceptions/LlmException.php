<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The language model could not be used. Messages are safe to show to users.
 * A fatal failure (bad key, persistent rate limit, unreachable) means no
 * further requests are worth trying in this run; a non-fatal one affects
 * only the request that failed.
 */
class LlmException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $fatal = false)
    {
        parent::__construct($message);
    }
}
