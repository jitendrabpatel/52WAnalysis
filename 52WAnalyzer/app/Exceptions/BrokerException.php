<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A broker call failed. Messages are safe to show users: they never contain
 * tokens, secrets or raw broker responses.
 */
class BrokerException extends RuntimeException {}
