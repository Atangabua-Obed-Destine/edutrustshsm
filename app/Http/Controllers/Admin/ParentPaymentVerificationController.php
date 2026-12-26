<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\ParentPaymentSubmission;
use App\Services\ParentReceiptDecision;
use App\Services\PaymentRecorder;
use App\Exceptions\AlreadyReviewed;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;

class ParentPaymentVerificationController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'parent-payment';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('parent-payment.view', ['index', 'show']),
            static::can('parent-payment.approve', ['approve']),
            static::can('parent-payment.reject', ['reject']),
        ];
    }

    public function index(Request $request)
    {
        $status = $request->query('status', 'pending');

        $filtered = in_array($status, ['pending', 'approved', 'rejected']);
        $query = ParentPaymentSubmission::query()
            ->when($filtered, fn ($q) => $q->where('status', $status))
            ->with(['guardian', 'enrollment.student', 'enrollment.classSection.form', 'studentFee.feeCategory', 'reviewedBy']);

        $list = $this->submissionList($request)->filters([
            __('Status') => $filtered ? __(ucfirst($status)) : null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $submissions = $list->paginate($query);

        $pendingCount = ParentPaymentSubmission::where('status', 'pending')->count();

        return view('admin.parent-payments.index', compact('submissions', 'status', 'pendingCount', 'list'));
    }

    /** The submission list's columns: what sorts, and what an export writes. */
    private function submissionList(Request $request): \App\Support\Listing
    {
        return new \App\Support\Listing($request, 'parent-payments', __('Payment Submissions'), [
            // Newest first, as the list always opened.
            'submitted' => ['label' => __('Submitted'), 'sort' => 'parent_payment_submissions.created_at',
                'value' => fn ($s) => $s->created_at?->format('d/m/Y H:i')],
            'parent' => ['label' => __('Parent'), 'value' => fn ($s) => $s->guardian?->display_name],
            'child' => ['label' => __('Child'), 'value' => fn ($s) => $s->enrollment?->student?->full_name],
            'class' => ['label' => __('Class'), 'value' => fn ($s) => $s->enrollment?->classSection?->name],
            'fee' => ['label' => __('Fee'), 'value' => fn ($s) => $s->studentFee?->feeCategory?->name],
            'method' => ['label' => __('Method'), 'sort' => 'parent_payment_submissions.payment_method',
                'value' => fn ($s) => \App\Models\Payment::methodLabel($s->payment_method)],
            'reference' => ['label' => __('Reference'), 'value' => fn ($s) => $s->transaction_ref],
            'amount' => ['label' => __('Amount'), 'sort' => 'parent_payment_submissions.amount', 'money' => true, 'value' => fn ($s) => $s->amount],
            'status' => ['label' => __('Status'), 'sort' => 'parent_payment_submissions.status', 'value' => fn ($s) => __(ucfirst((string) $s->status))],
        ], default: 'submitted', defaultDir: 'desc');
    }

    public function show(ParentPaymentSubmission $submission, ParentReceiptDecision $decision)
    {
        $submission->load([
            'guardian',
            'enrollment.student',
            'enrollment.classSection.form',
            'studentFee.feeCategory',
            'reviewedBy',
            'payment.allocations.studentFee.feeCategory',
        ]);

        // Outstanding fees so the reviewer sees what the payment will be
        // allocated to, last year's arrears included: they are paid first.
        // The year's fees move with the pupil from term to term: looked up on
        // the enrolment they are on now, not the one the proof was sent from.
        $owing = $submission->enrollment?->student?->payingEnrollment() ?? $submission->enrollment;
        $fees = $owing
            ? \App\Models\StudentFee::owedOn($owing)->with(['feeCategory', 'enrollment.academicSession'])->get()
            : collect();

        $sameReference = $decision->sameReference($submission);

        // The bank or mobile-money account the transfer arrived in.
        $paymentAccounts = \App\Models\PaymentAccount::active()->orderBy('title')->get(['id', 'title']);

        // What approving it now would leave as credit: the reviewer says the
        // family agrees before it is kept.
        $creditIfApproved = $decision->plan($submission)['credit'];

        return view('admin.parent-payments.show', compact('submission', 'fees', 'sameReference', 'paymentAccounts', 'creditIfApproved'));
    }

    /** Approve a submission → record the official Payment + allocate it (App\Services\ParentReceiptDecision). */
    public function approve(Request $request, ParentPaymentSubmission $submission, ParentReceiptDecision $decision)
    {
        if (! $submission->enrollment) {
            return back()->with('error', __('The related enrollment no longer exists.'));
        }

        $accountId = $request->validate([
            'payment_account_id' => PaymentRecorder::accountRules(),
        ], [
            'payment_account_id.required' => __('Choose the cash box or bank account the money was paid into.'),
        ])['payment_account_id'] ?? null;

        try {
            $payment = $decision->approve($submission, [
                'payment_account_id' => $accountId,
                'accept_credit' => $request->boolean('accept_credit'),
                'reference_checked' => $request->boolean('reference_checked'),
                'place_checked' => $request->boolean('place_checked'),
            ], (int) auth()->id());
        } catch (AlreadyReviewed) {
            return back()->with('error', __('This submission has already been reviewed.'));
        } catch (ValidationException $e) {
            // The box to tick is not beside a field on this screen: said at the top.
            if ($why = $e->errors()['reference_checked'][0] ?? null) {
                return back()->with('error', $why);
            }
            throw $e;
        }

        return redirect()->route('admin.parent-payments.show', $submission)
            ->with('success', __('Payment approved and recorded. Receipt: :r', ['r' => $payment->receipt_number]));
    }

    public function reject(Request $request, ParentPaymentSubmission $submission, ParentReceiptDecision $decision)
    {
        if (! $submission->isPending()) {
            return back()->with('error', __('This submission has already been reviewed.'));
        }

        $validated = $request->validate([
            'review_notes' => ['required', 'string', 'max:500'],
        ]);

        try {
            $decision->reject($submission, $validated['review_notes'], (int) auth()->id());
        } catch (AlreadyReviewed) {
            return back()->with('error', __('This submission has already been reviewed.'));
        }

        return redirect()->route('admin.parent-payments.index')
            ->with('success', __('Submission rejected. The parent will see your note.'));
    }
}
