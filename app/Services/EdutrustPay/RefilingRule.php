<?php

namespace App\Services\EdutrustPay;

use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Fingerprint;

/**
 * Whether a report already delivered has to be sent again.
 *
 * Every month already sent is built again each night, so this has to be strict
 * both ways: a payment dated back into March must go, and a teacher engaged
 * today must not send twenty old months again.
 *
 *   - The month's own content changed (its books, its payrolls, what was
 *     collected, its status): always. This is the contract's Fingerprint.
 *   - Anything else in it changed, while the month is still settling: yes, so
 *     the console shows today's position.
 *   - It was written while the month was still running, and the month is over:
 *     yes, once. What was owed, and for how long, was as at that day; and the
 *     console takes no later change of a month for a change of an old month
 *     until it holds one written after the month had ended.
 *   - Anything else in it changed, once the month is filed final or long over:
 *     no. A discount granted today is written onto the fee whatever month it
 *     was billed in, and the staff list is today's list.
 *
 * One exception, once per month: when this system works its figures out
 * differently from the day the month was sent (PeriodReportBuilder::RULES), the
 * sums of money are compared as well.
 */
final class RefilingRule
{
    /** Say how or when the report was written, never what it says. */
    private const NOT_CONTENT = ['generated_at', 'sequence', 'contract_version', 'capabilities'];

    /**
     * @param  string  $sentJson  the report as it was delivered
     * @param  array<string, mixed>  $now  the report as it comes out today
     * @param  ?int  $builtWith  the rules it was worked out with, null before they were recorded
     */
    public static function applies(string $sentJson, array $now, ?int $builtWith): bool
    {
        $sent = Canonical::decode($sentJson);
        $now = Canonical::decode(Canonical::encode($now));

        if (self::ranOut($sent) || Fingerprint::of($sent) !== Fingerprint::of($now)) {
            return true;
        }

        $settled = ($sent['status'] ?? null) === 'final' || PeriodReportBuilder::isLongOver((string) $now['period']);

        if ($settled && $builtWith >= PeriodReportBuilder::RULES) {
            return false;
        }

        return self::content($sent, $settled) !== self::content($now, $settled);
    }

    /** Was this written before its month had ended, and has the month ended since? */
    private static function ranOut(array $sent): bool
    {
        if (empty($sent['generated_at']) || empty($sent['period'])) {
            return false;
        }

        // The day here or on the console's clock (UTC), whichever is the
        // earlier: a month is over only when it is over for both.
        $day = fn (Carbon $at) => min($at->copy()->setTimezone(config('app.timezone'))->toDateString(), $at->copy()->utc()->toDateString());
        $last = Carbon::createFromFormat('!Y-m', $sent['period'])->endOfMonth()->toDateString();

        return $day(Carbon::parse($sent['generated_at'])) <= $last && $day(Carbon::now()) > $last;
    }

    /** @param  array<string, mixed>  $report */
    private static function content(array $report, bool $settled): string
    {
        foreach (self::NOT_CONTENT as $key) {
            unset($report[$key]);
        }

        // How many times somebody touched the books moves with every correction.
        unset($report['integrity']['audit_events']);

        if ($settled) {
            unset(
                $report['operational']['staff'],
                $report['operational']['students'],
                $report['operational']['fees_charged'],
                $report['financial']['group_names'],
            );
        }

        return Canonical::encode($report);
    }
}
