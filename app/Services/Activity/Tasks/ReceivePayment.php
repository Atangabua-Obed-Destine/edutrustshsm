<?php

namespace App\Services\Activity\Tasks;

use App\Models\AcademicSession;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentFee;
use App\Models\User;
use App\Services\PaymentRecorder;
use App\Support\ClosedMonth;
use App\Support\FamilyAtDesk;
use App\Support\ScreenAccess;
use Illuminate\Support\Collection;

/**
 * "Receive a fee payment", a quick task in the staff activity bubble.
 *
 * Three steps made for the bursar's counter as much as a phone: who is paying
 * (the pupils who owe the most, or a search by name, matricule or the
 * parent's phone), the payment (which fee it is for, how much, shown fee by
 * fee as it is typed, how and into which account), then the check: every
 * figure read back and ticked before it is saved.
 *
 * The save is the Collect Fees screen's own (App\Services\PaymentRecorder),
 * under the same rules. The spread that was shown is compared with what it
 * would be now: what is saved is what was shown, or nothing is.
 */
class ReceivePayment
{
    public const METHODS = ['cash', 'mtn_momo', 'orange_money', 'bank_transfer', 'edutrustpay'];

    private const LIST = 15;

    public function __construct(private PaymentRecorder $recorder)
    {
    }

    public static function available(User $user): bool
    {
        return ScreenAccess::may($user, 'admin.activity.task.payment.save');
    }

    /**
     * Pupils to pick from: those who owe the most, or those matching the
     * search and their brothers and sisters (who may owe nothing; the next
     * step says so).
     */
    public function students(string $words): array
    {
        $words = trim($words);
        if ($words === '') {
            $owed = $this->owedBy()->orderByDesc('owed')->limit(self::LIST)->pluck('owed', 'se.student_id');
            $pupils = Student::whereKey($owed->keys())->get()->sortByDesc(fn ($s) => (float) $owed[$s->id])->values();
        } else {
            $found = FamilyAtDesk::find($words)->take(self::LIST);
            $pupils = $found->concat(FamilyAtDesk::kin($found))->values();
            $owed = $this->owedBy($pupils->modelKeys())->pluck('owed', 'se.student_id');
        }

        return $pupils->map(fn (Student $s) => $this->card($s) + ['owed' => round((float) ($owed[$s->id] ?? 0), 2)])->all();
    }

    /** What pupils owe, any year up to the current one: a bill for next year is no debt yet. */
    private function owedBy(?array $studentIds = null)
    {
        $upTo = AcademicSession::current()?->start_date?->toDateString();

        return StudentFee::query()->join('student_enrollments as se', 'se.id', '=', 'student_fees.student_enrollment_id')
            ->join('academic_sessions as y', 'y.id', '=', 'se.academic_session_id')
            ->join('students as s', 's.id', '=', 'se.student_id')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('se.student_id', $studentIds), fn ($q) => $q->whereIn('s.status', ['active', 'suspended']))
            ->when($upTo, fn ($q) => $q->whereDate('y.start_date', '<=', $upTo))
            ->where('student_fees.balance', '>', 0.005)
            ->selectRaw('se.student_id, SUM(student_fees.balance) as owed')->groupBy('se.student_id');
    }

    private function card(Student $s): array
    {
        return [
            'id' => $s->id, 'name' => $s->full_name, 'matricule' => $s->student_id,
            'class' => $s->hasLeft() ? __('Left the school') : $s->payingEnrollment()?->classSection?->name,
        ];
    }

    /** One pupil and everything they still owe, fee by fee. */
    public function student(Student $student): array
    {
        $year = AcademicSession::current();
        $fees = $this->owing($student);
        $rows = $fees->map(function (StudentFee $fee) use ($year) {
            $due = collect($fee->unpaidParts())->pluck('due')->filter()->sort()->first();

            return [
                'id' => $fee->id,
                'title' => $fee->feeCategory?->name ?? __('Fee'),
                'year' => $fee->yearInWords($year),
                'due' => $due ? format_date($due) : null,
                'overdue' => $fee->lateAmount() > 0.005,
                'outstanding' => round((float) $fee->balance, 2),
            ];
        })->values();

        // Proof a parent sent in and nobody has looked at yet: the same money
        // is easily taken twice when the family also comes to the counter.
        $waiting = ParentPaymentSubmission::where('status', 'pending')->whereHas('enrollment', fn ($q) => $q->where('student_id', $student->id));

        return [
            'student' => $this->card($student),
            'fees' => $rows->all(),
            'owed' => round((float) $fees->sum('balance'), 2),
            // The oldest debt first, then the first date.
            'suggest' => $rows->first()['id'] ?? null,
            'waiting' => ($n = $waiting->count()) ? trans_choice('{1} A parent has already sent in :amount for this pupil, not checked yet. Is this the same money?|[2,*] Parents have already sent in :count receipts for this pupil, :amount in all, not checked yet. Is this the same money?',
                $n, ['count' => $n, 'amount' => format_currency($waiting->sum('amount'))]) : null,
        ];
    }

    /** @return Collection<int, StudentFee> */
    private function owing(Student $student): Collection
    {
        $enrollment = $student->payingEnrollment();

        return $enrollment ? StudentFee::owedOn($enrollment)->where('student_fees.balance', '>', 0.005)
            ->with(['feeCategory', 'enrollment.academicSession', 'paymentPlan.installments'])->get()
            ->sortBy(fn (StudentFee $f) => [(string) $f->enrollment?->academicSession?->start_date, collect($f->unpaidParts())->pluck('due')->filter()->sort()->first()?->toDateString() ?? '9999', $f->id])->values() : collect();
    }

    /** How an amount would spread from this fee, exactly as the save will take it. */
    public function spread(StudentFee $fee, float $amount): array
    {
        $year = AcademicSession::current();
        $plan = $this->recorder->plan($this->enrollmentFor($fee), round($amount, 2), $fee->id);

        return [
            'fee_id' => $fee->id,
            'amount' => round($amount, 2),
            'legs' => array_map(fn (array $line) => [
                'fee_id' => $line['fee']->id, 'title' => $line['fee']->feeCategory?->name ?? __('Fee'), 'year' => $line['fee']->yearInWords($year),
                'applied' => $line['amount'], 'after' => $line['balance_after'],
            ], $plan['lines']),
            'leftover' => $plan['credit'],
        ];
    }

    /** The enrolment a payment is recorded on, as Collect Fees: the one the pupil is on now. */
    private function enrollmentFor(StudentFee $fee): int
    {
        return $fee->enrollment?->student?->payingEnrollment()?->id ?? $fee->student_enrollment_id;
    }

    /** The choices of the payment step. */
    public static function choices(): array
    {
        return [
            'methods' => array_map(fn ($m) => ['value' => $m, 'label' => Payment::methodLabel($m)], self::METHODS),
            'accounts' => CheckReceipts::accounts(),
            'today' => today()->toDateString(),
        ];
    }

    /** @return array<string, mixed> The counter's own rules, and the spread as it was shown. */
    public static function rules(): array
    {
        return PaymentRecorder::counterRules() + [
            'student_fee_id' => ['required', 'integer', 'exists:student_fees,id'],
            'legs' => ['present', 'array'],
            'legs.*.fee_id' => ['required', 'integer'],
            'legs.*.applied' => ['required', 'numeric', 'min:0'],
            'checked' => ['accepted'],
        ];
    }

    public static function messages(): array
    {
        return PaymentRecorder::counterMessages() + ['checked.accepted' => __('Tick the box to say the figures are right.')];
    }

    /**
     * Save, through the counter's own save.
     *
     * @param  array<string, mixed>  $in  what rules() let through, with the ticks
     * @return array<string, mixed>
     */
    public function save(User $user, array $in): array
    {
        ClosedMonth::refuseNew($in['payment_date']);
        $fee = StudentFee::with('enrollment.student')->findOrFail($in['student_fee_id']);
        $amount = round((float) $in['amount'], 2);

        // What was shown is what is saved. If someone else took a payment in
        // between, it is refused with the new figures rather than redone. A
        // button pressed twice is left to the recorder, which answers with
        // the receipt already made.
        $again = ($in['request_key'] ?? null) && Payment::where('request_key', $in['request_key'])->exists();
        if (! $again) {
            $now = $this->spread($fee, $amount);
            $pairs = fn (array $legs) => array_map(fn ($l) => [(int) $l['fee_id'], round((float) $l['applied'], 2)], array_values($legs));
            if ($pairs($in['legs']) !== $pairs($now['legs'])) {
                return ['ok' => false, 'changed' => true, 'spread' => $now, 'message' => __('What this pupil owes changed since this was shown (another payment?). Check the new figures.')];
            }
        }

        $payment = $this->recorder->record([
            'student_enrollment_id' => $this->enrollmentFor($fee),
            'target_fee_id' => $fee->id,
            'amount' => $amount,
            'payment_method' => $in['payment_method'],
            'payment_date' => $in['payment_date'],
            'payer_name' => $in['payer_name'] ?? null,
            'transaction_ref' => $in['transaction_ref'] ?? null,
            'notes' => $in['notes'] ?? null,
            'payment_account_id' => $in['payment_account_id'] ?? null,
            'accept_credit' => (bool) ($in['accept_credit'] ?? false),
            'reference_checked' => (bool) ($in['reference_checked'] ?? false),
            'place_checked' => (bool) ($in['place_checked'] ?? false),
            'request_key' => $in['request_key'] ?? null,
            'received_by' => $user->id,
        ]);

        $student = $fee->enrollment->student;

        return [
            'ok' => true,
            'message' => __(':amount received from :name.', ['amount' => format_currency($payment->amount), 'name' => $student->full_name]),
            'receipt' => __('Receipt :r', ['r' => $payment->receipt_number]),
            'receipt_url' => ScreenAccess::may($user, 'admin.collect-fees.receipt') ? route('admin.collect-fees.receipt', $payment) : null,
            'credit' => round((float) $payment->amount - (float) $payment->allocations->sum('amount'), 2),
            'owed_now' => round((float) $this->owing($student->fresh())->sum('balance'), 2),
        ];
    }
}
