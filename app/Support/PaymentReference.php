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
 * the approval of what parents send in. Compared on its letters and digits
 * alone (reference_key), because the same message is typed with dots, with
 * spaces or with "ID" in front of it.
 */
class PaymentReference
{
    /** Shorter than this is not a reference. */
    public const SHORTEST = 4;

    /** The reference as it is compared: letters and digits, without its label. */
    public static function key(?string $reference): ?string
    {
        $text = mb_strtoupper(trim((string) $reference));
        $label = '/^(?:(?:TRANSACTION|TXN|TRX|REFERENCE|R[EÉ]F[EÉ]RENCE|R[EÉ]F|ID|NO?)(?:[^\p{L}\p{N}]+|(?=\d)))+/u';
        $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', (string) preg_replace($label, '', $text));

        return $key === '' ? null : mb_substr($key, 0, 120);
    }

    public static function isOne(?string $reference): bool
    {
        return self::whyNot($reference) === null;
    }

    /**
     * Why what was typed cannot be a reference, or null when it can. "momo",
     * "0000", the date and a phone number are what people type to get past the
     * box; the same phone number would then stop the next payment of the same
     * family.
     */
    public static function whyNot(?string $reference): ?string
    {
        $key = (string) self::key($reference);
        $typed = ['typed' => trim((string) $reference)];

        return match (true) {
            preg_match('/^(?:(?:00)?237)?6\d{8}$/', $key) === 1 => __('":typed" looks like a phone number. Enter the transaction ID in the mobile-money message, or the number on the bank slip.', $typed),
            preg_match('#^\s*(?:\d{1,2}[/. -]\d{1,2}[/. -]\d{2,4}|\d{4}[/. -]\d{1,2}[/. -]\d{1,2})\s*$#', (string) $reference) === 1 => __('":typed" is a date. Enter the transaction ID in the mobile-money message, or the number on the bank slip.', $typed),
            mb_strlen($key) < self::SHORTEST, preg_match('/[1-9]/', $key) !== 1, preg_match('/^(.)\1+$/u', $key) === 1 => __('":typed" is not a reference. Enter the transaction ID in the mobile-money message, or the number on the bank slip.', $typed),
            default => null,
        };
    }

    /**
     * @return Collection<int, array{student_id: ?int, waiting: bool, text: string}>
     */
    public static function uses(?string $reference, ?int $exceptPayment = null, ?int $exceptSubmission = null): Collection
    {
        if (! self::isOne($reference)) {
            return collect();
        }
        $same = fn ($q) => $q->where('reference_key', self::key($reference));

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
