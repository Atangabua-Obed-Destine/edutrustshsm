<?php

namespace App\Http\Controllers;

use App\Models\ParentPaymentSubmission;
use App\Models\Student;
use App\Models\StudentFee;
use App\Services\Activity\Tasks\CheckReceipts;
use App\Services\Activity\Tasks\ReceivePayment;
use App\Services\Activity\Tasks\SendReceipt;
use App\Services\PaymentRecorder;
use App\Support\ParentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The activity bubble's quick tasks (App\Services\Activity\Tasks): guided
 * steps inside the bubble, each ending on a check screen that is ticked before
 * anything is saved, each saving through the system's own code. The routes
 * carry the right of the screen each one saves through.
 */
class ActivityTaskController extends Controller
{
    /* ---- Receive a fee payment ------------------------------------------ */

    public function paymentStudents(Request $request, ReceivePayment $task): JsonResponse
    {
        return response()->json(['students' => $task->students((string) $request->string('q'))] + ReceivePayment::choices());
    }

    public function paymentStudent(Student $student, ReceivePayment $task): JsonResponse
    {
        return response()->json($task->student($student));
    }

    public function paymentSpread(Request $request, ReceivePayment $task): JsonResponse
    {
        $in = $request->validate(['fee_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'min:0', 'max:1000000000']]);

        return response()->json($task->spread(StudentFee::with('enrollment.student')->findOrFail($in['fee_id']), (float) $in['amount']));
    }

    public function paymentSave(Request $request, ReceivePayment $task): JsonResponse
    {
        $in = $request->validate(ReceivePayment::rules(), ReceivePayment::messages());
        foreach (['accept_credit', 'reference_checked', 'place_checked'] as $tick) {
            $in[$tick] = $request->boolean($tick);
        }

        return $this->answer($task->save($request->user(), $in));
    }

    /* ---- Check parents' receipts ---------------------------------------- */

    public function receipts(CheckReceipts $task): JsonResponse
    {
        return response()->json(['queue' => $task->queue(), 'accounts' => CheckReceipts::accounts()]);
    }

    public function receipt(Request $request, ParentPaymentSubmission $submission, CheckReceipts $task): JsonResponse
    {
        return response()->json($task->detail($submission, $request->user()));
    }

    public function receiptApprove(Request $request, ParentPaymentSubmission $submission, CheckReceipts $task): JsonResponse
    {
        $in = $request->validate(['payment_account_id' => PaymentRecorder::accountRules(), 'checked' => ['accepted']], [
            'payment_account_id.required' => __('Choose the cash box or bank account the money was paid into.'),
            'checked.accepted' => __('Tick the box to say the money is there.'),
        ]);

        return $this->answer($task->approve($submission, [
            'payment_account_id' => $in['payment_account_id'] ?? null,
            'accept_credit' => $request->boolean('accept_credit'),
            'reference_checked' => $request->boolean('reference_checked'),
            'place_checked' => $request->boolean('place_checked'),
        ], $request->user()));
    }

    public function receiptReject(Request $request, ParentPaymentSubmission $submission, CheckReceipts $task): JsonResponse
    {
        $in = $request->validate(['review_notes' => ['required', 'string', 'max:500']], ['review_notes.required' => __('Say why, so the parent knows what to do.')]);

        return $this->answer($task->reject($submission, $in['review_notes'], $request->user()));
    }

    /* ---- Parents: send a payment receipt --------------------------------- */

    public function parentReceipt(SendReceipt $task): JsonResponse
    {
        return response()->json($task->setup(ParentContext::guardian()));
    }

    public function parentReceiptSend(Request $request, SendReceipt $task): JsonResponse
    {
        $in = $request->validate(SendReceipt::rules(), SendReceipt::messages());

        return $this->answer($task->send(ParentContext::guardian(), $in, $request->file('receipt')));
    }

    private function answer(array $result): JsonResponse
    {
        return response()->json($result, $result['ok'] ? 200 : 422);
    }
}
