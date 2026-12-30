<?php

namespace App\Http\Controllers\ParentPortal;

use App\Http\Controllers\Controller;
use App\Models\ParentPaymentSubmission;
use App\Models\StudentFee;
use App\Services\ParentReceiptSubmission;
use App\Support\ParentContext;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ParentPaymentController extends Controller
{
    /** Fees assigned to each child (with pay buttons) + the submission history. */
    public function index()
    {
        $guardian = ParentContext::guardian();
        $children = ParentContext::children()
            ->load(['currentEnrollment.classSection.form', 'currentEnrollment.academicSession']);

        // Per-child assigned fees (mirrors the admin assignment-history breakdown).
        $feesByChild = [];
        foreach ($children as $child) {
            // The year that owes: a debt does not go away when the child leaves.
            $enrollment = $child->payingEnrollment();
            if (! $enrollment) {
                continue;
            }

            $fees = StudentFee::owedOn($enrollment)
                ->with(['feeCategory', 'enrollment.academicSession'])
                ->orderBy('fee_category_id')
                ->get();

            // Pending submissions already targeting a fee, so we can flag "under review".
            $pendingFeeIds = ParentPaymentSubmission::where('guardian_id', $guardian->id)
                ->where('student_enrollment_id', $enrollment->id)
                ->where('status', 'pending')
                ->pluck('student_fee_id')
                ->filter()
                ->all();

            $feesByChild[$child->id] = [
                'student'       => $child,
                'enrollment'    => $enrollment,
                'fees'          => $fees,
                'pendingFeeIds' => $pendingFeeIds,
                'totals'        => [
                    'net'     => $fees->sum('net_amount'),
                    'paid'    => $fees->sum('paid_amount'),
                    'balance' => $fees->sum('balance'),
                ],
            ];
        }

        $submissions = ParentPaymentSubmission::where('guardian_id', $guardian->id)
            ->with(['enrollment.student', 'enrollment.classSection.form', 'studentFee.feeCategory'])
            ->orderByDesc('created_at')
            ->paginate(10);

        return view('parent.payments.index', compact('feesByChild', 'submissions'));
    }

    /** Upload form. Optionally pre-selects a child via ?student_id= and a fee via ?fee_id=. */
    public function create(Request $request)
    {
        $children = ParentContext::children()->load('currentEnrollment.classSection.form');

        $selectedStudent = null;
        $fees = collect();
        $selectedFee = null;
        $thisYear = \App\Models\AcademicSession::current();

        if ($studentId = $request->query('student_id')) {
            $selectedStudent = $children->firstWhere('id', (int) $studentId);
            if ($selectedStudent && ($owing = $selectedStudent->payingEnrollment())) {
                $fees = StudentFee::owedOn($owing)
                    ->where('balance', '>', 0)
                    ->with(['feeCategory', 'enrollment.academicSession'])
                    ->get();

                if ($feeId = $request->query('fee_id')) {
                    $selectedFee = $fees->firstWhere('id', (int) $feeId);
                }
            }
        }

        return view('parent.payments.create', compact('children', 'selectedStudent', 'fees', 'selectedFee', 'thisYear'));
    }

    public function store(Request $request, ParentReceiptSubmission $receipts)
    {
        $validated = $request->validate(ParentReceiptSubmission::rules());

        try {
            $receipts->send(ParentContext::guardian(), $validated, $request->file('receipt'));
        } catch (ValidationException $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }

        return redirect()->route('parent.payments.index')
            ->with('success', __('Your payment receipt has been submitted. The school will verify and record it shortly.'));
    }

    /** View one submission's status. */
    public function show(ParentPaymentSubmission $submission)
    {
        $guardian = ParentContext::guardian();
        abort_if($submission->guardian_id !== $guardian->id, 403);

        $submission->load(['enrollment.student', 'enrollment.classSection.form', 'reviewedBy', 'payment', 'studentFee.feeCategory']);

        return view('parent.payments.show', compact('submission'));
    }
}
