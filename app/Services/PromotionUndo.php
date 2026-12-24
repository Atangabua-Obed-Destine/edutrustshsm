<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\StudentSubject;
use App\Support\EnrolmentRemoval;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Undo one pupil's year-end decision (paxhitestbed round 4, A8): a promotion,
 * a repeat or a graduation recorded by mistake.
 *
 * The pupil goes back to "awaiting a decision" in the year they were in. The
 * place made for them in the next year goes, with its subjects and its fees,
 * but only while nothing has happened there (see EnrolmentRemoval) and no fee
 * is one the fee rules would refuse to remove (money received, receipts
 * issued, a payment plan). Otherwise it says what is in the way.
 */
class PromotionUndo
{
    public function __construct(
        private PromotionEligibilityService $eligibility,
        private FeeAdjustment $fees,
        private StudentExitService $exits,
    ) {}

    /** @return list<string> what is in the way, in words */
    public function blockers(StudentEnrollment $enrollment): array
    {
        $decision = $this->decision($enrollment);
        if ($decision === null) {
            return [__('There is no year-end decision to undo for this pupil.')];
        }
        if ($decision === 'graduated') {
            return [];
        }

        // Undone, a pupil who has gone would be awaiting a decision for ever.
        if ($enrollment->student?->hasLeft()) {
            return [__('This pupil has left the school since. Bring them back first, then undo the decision.')];
        }

        $placed = $this->placedNextYear($enrollment);
        $ids = $placed->pluck('id');
        $next = $placed->first()?->academicSession?->name ?? __('next year');
        $blockers = [];
        // Deleting the place deletes everything recorded on it, so anything
        // but its subjects and its untouched fees stops the undo.
        if ($found = EnrolmentRemoval::found($ids)) {
            $blockers[] = __('Already recorded for this pupil in :year: :list.', ['year' => $next, 'list' => implode(', ', $found)]);
        }
        foreach (StudentFee::with('feeCategory')->whereIn('student_enrollment_id', $ids)->get() as $fee) {
            foreach ($this->fees->removalBlockers($fee) as $why) {
                $blockers[] = ($fee->feeCategory?->name ?? __('Fee')).' ('.$next.'): '.$why;
            }
        }

        return $blockers;
    }

    public function undo(StudentEnrollment $enrollment, string $reason): string
    {
        if ($blockers = $this->blockers($enrollment)) {
            throw new RuntimeException(implode(' ', $blockers));
        }
        $decision = $this->decision($enrollment);

        DB::transaction(function () use ($enrollment, $reason, $decision) {
            if ($decision === 'graduated') {
                $this->exits->clearExit($enrollment->student);
            } else {
                $placed = $this->placedNextYear($enrollment);
                foreach (StudentFee::whereIn('student_enrollment_id', $placed->pluck('id'))->get() as $fee) {
                    $this->fees->remove($fee, __('Year-end decision undone: :reason', ['reason' => $reason]));
                }
                StudentSubject::whereIn('student_enrollment_id', $placed->pluck('id'))->delete();
                $placed->each->delete();
            }
            $old = $enrollment->status;
            $enrollment->update(['status' => 'active']);
            AuditLog::log('year_decision_undone', StudentEnrollment::class, $enrollment->id, ['status' => $old, 'decision' => $decision], ['status' => 'active', 'reason' => $reason]);
        });

        return $decision;
    }

    /** promoted | repeated | graduated, or null when nothing was decided. */
    public function decision(StudentEnrollment $enrollment): ?string
    {
        // Only the year's last enrolment carries the decision: an earlier
        // term's is "completed" too, and must not be reopened in its place.
        return StudentEnrollment::whereKey($enrollment->id)->latestOfYear()->exists() ? $this->decisionOn($enrollment) : null;
    }

    /** The same, for an enrolment already known to be the last of its year. */
    public function decisionOn(StudentEnrollment $enrollment): ?string
    {
        if (in_array($enrollment->status, ['promoted', 'repeated'], true)) {
            return $enrollment->status;
        }
        // Graduating completes the enrolment and records the exit.
        if ($enrollment->status === 'completed' && $enrollment->student?->status === StudentExitService::GRADUATED) {
            return 'graduated';
        }

        return null;
    }

    /** The places promotion made for this pupil in the following year. */
    private function placedNextYear(StudentEnrollment $enrollment)
    {
        $next = $enrollment->academicSession ? $this->eligibility->nextSession($enrollment->academicSession) : null;

        return $next
            ? StudentEnrollment::with('academicSession')->where('student_id', $enrollment->student_id)->where('academic_session_id', $next->id)->get()
            : collect();
    }
}
