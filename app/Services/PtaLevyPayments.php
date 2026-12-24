<?php

namespace App\Services;

use App\Models\PaymentAccountTransaction;
use App\Models\PtaLevy;
use App\Models\PtaLevyPayment;
use App\Models\Student;
use App\Models\User;
use App\Support\ClosedMonth;
use App\Support\NextNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money received for a PTA levy, and money given back (round 4, M14).
 *
 * The PTA has its own purse: what it keeps is listed here and touches nothing
 * else. When the money goes into the school's accounts it is also an income
 * of the school, written by the one income recorder, so the cash box, the
 * ledger and the budget sheet follow. The two are made and undone together.
 */
class PtaLevyPayments
{
    public function __construct(private IncomeExpenseRecorder $recorder, private PaymentAccountService $accounts)
    {
    }

    /**
     * @param  array{amount: float|string, payment_date: string, payment_method: string, reference?: ?string, into: string, payment_account_id?: ?int, category_id?: ?int}  $data
     */
    public function record(PtaLevy $levy, Student $student, array $data, User $by): PtaLevyPayment
    {
        $school = $data['into'] === 'school';
        if ($school) {
            ClosedMonth::refuseNew($data['payment_date']);
        }

        return DB::transaction(function () use ($levy, $student, $data, $by, $school) {
            // Two people recording for one pupil: the second counts the first.
            $levy = PtaLevy::whereKey($levy->id)->lockForUpdate()->firstOrFail();
            $left = $levy->leftFor($student->id);
            if ((float) $data['amount'] > $left) {
                throw ValidationException::withMessages(['amount' => $left > 0
                    ? __('Only :left is left to pay for :name.', ['left' => format_amount($left), 'name' => $student->full_name])
                    : __(':name has already paid all of this levy.', ['name' => $student->full_name])]);
            }

            $receipt = 'PTA-'.str_pad((string) NextNumber::take('receipt:PTA', fn () => NextNumber::highest(
                PtaLevyPayment::withoutGlobalScopes(), 'receipt_ref', 'PTA-'
            )), 6, '0', STR_PAD_LEFT);

            $income = $school ? $this->recorder->recordIncome([
                'category_id' => $data['category_id'],
                'title' => mb_substr($levy->title().': '.$student->full_name, 0, 191),
                'invoice_id' => $receipt,
                'amount' => $data['amount'],
                'date' => $data['payment_date'],
                'reference' => $data['reference'] ?? null,
                'payment_method' => $data['payment_method'],
                'payment_account_id' => $data['payment_account_id'],
            ], $by->id) : null;

            return PtaLevyPayment::create([
                'branch_id' => $levy->branch_id,
                'pta_levy_id' => $levy->id,
                'student_id' => $student->id,
                'guardian_id' => $student->guardian_id,
                'amount_paid' => $data['amount'],
                'payment_date' => $data['payment_date'],
                'payment_method' => $data['payment_method'],
                'reference' => $data['reference'] ?? null,
                'receipt_ref' => $receipt,
                'income_id' => $income?->id,
                'status' => 'verified',
                'verified_by' => $by->id,
                'verified_at' => now(),
            ]);
        });
    }

    /** The payment no longer counts, and the school's income goes with it. */
    public function takeBack(PtaLevyPayment $payment, string $reason, User $by): void
    {
        DB::transaction(function () use ($payment, $reason, $by) {
            $payment = PtaLevyPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($income = $payment->income) {
                $income->delete();   // refused by itself when its month is closed
                $this->accounts->reverseFor(PaymentAccountTransaction::REF_INCOME, $income->id);
            }
            $payment->update(['taken_back_reason' => $reason, 'taken_back_by' => $by->id]);
            $payment->delete();
        });
    }
}
