<?php

namespace App\Services;

use RuntimeException;

/**
 * Control-flow signal inside TransactionAutoMapService::remap(): the new
 * posting could not be written, so the reversal sharing its database
 * transaction is rolled back too. Never escapes remap().
 */
class RemapCouldNotRepost extends RuntimeException
{
}
