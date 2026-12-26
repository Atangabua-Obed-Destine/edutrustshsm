<?php

namespace App\Services\Activity\Tasks;

use App\Exceptions\AlreadyReviewed;
use App\Models\AcademicSession;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Services\ParentReceiptDecision;
use App\Support\ClosedMonth;
use App\Support\ScreenAccess;
use Illuminate\Support\Facades\Storage;

/**
 * "Check parents' receipts", a quick task in the staff activity bubble.
 *
 * The receipts parents sent, oldest first, one at a time: who, for what, how
 * much, the receipt itself beside the figures, and what approving it does to
 * what is owed. Approve says into which account the money came and is ticked
 * before anything is recorded; Refuse says why, and the parent sees it. Then
 * the next one.
 *
 * The decision is the Payment Submissions screen's own
 * (App\Services\ParentReceiptDecision).
 */
class CheckReceipts
{
    public function __construct(private ParentReceiptDecision $decision)
    {
    }

    public static function available(User $user): bool
    {
        return ScreenAccess::may($user, 'admin.activity.task.receipt.approve');
    }

    /** What is waiting, oldest first. */
    public function queue(): array
    {
        return ParentPaymentSubmission::where('status', 'pending')->oldest('id')->limit(50)->pluck('id')
            ->map(fn ($id) => ['id' => $id])->all();
    }

    /** One receipt in full: who, what for, the file, and what approving it does. */
    public function detail(ParentPaymentSubmission $submission, User $reader): array
    {
        $submission->loadMissing(['guardian', 'enrollment.student', 'enrollment.classSection', 'studentFee.feeCategory']);
        $year = AcademicSession::current();
        $plan = $this->decision->plan($submission);
        $path = (string) $submission->receipt_path;

        $warnings = [];
        if (! $submission->enrollment) {
            $warnings[] = __('The related enrollment no longer exists.');
        }
        if ($submission->studentFee && (float) $submission->studentFee->balance <= 0.005) {
            $warnings[] = __('The fee it was sent for is already paid.');
        }
        if ($month = ClosedMonth::of($submission->payment_date)) {
            $warnings[] = __(':month is closed: the payment will be dated today, and the date on the receipt kept in the note.', ['month' => $month]);
        }

        // What the reviewer has to say yes to. The save asks again by itself.
        $ask = [];
        if (($same = $this->decision->sameReference($submission))->isNotEmpty()) {
            $ask['reference_checked'] = __('This reference is already used: :uses. I checked the statement: this is a different payment.', ['uses' => $same->implode('; ')]);
        }
        if ($plan['credit'] >= 0.01) {
            $ask['accept_credit'] = __(':amount is more than is owed. The family agrees to keep it as credit.', ['amount' => format_currency($plan['credit'])]);
        }

        return [
            'id' => $submission->id,
            'pending' => $submission->isPending(),
            'who' => $submission->enrollment?->student?->full_name ?? __('Unknown'),
            'ident' => $submission->enrollment?->student?->student_id,
            'class' => $submission->enrollment?->classSection?->name,
            'parent' => $submission->guardian?->display_name,
            'amount' => (float) $submission->amount,
            'method' => Payment::methodLabel($submission->payment_method),
            'bank' => $submission->bank_name,
            'paid_on' => $submission->payment_date ? format_date($submission->payment_date) : null,
            'sent' => $submission->created_at ? format_date($submission->created_at, true) : null,
            'reference' => $submission->transaction_ref,
            'note' => $submission->notes,
            'lines' => array_map(fn (array $line) => [
                'title' => $line['fee']->feeCategory?->name ?? __('Fee'), 'year' => $line['fee']->yearInWords($year),
                'owed' => $line['balance_before'], 'after' => $line['balance_after'],
            ], $plan['lines']),
            'warnings' => $warnings,
            'ask' => (object) $ask,
            'file' => $path === '' ? null : [
                'url' => Storage::disk('local')->exists($path) ? private_file_url('parent-receipt', $submission, 'receipt_path') : null,
                'pdf' => str_ends_with(strtolower($path), '.pdf'),
            ],
            'may_refuse' => ScreenAccess::may($reader, 'admin.activity.task.receipt.reject'),
            'screen' => route('admin.parent-payments.show', $submission),
        ];
    }

    public static function accounts(): array
    {
        return PaymentAccount::active()->orderBy('title')->get(['id', 'title'])->map(fn ($a) => ['id' => $a->id, 'title' => $a->title])->all();
    }

    /** @return array{ok: bool, message: string} */
    public function approve(ParentPaymentSubmission $submission, array $answers, User $by): array
    {
        if (! $submission->enrollment) {
            return ['ok' => false, 'message' => __('The related enrollment no longer exists.')];
        }

        return $this->once(function () use ($submission, $answers, $by) {
            $payment = $this->decision->approve($submission, $answers, $by->id);

            return __('Payment approved and recorded. Receipt: :r', ['r' => $payment->receipt_number]);
        });
    }

    /** @return array{ok: bool, message: string} */
    public function reject(ParentPaymentSubmission $submission, string $why, User $by): array
    {
        return $this->once(function () use ($submission, $why, $by) {
            $this->decision->reject($submission, $why, $by->id);

            return __('Submission rejected. The parent will see your note.');
        });
    }

    private function once(\Closure $decide): array
    {
        try {
            return ['ok' => true, 'message' => $decide()];
        } catch (AlreadyReviewed) {
            return ['ok' => false, 'message' => __('This submission has already been reviewed.')];
        }
    }
}
