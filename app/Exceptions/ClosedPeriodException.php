<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Something would be posted into a closed month or year. Every screen that
 * posts money answers it in words, with nothing half-saved, instead of the
 * server-error page (paxhitestbed round 4, U10; rendered in bootstrap/app.php).
 */
class ClosedPeriodException extends RuntimeException
{
}
