<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\FeeDiscount;
use App\Models\FeeDiscountRequest;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Discounts: asked for by whoever keeps the fees, given by an administrator,
 * as refunds are (StudentCreditRefundService). What the family owes changes
 * when the discount is given, never when it is asked for.
 */
class FeeDiscounts
{
    /** An administrator gives a discount at once; everyone else asks for it. */
    public static function givesAlone(?User $user): bool
    {
        return $user !== null && $user->isAdmin() && $user->can('fee-discount.approve');
    }

    /**
     * What a discount would take off, fee by fee, as things stand.
     *
     * @param  array<string, mixed>  $terms  see FeeDiscountRequest::TERMS
     * @return array{off: Collection<int, array{fee: StudentFee, amount: float}>, shares: array<int, float>|null, problem: string|null}
     */
    public function effect(array $terms, bool $lock = false): array
    {
        $fees = StudentFee::with('feeCategory')->where('student_enrollment_id', $terms['student_enrollment_id'])
            ->when($terms['apply_to'] === 'specific_category', fn ($q) => $q->where('fee_category_id', $terms['fee_category_id']), fn ($q) => $q->where('full_price', false))
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();

        // One sum off the whole bill is one sum, not that much off every fee.
        $shares = null;
        $problem = null;
        if ($terms['discount_type'] === 'fixed' && $terms['apply_to'] === 'all_fees') {
            $sum = round((float) $terms['value'], 0);
            [$shares, $over] = FeeDiscount::shareOut($sum, $fees);
            if ($over > 0) {
                $problem = __('This pupil has :left left to pay, less than the discount. Give a smaller sum; what was already paid can be given back as a refund.', ['left' => format_amount($sum - $over).' FCFA']);
            }
        }

        $discount = new FeeDiscount(collect($terms)->only(FeeDiscountRequest::TERMS)->all());
        $off = collect();
        foreach ($fees as $fee) {
            $amount = $shares === null ? $discount->amountOn((float) $fee->original_amount) : ($shares[$fee->id] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            // A discount that would bring a fee below what has already been
            // paid used to floor the balance at zero and the family's excess
            // vanished. The excess has to go back as a credit, which is a
            // deliberate act, not a side effect.
            if ($shares === null && (float) $fee->net_amount - $amount < (float) $fee->paid_amount - 0.5) {
                $problem ??= __('This discount would bring :fee below the :paid already paid. Record the refund or credit for the difference first, then apply a smaller discount.', [
                    'fee' => $fee->feeCategory?->name ?? __('a fee'),
                    'paid' => number_format((float) $fee->paid_amount),
                ]);
            }
            $off->push(['fee' => $fee, 'amount' => $amount]);
        }

        return ['off' => $off, 'shares' => $shares, 'problem' => $problem];
    }

    /** Said when a discount is on a fee the pupil does not have: before it is given, and after. */
    public static function nothingComesOff(bool $given): string
    {
        return $given
            ? __('The discount is recorded, but nothing comes off now: this pupil has no such fee. It will be taken off if the fee is billed later.')
            : __('Nothing would come off now: this pupil has no such fee. Once approved, the discount is taken off if the fee is billed later.');
    }

    /**
     * @param  array<string, mixed>  $terms
     * @return list<string> what came off each fee, in words
     *
     * @throws RuntimeException when the discount cannot be given
     */
    public function give(array $terms, ?FeeDiscountRequest $request = null): array
    {
        return DB::transaction(function () use ($terms, $request) {
            // The enrolment first, as a payment takes it (PaymentRecorder):
            // the two then wait for each other instead of ending in a deadlock.
            StudentEnrollment::whereKey($terms['student_enrollment_id'])->lockForUpdate()->value('id');

            // Given directly while somebody's request for the same pupil
            // waits, the pupil got both: the request stayed open to approve.
            $waiting = $request ? null : FeeDiscountRequest::waiting()->where('student_enrollment_id', $terms['student_enrollment_id'])->oldest('id')->first();
            if ($waiting) {
                throw new RuntimeException(__('A request for this pupil is waiting (:what): approve or refuse it first.', ['what' => $waiting->inWords()]));
            }

            $effect = $this->effect($terms, lock: true);
            if ($effect['problem']) {
                throw new RuntimeException($effect['problem']);
            }

            $discount = FeeDiscount::create(collect($terms)->only(FeeDiscountRequest::TERMS)->all() + [
                'approved_by' => auth()->id(), 'shares' => $effect['shares'],
            ]);
            foreach ($effect['off'] as ['fee' => $fee, 'amount' => $amount]) {
                $fee->discount_amount = $fee->discount_amount + $amount;
                $fee->recalculate()->save();
            }
            $request?->update(['fee_discount_id' => $discount->id]);

            return $effect['off']->map(fn ($o) => __(':amount off :fee', ['amount' => format_amount($o['amount']), 'fee' => $o['fee']->feeCategory?->name]))->all();
        }, attempts: 3); // a payment for the same pupil at the same second: MySQL undoes one, which starts again
    }

    /**
     * @param  array<string, mixed>  $terms
     *
     * @throws RuntimeException when it could not be given, or is already asked for
     */
    public function ask(array $terms): FeeDiscountRequest
    {
        return DB::transaction(function () use ($terms) {
            StudentEnrollment::whereKey($terms['student_enrollment_id'])->lockForUpdate()->value('id');   // as give() does

            // Said now rather than to the administrator later.
            if ($problem = $this->effect($terms, lock: true)['problem']) {
                throw new RuntimeException($problem);
            }

            // The very same discount, for the same reason, is held already.
            // Another one on the same fees may be right: a scholarship and a
            // sibling discount, both on all fees.
            $held = FeeDiscount::where('student_enrollment_id', $terms['student_enrollment_id'])
                ->where('apply_to', $terms['apply_to'])->where('fee_category_id', $terms['fee_category_id'] ?? null)
                ->where('discount_type', $terms['discount_type'])->where('value', round((float) $terms['value'], 2))->where('reason', $terms['reason'])->first();
            if ($held) {
                throw new RuntimeException(__('This pupil already has this discount (:what, given on :date). Nothing was sent.', ['what' => $held->inWords(), 'date' => $held->created_at->format('d/m/Y')]));
            }

            $waiting = FeeDiscountRequest::waiting()->where('student_enrollment_id', $terms['student_enrollment_id'])
                ->where('apply_to', $terms['apply_to'])->where('fee_category_id', $terms['fee_category_id'] ?? null)->first();
            if ($waiting) {
                throw new RuntimeException(__('A discount for this pupil on the same fees is already waiting for approval (:what). Withdraw it first to ask for another.', ['what' => $waiting->inWords()]));
            }

            return FeeDiscountRequest::create(collect($terms)->only(FeeDiscountRequest::TERMS)->all() + [
                'status' => FeeDiscountRequest::REQUESTED, 'requested_by' => auth()->id(),
            ]);
        }, attempts: 3);
    }

    /** @return list<string> what came off each fee, in words */
    public function approve(FeeDiscountRequest $request): array
    {
        return DB::transaction(function () use ($request) {
            $request = $this->open($request);

            // Whoever asked does not also say yes, except a head who runs the
            // school alone; that is marked so that it can be found.
            $own = $request->requested_by && (int) $request->requested_by === (int) auth()->id();
            if ($own && ! auth()->user()?->isAdmin()) {
                throw new RuntimeException(__('You asked for this discount: someone else approves it.'));
            }

            $given = $this->give($request->only(FeeDiscountRequest::TERMS), $request);
            $request->update(['status' => FeeDiscountRequest::APPROVED, 'reviewed_by' => auth()->id(), 'reviewed_at' => now()]);
            if ($own) {
                AuditLog::log('approved_own_discount', FeeDiscountRequest::class, $request->id, null, ['what' => $request->inWords()]);
            }

            return $given;
        }, attempts: 3);
    }

    public function reject(FeeDiscountRequest $request, string $reason): void
    {
        DB::transaction(fn () => $this->open($request)->update([
            'status' => FeeDiscountRequest::REJECTED, 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'rejection_reason' => trim($reason),
        ]));
    }

    /** Taken back by the person who asked, before anyone answered. */
    public function withdraw(FeeDiscountRequest $request): void
    {
        DB::transaction(function () use ($request) {
            $request = $this->open($request);
            if ((int) $request->requested_by !== (int) auth()->id()) {
                throw new RuntimeException(__('Only the person who asked for this discount can withdraw it.'));
            }
            $request->delete();
        });
    }

    /** Two people answering at once: the second is told, and nothing is given twice. */
    private function open(FeeDiscountRequest $request): FeeDiscountRequest
    {
        $request = FeeDiscountRequest::whereKey($request->getKey())->lockForUpdate()->first();
        if (! $request || $request->status !== FeeDiscountRequest::REQUESTED) {
            throw new RuntimeException(match ($request?->status) {
                null => __('This request was taken back by the person who asked.'),
                FeeDiscountRequest::APPROVED => __('This request has already been approved.'),
                default => __('This request has already been refused.'),
            });
        }

        return $request;
    }
}
