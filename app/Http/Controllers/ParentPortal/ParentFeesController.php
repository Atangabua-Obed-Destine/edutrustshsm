<?php

namespace App\Http\Controllers\ParentPortal;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\StudentFee;
use App\Support\ParentContext;

class ParentFeesController extends Controller
{
    public function index(int $student)
    {
        $studentModel = ParentContext::authorizeStudent($student);
        $enrollment = $studentModel->payingEnrollment();

        $fees = collect();
        $totals = ['net' => 0, 'paid' => 0, 'balance' => 0];

        if ($enrollment) {
            $fees = StudentFee::owedOn($enrollment)
                ->with(['feeCategory', 'enrollment.academicSession', 'paymentPlan.installments'])
                ->orderBy('id')
                ->get();

            $totals = [
                'net'     => $fees->sum('net_amount'),
                'paid'    => $fees->sum('paid_amount'),
                'balance' => $fees->sum('balance'),
            ];
        }

        // What is already billed for the year to come, one line a year. Not in
        // the balance above: it is not owed yet (round 4).
        $coming = $enrollment
            ? StudentFee::aheadOf($enrollment)->with(['feeCategory', 'enrollment.academicSession'])->orderBy('id')->get()
                ->groupBy(fn (StudentFee $f) => $f->enrollment->academicSession->name)
                ->map(fn ($of) => ['names' => $of->map(fn ($f) => $f->feeCategory?->name)->filter()->unique()->implode(', '), 'balance' => (float) $of->sum('balance'), 'paid' => (float) $of->sum('paid_amount')])
            : collect();

        // Recent verified receipts of the school year, whichever term each was
        // taken in (paxhitestbed round 4, U9).
        $payments = $enrollment
            ? Payment::whereIn('student_enrollment_id', \App\Models\StudentEnrollment::where('student_id', $enrollment->student_id)
                    ->where('academic_session_id', $enrollment->academic_session_id)->pluck('id'))
                ->where('verification_status', 'verified')
                ->orderByDesc('payment_date')
                ->limit(15)
                ->get()
            : collect();

        // Money paid beyond the fees is held as credit. Without it on this
        // page a parent who paid 180,000 saw 125,000 and nothing else.
        $credit = $enrollment ? \App\Models\StudentCredit::availableFor($enrollment->id) : 0.0;

        return view('parent.fees.index', compact(
            'studentModel', 'enrollment', 'fees', 'coming', 'totals', 'payments', 'credit'
        ));
    }
}
