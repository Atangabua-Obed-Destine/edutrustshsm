<?php

namespace App\Services;

use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\StudentFee;
use App\Support\ParentContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * A parent sends in the proof of a payment: from the portal's form, or from
 * the activity bubble's "Send a payment receipt". The same rules, the same
 * file in the same place, the same submission waiting for the office.
 */
class ParentReceiptSubmission
{
    public const METHODS = ['bank_transfer', 'mtn_momo', 'orange_money', 'cash'];

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'student_id'      => ['required', 'integer'],
            'fee_id'          => ['nullable', 'integer'],
            'amount'          => ['required', 'numeric', 'min:1', 'max:100000000'],
            'payment_method'  => ['required', 'in:'.implode(',', self::METHODS)],
            'bank_name'       => ['nullable', 'string', 'max:120'],
            'transaction_ref' => ['nullable', 'string', 'max:120'],
            'payment_date'    => ['required', 'date', 'before_or_equal:today'],
            'receipt'         => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'notes'           => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @param  array<string, mixed>  $validated  what rules() let through */
    public function send(Guardian $guardian, array $validated, UploadedFile $receipt): ParentPaymentSubmission
    {
        // Security: the student must belong to this guardian.
        $student = ParentContext::authorizeStudent((int) $validated['student_id']);
        $enrollment = $student->payingEnrollment();

        if (! $enrollment) {
            throw ValidationException::withMessages(['student_id' => __('This student has no active enrollment to pay against.')]);
        }

        // If a fee was targeted, confirm it belongs to this student's enrollment.
        $feeId = empty($validated['fee_id']) ? null
            : StudentFee::owedOn($enrollment)->where('student_fees.id', $validated['fee_id'])->first()?->id;

        return ParentPaymentSubmission::create([
            'branch_id'             => $student->branch_id,
            'guardian_id'           => $guardian->id,
            'student_enrollment_id' => $enrollment->id,
            'student_fee_id'        => $feeId,
            'amount'                => $validated['amount'],
            'payment_method'        => $validated['payment_method'],
            'bank_name'             => $validated['bank_name'] ?? null,
            'transaction_ref'       => $validated['transaction_ref'] ?? null,
            'payment_date'          => $validated['payment_date'],
            'receipt_path'          => $receipt->store('parent-receipts', 'local'),
            'notes'                 => $validated['notes'] ?? null,
            'status'                => 'pending',
        ]);
    }
}
