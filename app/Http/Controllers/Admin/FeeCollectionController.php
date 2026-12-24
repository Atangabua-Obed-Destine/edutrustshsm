<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\SchoolSetting;
use App\Models\Stream;
use App\Models\Student;
use App\Models\PaymentPlan;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Services\PaymentRecorder;
use App\Support\FamilyAtDesk;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class FeeCollectionController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'fee-collection';

    /** What one row of the list shows. */
    private const ROW = [
        'enrollment.student', 'enrollment.classSection', 'enrollment.academicSession', 'enrollment.stream',
        'feeCategory', 'allocations.payment', 'paymentPlan.installments',
    ];

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('fee-collection.view', ['index', 'streamsByForm', 'sectionsByForm']),
            static::can('fee-collection.collect', ['storePayment', 'splitPreview']),
            static::can('fee-collection.receipt', ['receipt', 'receipts']),
        ];
    }

    public function index(Request $request)
    {
        $sessions = AcademicSession::orderByDesc('start_date')->get();
        $forms = Form::active()->forCurrentLevel()->ordered()->get();
        $categories = FeeCategory::where('is_active', true)->orderBy('name')->get();
        $currentSession = AcademicSession::current();

        $sessionId = $request->input('session_id', $currentSession?->id);
        $formId = $request->input('form_id');
        $streamId = $request->input('stream_id');
        $sectionId = $request->input('section_id');
        $categoryId = $request->input('category_id');
        $status = $request->input('status');

        $studentFees = collect();
        $loaded = false;

        // Pre-populate cascade dropdowns
        $streams = $formId ? Form::find($formId)?->streams()->orderBy('name')->get() ?? collect() : collect();
        $sections = $formId
            ? ClassSection::where('form_id', $formId)->where('is_active', true)->orderBy('name')->get()
            : collect();

        // One pupil, by name, matricule or the parent's phone, whichever class
        // they are in and whether or not they are still in school (round 4,
        // M8), and their brothers and sisters: a parent pays for all of them.
        $words = trim((string) $request->input('pupil'));
        $notBilled = $kin = $found = collect();

        if ($words !== '') {
            $loaded = true;
            $found = FamilyAtDesk::find($words);
            $kin = FamilyAtDesk::kin($found);
            $everyone = $found->concat($kin)->values();

            // All of this year, and whatever is still owed from any other.
            $studentFees = StudentFee::with(self::ROW)
                ->whereHas('enrollment', fn ($q) => $q->whereIn('student_id', $everyone->pluck('id')))
                ->where(fn ($q) => $q->where('balance', '>', 0)
                    ->when($sessionId, fn ($q) => $q->orWhereHas('enrollment', fn ($q) => $q->where('academic_session_id', $sessionId))))
                ->get()
                ->sortBy(fn (StudentFee $f) => [$everyone->search(fn ($s) => $s->id === $f->enrollment->student_id), (string) $f->enrollment->academicSession?->start_date, $f->id])->values();
            $notBilled = $found->reject(fn ($s) => $studentFees->contains(fn ($f) => $f->enrollment->student_id === $s->id))->values();
        } elseif ($request->has('form_id') || $request->has('session_id')) {
            $loaded = true;

            $inClass = function ($q) use ($sessionId, $formId, $streamId, $sectionId) {
                if ($sessionId) {
                    $q->where('academic_session_id', $sessionId);
                }
                if ($sectionId) {
                    $q->where('class_section_id', $sectionId);
                } elseif ($formId) {
                    $q->whereHas('classSection', fn ($cs) => $cs->where('form_id', $formId));
                }
                if ($streamId) {
                    $q->where('stream_id', $streamId);
                }
            };

            $query = StudentFee::with(self::ROW)
                // The year's roll, decided or not, and whoever left the
                // class still owing: a debt does not leave with the pupil.
                ->whereHas('enrollment', $inClass)
                ->where(fn ($q) => $q->where('balance', '>', 0)
                    ->orWhereHas('enrollment', fn ($q) => $q->whereIn('status', StudentEnrollment::YEAR_ROLL_STATUSES)));

            if ($categoryId) {
                $query->where('fee_category_id', $categoryId);
            }

            if ($status) {
                $query->where('status', $status);
            }

            $studentFees = $query
                ->orderBy('fee_category_id')
                ->get();

            // What these pupils left unpaid in earlier years is collected at
            // the same counter: it sits beside this year's fees, marked.
            // Asked of the class, not of the fees found above: a pupil billed
            // nothing yet this year still owes last year's.
            if ($sessionId) {
                $earlier = AcademicSession::where('start_date', '<', AcademicSession::whereKey($sessionId)->value('start_date') ?? '0001-01-01')->select('id');
                $arrears = StudentFee::with($query->getEagerLoads())
                    ->where('balance', '>', 0)
                    ->whereHas('enrollment', fn ($q) => $q
                        ->whereIn('student_id', StudentEnrollment::query()->tap($inClass)->select('student_id'))
                        ->whereIn('academic_session_id', $earlier))
                    ->when($categoryId, fn ($q) => $q->where('fee_category_id', $categoryId))
                    ->when($status, fn ($q) => $q->where('status', $status))
                    ->get();
                $studentFees = $studentFees->concat($arrears);
            }

            $studentFees = $studentFees
                ->sortBy([
                    fn ($a, $b) => ($a->enrollment->student->last_name ?? '') <=> ($b->enrollment->student->last_name ?? ''),
                    fn ($a, $b) => ($a->enrollment->student->first_name ?? '') <=> ($b->enrollment->student->first_name ?? ''),
                ]);
        }

        // Summary stats
        $totalExpected = $studentFees->sum('net_amount');
        $totalPaid = $studentFees->sum('paid_amount');
        $totalBalance = $studentFees->sum('balance');

        // Everything each pupil owes, whatever the filters show and from any
        // year, so a parent paying one lump sum is taken in one receipt.
        $owedByStudent = $studentFees->isEmpty() ? collect() : StudentFee::query()
            ->join('student_enrollments as se', 'se.id', '=', 'student_fees.student_enrollment_id')
            ->whereIn('se.student_id', $studentFees->pluck('enrollment.student_id')->unique())
            ->selectRaw('se.student_id, SUM(student_fees.balance) as owed')
            ->groupBy('se.student_id')
            ->pluck('owed', 'se.student_id');
        $outstandingByEnrollment = $studentFees
            ->mapWithKeys(fn ($f) => [$f->student_enrollment_id => (float) ($owedByStudent[$f->enrollment?->student_id] ?? $f->balance)]);

        $shownYear = $sessions->firstWhere('id', (int) $sessionId);
        $when = $studentFees->mapWithKeys(fn (StudentFee $f) => [$f->id => $f->whenFor($shownYear)]);

        // Proof a parent sent in and nobody has looked at yet: the same money
        // is easily taken twice when the family also comes to the counter.
        $waiting = $studentFees->isEmpty() ? collect() : \App\Models\ParentPaymentSubmission::with('enrollment')->where('status', 'pending')
            ->whereHas('enrollment', fn ($q) => $q->whereIn('student_id', $studentFees->pluck('enrollment.student_id')->unique()))
            ->get()->groupBy('enrollment.student_id');

        // One card for each child of the family, with one amount for all they owe.
        $family = $found->isEmpty() || $found->count() > FamilyAtDesk::FAMILY ? collect() : $found->concat($kin)
            ->map(function (Student $child) use ($owedByStudent, $kin) {
                $place = $child->payingEnrollment();

                return [
                    'id' => $child->id, 'name' => $child->full_name, 'matricule' => $child->student_id,
                    'class' => $child->hasLeft() ? __('Left the school') : $place?->classSection?->name,
                    'owes' => (float) ($owedByStudent[$child->id] ?? 0), 'kin' => $kin->contains($child),
                ];
            });

        // The cash box or bank account each payment goes into.
        $paymentAccounts = PaymentAccount::active()->orderBy('title')->get(['id', 'title']);

        return view('admin.fees.collect.index', compact(
            'sessions', 'forms', 'categories', 'streams', 'sections',
            'sessionId', 'formId', 'streamId', 'sectionId', 'categoryId', 'status',
            'studentFees', 'loaded', 'words', 'notBilled', 'when',
            'totalExpected', 'totalPaid', 'totalBalance', 'outstandingByEnrollment',
            'paymentAccounts', 'waiting', 'family'
        ));
    }

    public function streamsByForm(Form $form)
    {
        return response()->json(
            $form->streams()->where('is_active', true)->orderBy('name')->get(['streams.id', 'streams.name', 'streams.code'])
        );
    }

    public function sectionsByForm(Form $form)
    {
        return response()->json(
            ClassSection::where('form_id', $form->id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'section'])
        );
    }

    public function storePayment(Request $request, PaymentRecorder $recorder)
    {
        $validated = $request->validate([
            'student_fee_id' => ['required', 'exists:student_fees,id'],
        ] + PaymentRecorder::counterRules(), PaymentRecorder::counterMessages());
        \App\Support\ClosedMonth::refuseNew($validated['payment_date']);

        $studentFee = StudentFee::with('enrollment')->findOrFail($validated['student_fee_id']);
        $enrollmentId = $this->payingEnrollmentId($studentFee);

        // Recording, allocation, balances and payment-plan advancement all live
        // in PaymentRecorder so this screen, the payments screen and parent
        // portal approval cannot drift apart.
        $payment = $recorder->record([
            'student_enrollment_id' => $enrollmentId,
            'target_fee_id'         => $studentFee->id,
            'amount'                => $validated['amount'],
            'payment_method'        => $validated['payment_method'],
            'payment_date'          => $validated['payment_date'],
            'payer_name'            => $validated['payer_name'] ?? null,
            'payer_phone'           => $validated['payer_phone'] ?? null,
            'transaction_ref'       => $validated['transaction_ref'] ?? null,
            'notes'                 => $validated['notes'] ?? null,
            'payment_account_id'    => $validated['payment_account_id'] ?? null,
            'accept_credit'         => $request->boolean('accept_credit'),
            'reference_checked'     => $request->boolean('reference_checked'),
            'place_checked'         => $request->boolean('place_checked'),
            'request_key'           => $validated['request_key'] ?? null,
        ]);

        $studentFee->refresh();

        $plan = PaymentPlan::where('student_fee_id', $studentFee->id)->where('status', 'active')->first();

        // Plan snapshot for the JSON response.
        $planInfo = null;
        if ($plan) {
            $plan->refresh();
            $plan->load('installments');
            $nextInst = $plan->installments
                ->whereIn('status', ['pending', 'partial', 'overdue'])
                ->sortBy('installment_number')
                ->first();
            $planInfo = [
                'id' => $plan->id,
                'status' => $plan->status,
                'paidCount' => $plan->installments->where('status', 'paid')->count(),
                'totalInstallments' => $plan->number_of_installments,
                'progress' => $plan->progress,
                'nextNum' => $nextInst?->installment_number,
                'nextAmount' => $nextInst ? (float) $nextInst->amount - (float) $nextInst->paid_amount : 0,
                'nextDue' => $nextInst?->due_date?->format('d/m/Y'),
            ];
        }

        return response()->json([
            'success' => true,
            // Sent again because the first answer was lost: the same receipt.
            'already' => ! $payment->wasRecentlyCreated,
            'receipt_number' => $payment->receipt_number,
            'paid_amount' => $studentFee->paid_amount,
            'balance' => $studentFee->balance,
            'status' => $studentFee->status,
            'payment_id' => $payment->id,
            'plan' => $planInfo,
            // For the totals and the next payment on the same screen.
            'student_id' => $studentFee->enrollment?->student_id,
            'pupil_owes' => (float) StudentFee::whereHas('enrollment', fn ($q) => $q->where('student_id', $studentFee->enrollment?->student_id))->sum('balance'),
            // Every fee this payment reached, for the screen to redraw.
            'fees' => StudentFee::whereIn('id', $payment->allocations->pluck('student_fee_id'))
                ->get(['id', 'paid_amount', 'balance', 'status'])
                ->map(fn (StudentFee $fee) => [
                    'id' => $fee->id,
                    'paid_amount' => $fee->paid_amount,
                    'balance' => $fee->balance,
                    'status' => $fee->status,
                ])->values(),
        ]);
    }

    /**
     * Where the amount being typed would go, fee by fee, before anything is
     * recorded: the same plan PaymentRecorder then applies.
     */
    public function splitPreview(Request $request, PaymentRecorder $recorder)
    {
        $validated = $request->validate([
            'student_fee_id' => ['required', 'integer', 'exists:student_fees,id'],
            'amount' => ['required', 'numeric', 'min:0'],
        ]);

        $studentFee = StudentFee::with('enrollment')->findOrFail($validated['student_fee_id']);
        $enrollmentId = $this->payingEnrollmentId($studentFee);
        $thisYear = StudentEnrollment::with('academicSession')->find($enrollmentId)?->academicSession;

        $plan = $recorder->plan($enrollmentId, (float) $validated['amount'], $studentFee->id);

        return response()->json([
            'lines' => collect($plan['lines'])->map(fn (array $line) => [
                'fee' => $line['fee']->feeCategory?->name ?? __('Fee'),
                'year' => ($when = $line['fee']->whenFor($thisYear)) ? $line['fee']->enrollment?->academicSession?->name : null,
                'when' => $when,
                'amount' => $line['amount'],
                'after' => $line['balance_after'],
            ])->values(),
            'allocated' => $plan['allocated'],
            'credit' => $plan['credit'],
        ]);
    }

    /**
     * The enrolment a payment is recorded on. An arrear from last year is
     * paid on the enrolment the pupil is on now, so the receipt carries this
     * year's class: never the place already made for next year.
     */
    private function payingEnrollmentId(StudentFee $studentFee): int
    {
        return $studentFee->enrollment?->student?->payingEnrollment()?->id ?? $studentFee->student_enrollment_id;
    }

    /**
     * Several receipts printed in one go (ticked on the payments list), each
     * with its school copy, one per page.
     */
    public function receipts(Request $request)
    {
        $ids = collect($request->input('ids', []))->map(fn ($id) => (int) $id)->filter()->unique()->take(100);
        abort_if($ids->isEmpty(), 404);

        $receipts = Payment::whereIn('id', $ids)->orderBy('id')->get()
            ->map(fn (Payment $payment) => $this->receiptData($payment));
        abort_if($receipts->isEmpty(), 404);

        return view('admin.fees.collect.receipts', [
            'receipts' => $receipts,
            'school' => SchoolSetting::current(),
        ]);
    }

    public function receipt(Payment $payment)
    {
        return view('admin.fees.collect.receipt', $this->receiptData($payment));
    }

    /**
     * Everything one printed receipt shows.
     *
     * @return array<string, mixed>
     */
    private function receiptData(Payment $payment): array
    {
        $payment->load([
            'enrollment.student.guardian',
            'enrollment.classSection.form',
            'enrollment.stream',
            'enrollment.academicSession',
            'enrollment.term',
            'receivedBy',
            'reversedBy',
            'allocations.studentFee.feeCategory',
            'allocations.studentFee.enrollment.academicSession',
            'allocations.studentFee.paymentPlan.installments',
        ]);

        $school = SchoolSetting::current();

        // The pupil's whole school year, not this one enrolment: the year's
        // fees move to each new term's enrolment, while a receipt stays on
        // the term it was taken in, so counting by enrolment dropped First
        // Term's money from a Second Term receipt (paxhitestbed round 4, U9).
        $yearEnrolments = \App\Models\StudentEnrollment::where('student_id', $payment->enrollment?->student_id)
            ->where('academic_session_id', $payment->enrollment?->academic_session_id)
            ->pluck('id')->push($payment->student_enrollment_id)->unique();

        $allFees = StudentFee::with('feeCategory')
            ->whereIn('student_enrollment_id', $yearEnrolments)
            ->orderBy('fee_category_id')
            ->get();

        // Every receipt of the year up to and including this one.
        // A reversed receipt is kept as a record but is not money received.
        $allPayments = Payment::whereIn('student_enrollment_id', $yearEnrolments)
            ->where('verification_status', '!=', 'reversed')
            ->where('id', '<=', $payment->id)
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get();

        // What has been paid against the fees, receipt by receipt up to this
        // one. Summing whole receipts counted money held as credit as if it
        // paid fees: a receipt could read "paid 180,000" on 125,000 of fees.
        $totalFees = $allFees->sum('net_amount');
        $totalPaidToDate = (float) \App\Models\PaymentAllocation::whereIn('payment_id', $allPayments->pluck('id'))
            ->whereIn('student_fee_id', $allFees->pluck('id'))
            ->sum('amount');
        $overallBalance = $totalFees - $totalPaidToDate;

        // The part of this receipt that settled no fee is held as credit.
        $heldAsCredit = $payment->payment_method === 'student_credit'
            ? 0.0
            : max(0.0, round((float) $payment->amount - (float) $payment->allocations->sum('amount'), 2));

        // Earlier years' fees still unpaid, as of now: the family is told
        // on every receipt, not only when the bursar remembers.
        $arrearsOwed = (float) StudentFee::arrearsOf($payment->enrollment?->student_id, $payment->enrollment?->academic_session_id)->sum('balance');

        return compact(
            'payment', 'school', 'allFees', 'allPayments',
            'totalFees', 'totalPaidToDate', 'overallBalance', 'heldAsCredit', 'arrearsOwed'
        );
    }
}
