<?php

namespace App\Support;

/**
 * Whether e-mail leaves this computer at all (round 4, P7). Until a mail
 * server is set, Laravel writes every message to a log file and reports
 * success, and the school was told "Invitation sent".
 */
class SchoolMail
{
    /** Why nothing would leave, in words, or null when a mail server is set. */
    public static function problem(): ?string
    {
        return in_array(config('mail.default'), [null, '', 'log'], true)
            ? __('This computer does not send e-mail: no mail server is set (README, Email).')
            : null;
    }
}
