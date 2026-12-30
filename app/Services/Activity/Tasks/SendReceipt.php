<?php

namespace App\Services\Activity\Tasks;

use App\Models\AcademicSession;
use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Services\Activity\ParentActivity;
use App\Services\ParentReceiptSubmission;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * "Send a payment receipt", a quick task in the parent activity bubble.
 *
 * For the parent who paid at the bank or by Mobile Money: which child and fee
 * it was for, how much and how (with the transaction reference), a photo of
 * the receipt taken there and then, read back and ticked, sent. The office
 * checks it; the parent sees the answer in the bubble.
 *
 * Sent as the Submit Payment page sends it (App\Services\ParentReceiptSubmission).
 */
class SendReceipt
{
    public function __construct(private ParentReceiptSubmission $receipts, private ParentActivity $activity)
    {
    }

    /** Only a parent whose child still owes something. */
    public static function available(Guardian $guardian): bool
    {
        return StudentFee::where('balance', '>', 0.005)->whereIn('student_enrollment_id', StudentEnrollment::select('id')
            ->whereIn('student_id', $guardian->portalStudents()->pluck('students.id')))->exists();
    }

    /** The children's fees, each with whether a receipt can be sent for it now. */
    public function setup(Guardian $guardian): array
    {
        $year = AcademicSession::current();
        $waiting = ParentPaymentSubmission::where('guardian_id', $guardian->id)->where('status', 'pending')->whereNotNull('student_fee_id')->pluck('id', 'student_fee_id');

        $rows = [];
        foreach ($this->activity->children($guardian) as $child) {
            $fees = $this->activity->owed($child);
            foreach ($fees as $fee) {
                $due = collect($fee->unpaidParts())->pluck('due')->filter()->sort()->first();
                $rows[] = [
                    'id' => $fee->id,
                    'child_id' => $child->id,
                    'child' => $child->first_name,
                    'title' => $fee->feeCategory?->name ?? __('Fee'),
                    'year' => $fee->yearInWords($year),
                    'due' => $due ? format_date($due) : null,
                    'overdue' => $fee->lateAmount() > 0.005,
                    'balance' => round((float) $fee->balance, 2),
                    // One transfer often pays several fees: up to all the child owes.
                    'most' => round((float) $fees->sum('balance'), 2),
                    'pending_url' => $waiting->has($fee->id) ? route('parent.payments.show', $waiting[$fee->id]) : null,
                ];
            }
        }

        return [
            'fees' => $rows,
            'methods' => array_map(fn ($m) => ['value' => $m, 'label' => Payment::methodLabel($m)], ParentReceiptSubmission::METHODS),
            'today' => today()->toDateString(),
            'recent' => ParentPaymentSubmission::with(['studentFee.feeCategory', 'enrollment.student'])->where('guardian_id', $guardian->id)->latest('id')->limit(3)->get()->map(fn ($s) => [
                'what' => trim(($s->enrollment?->student?->first_name ?? '').' · '.($s->studentFee?->feeCategory?->name ?? __('Fees')), ' ·'),
                'amount' => (float) $s->amount,
                'state' => $s->status,
                'note' => $s->status === 'rejected' ? $s->review_notes : null,
                'url' => route('parent.payments.show', $s),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> The Submit Payment page's own rules, with the fee named and the tick. */
    public static function rules(): array
    {
        return ['fee_id' => ['required', 'integer'], 'checked' => ['accepted']] + ParentReceiptSubmission::rules();
    }

    public static function messages(): array
    {
        return [
            'checked.accepted' => __('Tick the box to say the receipt and the amount are right.'),
            'receipt.required' => __('Add a photo or PDF of the receipt.'),
            'receipt.max' => __('This file is over 5 MB. Take a smaller photo.'),
            'receipt.uploaded' => __('This file is over 5 MB. Take a smaller photo.'),
            'receipt.mimes' => __('Add a photo or PDF of the receipt.'),
        ];
    }

    /** @return array{ok: bool, message: string, url: string} */
    public function send(Guardian $guardian, array $in, UploadedFile $receipt): array
    {
        // Asked of the list as it is now: another family's fee, or one paid
        // or sent in since, is not in it.
        $row = collect($this->setup($guardian)['fees'])->first(fn ($r) => $r['id'] === (int) $in['fee_id'] && $r['child_id'] === (int) $in['student_id']);
        $no = fn (string $field, string $why) => throw ValidationException::withMessages([$field => $why]);
        if (! $row) {
            $no('fee_id', __('This fee no longer takes a receipt: it may have been paid. Start again.'));
        }
        if ($row['pending_url']) {
            $no('fee_id', __('A receipt for this fee is already waiting for the bursar.'));
        }
        if ((float) $in['amount'] - $row['most'] > 0.005) {
            $no('amount', __('This is more than :child owes in all (:amount). Check the receipt, or see the bursar.', ['child' => $row['child'], 'amount' => format_currency($row['most'])]));
        }

        $sent = $this->receipts->send($guardian, $in, $receipt);

        return [
            'ok' => true,
            'message' => __('Your payment receipt has been submitted. The school will verify and record it shortly.'),
            'url' => route('parent.payments.show', $sent),
        ];
    }
}
