<?php

namespace App\Services\EdutrustPay;

use Closure;
use Illuminate\Support\Facades\App;

/**
 * The one language in which this school writes to its body.
 *
 * Headings and descriptions of the daybook are in the language of whoever runs
 * the job. The nightly run and a French bursar pressing "Send reports now" put
 * different words on the same lines, so every month looked changed and went
 * again each time the two took turns.
 */
final class ReportingLanguage
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function use(Closure $work): mixed
    {
        $before = App::getLocale();
        App::setLocale((string) config('edutrustpay.locale', 'en'));

        try {
            return $work();
        } finally {
            App::setLocale($before);
        }
    }
}
