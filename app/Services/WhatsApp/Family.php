<?php

namespace App\Services\WhatsApp;

use App\Models\AcademicSession;
use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\Student;
use App\Models\StudentCredit;
use App\Models\StudentFee;
use App\Models\WhatsAppConsent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who in a family the school writes to about a child, and what that child
 * still owes.
 *
 * One person a family: the main contact when they agreed, else another parent
 * of the child who did. Only those entitled to see the child, as in the parent
 * portal: a father the school was told to keep out is not told by WhatsApp.
 */
class Family
{
    /** Pupils of the school: a suspended child's fees are still owed. */
    public const HERE = ['active', 'suspended'];

    /** @return Collection<int, Guardian> the parents who may know about this child, the main contact first */
    public function parents(Student $student): Collection
    {
        $linked = $student->guardians()->orderByPivot('is_primary', 'desc')->orderBy('guardians.id')->get();

        // Records from before parents were linked have only the main contact.
        return $linked->isEmpty()
            ? collect([$student->guardian])->filter()->values()
            : $linked->filter(fn (Guardian $parent) => (bool) $parent->pivot->can_access_portal)->values();
    }

    /** The one the school writes to about this child, or null when nobody agreed. */
    public function recipient(Student $student): ?Guardian
    {
        return $this->parents($student)->first(function (Guardian $parent) {
            $answer = WhatsAppConsent::of($parent);

            return $answer?->agreed && $answer->number;
        });
    }

    /** May this parent know about this child? */
    public function mayKnow(Guardian $guardian, Student $student): bool
    {
        return $this->parents($student)->contains('id', $guardian->id);
    }

    /** @return Collection<int, Student> the children this parent is written to about, the eldest first */
    public function childrenOf(Guardian $guardian): Collection
    {
        return $this->linkedTo($guardian)->filter(fn (Student $child) => $this->recipient($child)?->id === $guardian->id)->values();
    }

    /** @return Collection<int, Student> the children this parent may know about, whoever is written to */
    public function linkedTo(Guardian $guardian): Collection
    {
        return Student::whereIn('status', self::HERE)
            ->where(fn ($q) => $q->where('guardian_id', $guardian->id)->orWhereHas('guardians', fn ($g) => $g->where('guardians.id', $guardian->id)))
            ->orderBy('date_of_birth')->orderBy('id')->get()
            ->filter(fn (Student $child) => $this->mayKnow($guardian, $child))->values();
    }

    /**
     * Everything a child still owes, part by part, the oldest first: the
     * figures of the parent portal's fees page.
     *
     * @return Collection<int, array{name: string, amount: float, due: ?Carbon, late: bool}>
     */
    public function owed(Student $student): Collection
    {
        $enrollment = $student->payingEnrollment();
        if (! $enrollment) {
            return collect();
        }
        $year = AcademicSession::current();

        return StudentFee::owedOn($enrollment)->where('student_fees.balance', '>', 0.005)
            ->with(['feeCategory', 'enrollment.academicSession', 'paymentPlan.installments'])->get()
            ->flatMap(fn (StudentFee $fee) => array_map(fn (array $part) => [
                'name' => trim(($fee->feeCategory?->name ?? __('School fees')).' '.($fee->whenFor($year) ? $fee->enrollment->academicSession->name : '')),
                'amount' => (float) $part['amount'],
                'due' => $part['due'],
                'late' => $part['due'] !== null && $part['due']->toDateString() < today()->toDateString(),
            ], $fee->unpaidParts()))
            ->sortBy(fn (array $part) => $part['due']?->toDateString() ?? '9999')->values();
    }

    /**
     * Money of theirs that may already answer what they owe: a receipt nobody
     * has checked, a credit nobody has used. Nobody is asked before that is
     * looked at.
     *
     * @return list<string>
     */
    public function reasonsToWait(Student $student): array
    {
        $why = [];
        $sent = ParentPaymentSubmission::where('status', 'pending')->whereHas('enrollment', fn ($q) => $q->where('student_id', $student->id));
        if ($n = (clone $sent)->count()) {
            $why[] = trans_choice('{1} For :name, a receipt of :amount was sent in and nobody has checked it yet.|[2,*] For :name, :count receipts (:amount) were sent in and nobody has checked them yet.', $n,
                ['name' => $student->full_name, 'count' => $n, 'amount' => format_currency($sent->sum('amount'))]);
        }
        $credit = round((float) StudentCredit::available()->whereHas('enrollment', fn ($q) => $q->where('student_id', $student->id))->sum('balance'), 2);
        if ($credit > 0.005) {
            $why[] = __(':name has :amount of credit that is not used yet. It may pay part of this.', ['name' => $student->full_name, 'amount' => format_currency($credit)]);
        }

        return $why;
    }
}
