<?php

namespace App\Services;

use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use RuntimeException;

/**
 * Centralises the atomic balance mechanics for payment accounts: applying a
 * credit/debit transaction (with a balance_after snapshot) and reversing one.
 *
 * Callers are responsible for wrapping multi-step operations in a single
 * DB::transaction(); these helpers only mutate the account + ledger and assume
 * they run inside one.
 */
class PaymentAccountService
{
    /**
     * Money IN: increase the account balance and record a credit transaction.
     *
     * @param array{transaction_date?:mixed,title?:string,description?:string,reference_type?:string,reference_id?:int,payment_method?:string,payment_reference?:string,attach?:string} $meta
     */
    public function credit(PaymentAccount $account, $amount, array $meta = []): PaymentAccountTransaction
    {
        $this->hold($account);

        return $this->writeTransaction($account, 'credit', $amount, $meta);
    }

    /**
     * Money OUT: decrease the account balance and record a debit transaction.
     * Guards against overdrawing unless $guard is false.
     */
    public function debit(PaymentAccount $account, $amount, array $meta = [], bool $guard = true): PaymentAccountTransaction
    {
        $this->hold($account);

        if ($guard && bccomp((string) $account->current_balance, (string) $amount, 2) < 0) {
            throw new RuntimeException(__('Insufficient balance in ":account". Available: :balance', [
                'account' => $account->title, 'balance' => format_amount($account->current_balance),
            ]));
        }

        return $this->writeTransaction($account, 'debit', $amount, $meta);
    }

    /**
     * Undo a transaction's effect on its account balance and delete the row.
     * (credit reverses by subtracting; debit reverses by adding.)
     */
    public function reverseTransaction(PaymentAccountTransaction $txn): void
    {
        $account = $txn->paymentAccount;

        if ($account) {
            $this->hold($account);
            $back = $txn->transaction_type === 'credit' ? bcsub('0', (string) $txn->amount, 2) : (string) $txn->amount;

            $txn->laterOnTheAccount()->increment('balance_after', $back);
            $account->update(['current_balance' => bcadd((string) $account->current_balance, $back, 2)]);
        }

        $txn->delete();
    }

    /**
     * Reverse any existing transaction(s) that point at a given source record,
     * then return how many were reversed. Used by income/expense update/delete
     * to keep the cash ledger in sync (no drift).
     */
    public function reverseFor(string $referenceType, int $referenceId): int
    {
        $txns = PaymentAccountTransaction::where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->get();

        foreach ($txns as $txn) {
            $this->reverseTransaction($txn);
        }

        return $txns->count();
    }

    /**
     * Take the account for the length of the caller's transaction, at the
     * balance it has now. Two people paying into or out of one cash box at the
     * same moment would otherwise both start from the same balance, and one of
     * the two amounts would be lost from it.
     */
    private function hold(PaymentAccount $account): void
    {
        $now = PaymentAccount::withoutGlobalScopes()->whereKey($account->getKey())->lockForUpdate()->value('current_balance');

        if ($now !== null) {
            $account->current_balance = $now;
            $account->syncOriginalAttribute('current_balance');
        }
    }

    /**
     * Write the line, and move the account's balance and the balance shown on
     * every line dated after this one. A paper typed late takes its place by
     * its date, so a statement reads down the page like a bank's.
     */
    private function writeTransaction(PaymentAccount $account, string $type, $amount, array $meta): PaymentAccountTransaction
    {
        $signed = $type === 'credit' ? (string) $amount : bcsub('0', (string) $amount, 2);

        // The cash book goes with the ledger: what falls in a closed month is
        // filed today by both, and the line says the date of the paper.
        [$date, $moved] = \App\Models\JournalEntry::fileDate((string) ($meta['transaction_date'] ?? now()->toDateString()));
        if ($moved) {
            $meta['description'] = trim(($meta['description'] ?? '').' '.__('(dated :date, in a month that is closed)', ['date' => format_date($meta['transaction_date'])]));
        }

        $txn = new PaymentAccountTransaction([
            'payment_account_id' => $account->id,
            'transaction_type'   => $type,
            'amount'             => $amount,
            'transaction_date'   => $date,
            // A line written with a description only takes it as its title,
            // so lists and searches that read the title have words to show.
            'title'              => mb_substr((string) ($meta['title'] ?? $meta['description'] ?? ''), 0, 255) ?: null,
            'description'        => $meta['description'] ?? null,
            'reference_type'     => $meta['reference_type'] ?? null,
            'reference_id'       => $meta['reference_id'] ?? null,
            'reason'             => $meta['reason'] ?? null,
            'chart_of_account_id' => $meta['chart_of_account_id'] ?? null,
            'payment_method'     => $meta['payment_method'] ?? null,
            'payment_reference'  => $meta['payment_reference'] ?? null,
            'attach'             => $meta['attach'] ?? null,
            'created_by'         => auth()->id(),
        ]);

        $later = PaymentAccountTransaction::laterThan($account->id, $txn->transaction_date);
        $balance = bcadd((string) $account->current_balance, $signed, 2);
        $txn->balance_after = bcsub($balance, PaymentAccountTransaction::net(clone $later), 2);
        $later->increment('balance_after', $signed);
        $txn->save();

        $account->update(['current_balance' => $balance]);

        return $txn;
    }
}
