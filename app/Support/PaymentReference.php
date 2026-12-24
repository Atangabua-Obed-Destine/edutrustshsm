<?php

namespace App\Support;

use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use Illuminate\Support\Collection;

/**
 * Where a bank or mobile-money reference has already been used.
 *
 * One reference is one transfer: the same one on two receipts is money
 * counted twice (round 4, M8). Asked by every screen that takes a fee and by
 * the approval of what parents send in. Short ones ("1", "ok") say nothing.
 */
class PaymentReference
{
    /** Shorter than this is not a reference. */
    public const SHORTEST = 4;

    public static function clean(?string $reference): string
    {
        return mb_strtoupper(trim((string) $reference));
    }

    /**
     * @return Collection<int, array{student_id: ?int, waiting: bool, text: string}>
     */
    public static function uses(?string $reference, ?int $exceptPayment = null, ?int $exceptSubmission = null): Collection
    {
        $reference = self::clean($reference);
        if (mb_strlen($reference) < self::SHORTEST) {
            return collect();
        }
        $same = fn ($q) => $q->whereRaw('UPPER(TRIM(transaction_ref)) = ?', [$reference]);

        $receipts = Payment::with('enrollment.student')->tap($same)
            ->where('verification_status', 'verified')
            ->when($exceptPayment, fn ($q) => $q->where('id', '!=', $exceptPayment))
            ->get()
            ->map(fn (Payment $p) => [
                'student_id' => $p->enrollment?->student_id, 'waiting' => false,
                'text' => __('Receipt :r of :date for :name, :amount', [
                    'r' => $p->receipt_number, 'date' => $p->payment_date?->format('d/m/Y'),
                    'name' => $p->enrollment?->student?->full_name, 'amount' => format_amount((float) $p->amount),
                ]),
            ]);

        $sentIn = ParentPaymentSubmission::with('enrollment.student')->tap($same)
            ->where('status', 'pending')
            ->when($exceptSubmission, fn ($q) => $q->where('id', '!=', $exceptSubmission))
            ->get()
            ->map(fn (ParentPaymentSubmission $s) => [
                'student_id' => $s->enrollment?->student_id, 'waiting' => true,
                'text' => __('Another submission waiting for review, for :name, :amount', [
                    'name' => $s->enrollment?->student?->full_name, 'amount' => format_amount((float) $s->amount),
                ]),
            ]);

        return $receipts->toBase()->concat($sentIn)->values();
    }
}
