<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The user already tracks as many stocks as their plan allows. The message is
 * safe to show: it names the limit and the plan that raises it.
 */
class TrackingLimitReachedException extends RuntimeException {}
