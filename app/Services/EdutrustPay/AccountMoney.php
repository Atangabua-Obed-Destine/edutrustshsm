<?php

namespace App\Services\EdutrustPay;

use App\Models\PaymentAccountTransaction;
use App\Support\MoneyReason;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Money put into, or taken out of, a cash box or bank by hand, and what it was.
 *
 * Most of it is neither income nor spending: what the owner puts in or takes
 * out, a loan, what an account held when it was opened. It travels as "other",
 * which the console keeps apart, under a heading that says which it is.
 *
 * What the bank charged and what was found missing or left over at a count are
 * a cost or an income of the school: they go to class 6 or 7 of its books, and
 * travel as spending or income.
 */
final class AccountMoney
{
    /**
     * @param  iterable<int>  $ids  of payment_account_transactions
     * @return array<int, array{kind: 'income'|'expense'|'other', heading: string}>
     */
    public static function read(iterable $ids): array
    {
        return self::rows()->whereIn('t.id', collect($ids)->all())->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => ['kind' => self::kind($row), 'heading' => self::heading($row)]])
            ->all();
    }

    /**
     * The part of it that is income or spending between two dates. It is on no
     * line of the budget sheet, whatever the lines.
     *
     * @return array{income: float, expenditure: float}
     */
    public static function earnedAndSpent(string $from, string $to): array
    {
        $sums = ['income' => 0.0, 'expenditure' => 0.0];

        foreach (self::rows()->whereDate('t.transaction_date', '>=', $from)->whereDate('t.transaction_date', '<=', $to)->get() as $row) {
            $signed = $row->transaction_type === 'credit' ? (float) $row->amount : -(float) $row->amount;

            match (self::kind($row)) {
                'income' => $sums['income'] += $signed,
                'expense' => $sums['expenditure'] -= $signed,
                default => null,
            };
        }

        return $sums;
    }

    private static function rows(): Builder
    {
        return DB::table('payment_account_transactions as t')
            ->leftJoin('chart_of_accounts as c', 'c.id', '=', 't.chart_of_account_id')
            ->where(fn ($q) => $q->whereNull('t.reference_type')->orWhereNotIn('t.reference_type', PaymentAccountTransaction::LINKED_REFS))
            ->select('t.id', 't.transaction_type', 't.amount', 't.reason', 'c.account_code', 'c.account_name');
    }

    /** By the account of the books it went to; by its reason when the box is not in the books. */
    private static function kind(object $row): string
    {
        $code = $row->account_code ?? self::reason($row)[1] ?? '';

        return match (substr((string) $code, 0, 1)) {
            '6' => 'expense',
            '7' => 'income',
            default => 'other',
        };
    }

    private static function heading(object $row): string
    {
        $in = $row->transaction_type === 'credit';

        return match (true) {
            $row->reason === MoneyReason::BOOK_ONLY => __('Correction of the book of an account'),
            $row->reason !== null && $row->reason !== 'other' && self::reason($row) !== null => MoneyReason::label($row->reason, $in),
            filled($row->account_name) => (string) $row->account_name,
            $in => __('Money put into an account, reason not given'),
            default => __('Money taken out of an account, reason not given'),
        };
    }

    /** @return array{0: string, 1: ?string}|null */
    private static function reason(object $row): ?array
    {
        return MoneyReason::of($row->transaction_type === 'credit')[$row->reason ?? ''] ?? null;
    }
}
