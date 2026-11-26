<?php

namespace App\Exceptions;

/**
 * The broker rejected the token (expired, revoked or logged out elsewhere);
 * the user must log in to the broker again.
 */
class BrokerAuthException extends BrokerException {}
