<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Services\PaymentRecorder;
use App\Services\PaymentReversalService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use RuntimeException;

class PaymentController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'payment';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('payment.view', ['index', 'show', 'studentFees']),
            static::can('fee-collection.collect', ['create', 'store']),
            static::can('payment.reverse', ['reverse']),
        ];
    }

    public function index(Request $request)
    {
        $query = Payment::with(['enrollment.student', 'enrollment.classSection.form', 'receivedBy']);

        if ($search = $request->input('search')) {
            \App\Support\Search::apply($query, $search, ['receipt_number', 'transaction_ref', 'payer_name', 'enrollment.student.student_id', 'enrollment.student.first_name', 'enrollment.student.last_name']);
        }

        $list = $this->paymentList($request)->filters([
            __('Search') => $search ?: null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $payments = $list->paginate($query);

        return view('admin.fees.payments.index', compact('payments', 'list'));
    }

    /** The payment list's columns: what sorts, and what an export writes. */
    private function paymentList(Request $request): \App\Support\Listing
    {
        // The pupil's name and class, as values the list can sort on.
        $student = fn (string $column) => StudentEnrollment::query()
            ->join('students', 'students.id', '=', 'student_enrollments.student_id')
            ->whereColumn('student_enrollments.id', 'payments.student_enrollment_id')
            ->select('students.'.$column)
            ->limit(1);
        $class = fn () => StudentEnrollment::query()
            ->join('class_sections', 'class_sections.id', '=', 'student_enrollments.class_section_id')
            ->whereColumn('student_enrollments.id', 'payments.student_enrollment_id')
            ->select('class_sections.name')
            ->limit(1);

        return new \App\Support\Listing($request, 'payments', __('Payments'), [
            'receipt' => ['label' => __('Receipt #'), 'sort' => 'payments.receipt_number', 'value' => fn ($p) => $p->receipt_number],
            'student' => ['label' => __('Student'), 'sort' => fn ($q, $dir) => $q->orderBy($student('last_name'), $dir)->orderBy($student('first_name'), $dir),
                'value' => fn ($p) => $p->enrollment?->student?->full_name],
            'student_id' => ['label' => __('Student ID'), 'value' => fn ($p) => $p->enrollment?->student?->student_id],
            'class' => ['label' => __('Class'), 'sort' => fn ($q, $dir) => $q->orderBy($class(), $dir),
                'value' => fn ($p) => $p->enrollment?->classSection?->name],
            'amount' => ['label' => __('Amount (XAF)'), 'sort' => 'payments.amount', 'money' => true, 'value' => fn ($p) => $p->amount],
            'method' => ['label' => __('Method'), 'sort' => 'payments.payment_method', 'value' => fn ($p) => Payment::methodLabel($p->payment_method)],
            'date' => ['label' => __('Date'), 'sort' => 'payments.payment_date', 'value' => fn ($p) => $p->payment_date],
            'received_by' => ['label' => __('Received By'), 'value' => fn ($p) => $p->receivedBy?->full_name],
            // A reversed receipt stays on the list; the export says so.
            'status' => ['label' => __('Status'), 'value' => fn ($p) => $p->isReversed() ? __('Reversed') : __(ucfirst((string) $p->verification_status))],
        ], default: 'date', defaultDir: 'desc');
    }

    public function create(Request $request)
    {
        $student = null;
        $fees = collect();
        $enrollment = null;

        if ($studentId = $request->input('student_id')) {
            $student = Student::find($studentId);
            if ($student) {
                // This year's enrolment, decided or not; for a pupil who left,
                // the last one: what they owe is still owed. Earlier years'
                // debts are paid first, so they are shown first.
                $enrollment = $student->payingEnrollment();
                if ($enrollment) {
                    $fees = StudentFee::with(['feeCategory', 'enrollment.academicSession'])
                        ->owedOn($enrollment)
                        ->where('balance', '>', 0)
                        ->get()
                        ->sortBy(fn ($fee) => [$fee->enrollment?->academicSession?->start_date, $fee->id])->values();
                }
            }
        }

        $paymentAccounts = \App\Models\PaymentAccount::active()->orderBy('title')->get(['id', 'title']);

        return view('admin.fees.payments.create', compact('student', 'enrollment', 'fees', 'paymentAccounts'));
    }

    public function store(Request $request, PaymentRecorder $recorder)
    {
        $validated = $request->validate([
            'student_enrollment_id' => ['required', 'exists:student_enrollments,id'],
            'amount' => ['required', 'numeric', 'min:1'],
            'payment_method' => ['required', 'in:cash,bank_transfer,mtn_momo,orange_money,edutrustpay'],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'payer_name' => ['nullable', 'string', 'max:150'],
            'payer_phone' => ['nullable', 'string', 'max:20'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'transaction_ref' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.fee_id' => ['required', 'exists:student_fees,id'],
            'allocations.*.amount' => ['required', 'numeric', 'min:0'],
            'payment_account_id' => PaymentRecorder::accountRules(),
        ], [
            'payment_account_id.required' => __('Choose the cash box or bank account the money was paid into.'),
        ]);

        // Recording, allocation, balance updates and payment-plan advancement
        // all live in PaymentRecorder — this screen used to carry its own copy,
        // which was the one that never capped an allocation at the fee balance
        // and never advanced a payment plan.
        $payment = $recorder->record([
            'student_enrollment_id' => $validated['student_enrollment_id'],
            'amount'                => $validated['amount'],
            'payment_method'        => $validated['payment_method'],
            'payment_date'          => $validated['payment_date'],
            'payer_name'            => $validated['payer_name'] ?? null,
            'payer_phone'           => $validated['payer_phone'] ?? null,
            'bank_name'             => $validated['bank_name'] ?? null,
            'transaction_ref'       => $validated['transaction_ref'] ?? null,
            'notes'                 => $validated['notes'] ?? null,
            'allocations'           => $validated['allocations'] ?? [],
            'payment_account_id'    => $validated['payment_account_id'] ?? null,
            'accept_credit'         => $request->boolean('accept_credit'),
        ]);

        return redirect()->route('admin.payments.show', $payment)
            ->with('success', __('Payment recorded. Receipt: :r', ['r' => $payment->receipt_number]));
    }

    public function show(Payment $payment)
    {
        $payment->load([
            'enrollment.student',
            'enrollment.classSection.form',
            'receivedBy',
            'allocations.studentFee.feeCategory',
            'reversedBy',
        ]);

        return view('admin.fees.payments.show', compact('payment'));
    }

    /**
     * Undo a payment recorded in error — fee, plan, credit, account and ledger
     * together. The payment is kept and marked, never deleted.
     */
    public function reverse(Request $request, Payment $payment, PaymentReversalService $reversal)
    {
        $validated = $request->validate([
            // Required: a reversal nobody can explain later is indistinguishable
            // from money going missing.
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        try {
            $reversal->reverse($payment, $validated['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.payments.show', $payment)
            ->with('success', __('Payment reversed. The fees, any payment plan or credit, the payment account and the ledger have all been put back.'));
    }

    /**
     * Student fee summary (all fees + payments for a student)
     */
    public function studentFees(Student $student)
    {
        $enrollment = $student->payingEnrollment()?->load('classSection.form');

        $fees = $enrollment
            ? StudentFee::with('feeCategory')->where('student_enrollment_id', $enrollment->id)->get()
            : collect();

        // Every receipt of the school year, whichever term it was taken in (U9).
        $payments = $enrollment
            ? Payment::with('allocations.studentFee.feeCategory')
                ->whereIn('student_enrollment_id', \App\Models\StudentEnrollment::where('student_id', $student->id)
                    ->where('academic_session_id', $enrollment->academic_session_id)->pluck('id'))
                ->orderByDesc('payment_date')
                ->get()
            : collect();

        $totalFees = $fees->sum('net_amount');
        $totalPaid = $fees->sum('paid_amount');
        $totalBalance = $fees->sum('balance');

        // Last year's unpaid fees are still owed after promotion.
        $arrears = StudentFee::with(['feeCategory', 'enrollment.academicSession'])
            ->arrearsOf($student->id, $enrollment?->academic_session_id)
            ->get();
        $totalArrears = (float) $arrears->sum('balance');

        return view('admin.fees.student-fees', compact('student', 'enrollment', 'fees', 'payments', 'totalFees', 'totalPaid', 'totalBalance', 'arrears', 'totalArrears'));
    }
}
