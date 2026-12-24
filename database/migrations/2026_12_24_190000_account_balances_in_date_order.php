<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The balance shown beside each line of a cash box or bank was the balance
 * when the line was typed. A paper typed late, or a line taken out, left every
 * later line wrong. New lines now keep it in the order of the dates; this puts
 * the lines already there in the same order.
 *
 * What each account holds is not touched: the lines are worked back from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('payment_accounts')->get(['id', 'current_balance']) as $account) {
            $lines = DB::table('payment_account_transactions')->where('payment_account_id', $account->id)
                ->orderByDesc('transaction_date')->orderByDesc('id')
                ->get(['id', 'transaction_type', 'amount', 'balance_after']);

            $balance = (string) $account->current_balance;
            foreach ($lines as $line) {
                if (bccomp((string) $line->balance_after, $balance, 2) !== 0) {
                    DB::table('payment_account_transactions')->where('id', $line->id)->update(['balance_after' => $balance]);
                }
                $balance = $line->transaction_type === 'credit'
                    ? bcsub($balance, (string) $line->amount, 2)
                    : bcadd($balance, (string) $line->amount, 2);
            }
        }
    }

    public function down(): void
    {
        // The order the lines were typed in is not worth going back to.
    }
};
