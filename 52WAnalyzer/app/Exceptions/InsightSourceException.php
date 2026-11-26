<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A data source for the 360 analyser could not be read. Messages are safe to show users.
 */
class InsightSourceException extends RuntimeException {}
