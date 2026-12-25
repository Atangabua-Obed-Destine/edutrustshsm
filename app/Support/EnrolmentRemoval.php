<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * What stands in the way of deleting an enrolment.
 *
 * The database deletes everything that hangs on an enrolment with it, money
 * included: receipts, credit, a parent's proof of payment, discounts, marks.
 * Whoever deletes one asks here first (round 4, review of A8). A test reads
 * the foreign keys and fails when a new table is on neither list.
 */
class EnrolmentRemoval
{
    /**
     * Goes with the enrolment: its subjects are made again from the class.
     * Fees are the caller's to answer for; each has rules of its own. A
     * discount only asked for changed nothing (one that was given is below).
     */
    public const MAY_GO_WITH_IT = ['student_subjects', 'student_fees', 'fee_discount_requests'];

    /** @return array<string, string> table => what is there, in words */
    public static function labels(): array
    {
        return [
            'payments' => __('receipts'),
            'student_credits' => __('credit held for the family'),
            'parent_payment_submissions' => __('proof of payment sent by a parent'),
            'fee_discounts' => __('discounts'),
            'marks' => __('marks'),
            'term_results' => __('report cards'),
            'nursery_assessments' => __('nursery ratings'),
            'attendances' => __('attendance'),
            'gce_candidates' => __('a GCE registration'),
        ];
    }

    /**
     * @param  iterable<int>  $enrollmentIds
     * @return list<string> what is recorded on these enrolments, in words
     */
    public static function found(iterable $enrollmentIds): array
    {
        $ids = collect($enrollmentIds)->all();
        $found = [];
        foreach (self::labels() as $table => $label) {
            if ($ids !== [] && DB::table($table)->whereIn('student_enrollment_id', $ids)->exists()) {
                $found[] = $label;
            }
        }

        return $found;
    }
}
