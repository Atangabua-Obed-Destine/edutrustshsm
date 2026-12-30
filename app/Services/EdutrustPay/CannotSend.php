<?php

namespace App\Services\EdutrustPay;

/**
 * A month that will not be prepared, for a reason known in advance, as opposed
 * to something that broke. The reason is one of RunLog's codes, which has the
 * words the settings page and the console show for it.
 */
class CannotSend extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
