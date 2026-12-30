<?php

namespace App\Services\EdutrustPay;

use Carbon\Carbon;
use EdutrustPay\Contract\Capability;

/**
 * The parts a school's monthly report can have, and what each is called.
 *
 * Whether a part goes, and why not when it does not, is decided from the data
 * by PeriodReportBuilder::part(). The contract has other parts (patients,
 * pharmacy, indicators) that only a health facility sends; they are not listed
 * here, or every school would read that it does not send its patients.
 */
final class ReportParts
{
    public const ALL = [
        Capability::LEDGER,
        Capability::PAYROLL,
        Capability::PAYABLES,
        Capability::BANK_RECON,
        Capability::INTEGRITY,
        Capability::BUDGET,
        Capability::ENROLMENT,
        Capability::RECEIVABLES,
        Capability::FEES,
        Capability::FEES_CHARGED,
        Capability::STUDENTS,
        Capability::STAFF,
    ];

    /** @return array<int, string> the parts this system may send, from the configuration */
    public static function allowed(): array
    {
        return array_diff((array) config('edutrustpay.capabilities', []), [Capability::BUDGET]);
    }

    public static function label(string $part): string
    {
        return match ($part) {
            Capability::LEDGER => __('Income, spending and cash, from the books'),
            Capability::PAYROLL => __('Staff pay, and tax and social insurance still to pay over'),
            Capability::PAYABLES => __('What is owed to suppliers'),
            Capability::BANK_RECON => __('Bank statement checked against the books'),
            Capability::INTEGRITY => __('Checks on the books: entries reversed or added late'),
            Capability::BUDGET => __('Budget'),
            Capability::ENROLMENT => __('Fees billed and collected so far, and the share paid in cash'),
            Capability::RECEIVABLES => __('What pupils still owe, by age'),
            Capability::FEES => __('Fee position for the school year'),
            Capability::FEES_CHARGED => __('What each class is charged'),
            Capability::STUDENTS => __('Pupils in each class'),
            Capability::STAFF => __('Staff list: name, department and post, never pay'),
            default => say_code($part, ''),
        };
    }

    /**
     * What goes for a branch, in words, for the settings page: judged on the
     * last month that ended, and on this month when a part has only just begun.
     *
     * @return array{month: string, parts: list<array{part: string, label: string, sent: bool, why: ?string}>}
     */
    public static function forPage(int $branchId): array
    {
        $builder = app(PeriodReportBuilder::class);
        $last = Carbon::now()->startOfMonth()->subMonth();
        $rows = [];

        foreach (self::ALL as $part) {
            $state = rescue(fn () => $builder->part($branchId, $last->format('Y-m'), $part),
                ['add' => null, 'why' => __('This part could not be worked out. The reason is in the log of this system.')]);

            if (! $state['add'] && $part !== Capability::BUDGET && rescue(fn () => $builder->part($branchId, Carbon::now()->format('Y-m'), $part)['add'])) {
                $state = ['add' => true, 'why' => __('From :month on. :why', ['month' => Carbon::now()->translatedFormat('F Y'), 'why' => $state['why']])];
            }

            $rows[] = ['part' => $part, 'label' => self::label($part), 'sent' => (bool) $state['add'], 'why' => $state['why']];
        }

        return ['month' => $last->translatedFormat('F Y'), 'parts' => $rows];
    }
}
