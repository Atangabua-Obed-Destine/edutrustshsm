<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Money a cash box or bank already held when it was opened here is written
 * in its cash book, but not in the ledger: nothing else put it there. This
 * prepares the entry that does, as a draft for the accountant to check and
 * post (DR the box's ledger account, CR opening capital), once per box.
 */
class OpeningEntries
{
    /** journal_entries.reference_type for a payment account's opening entry. */
    public const REF_PAYMENT_ACCOUNT = 'payment_account_opening';

    /** The opening entry already prepared for a box, if any (not reversed). */
    public function forPaymentAccount(PaymentAccount $account): ?JournalEntry
    {
        return JournalEntry::where('reference_type', self::REF_PAYMENT_ACCOUNT)
            ->where('reference_id', $account->id)->where('is_reversed', false)->first();
    }

    /** The line that opened the box with money in it. */
    public function openingLine(PaymentAccount $account): ?PaymentAccountTransaction
    {
        return $account->transactions()
            ->where('reference_type', PaymentAccountTransaction::REF_DEPOSIT)
            ->where('title', PaymentAccountTransaction::OPENING_TITLE)
            ->orderBy('transaction_date')->orderBy('id')->first();
    }

    /** True when the box opened with money that no entry has put in the ledger yet. */
    public function needed(PaymentAccount $account): bool
    {
        return (float) $account->opening_balance > 0 && ! $this->forPaymentAccount($account);
    }

    public function preparePaymentAccount(PaymentAccount $account, ?int $userId = null): JournalEntry
    {
        if ($existing = $this->forPaymentAccount($account)) {
            return $existing;
        }

        $line = $this->openingLine($account);
        $amount = round((float) ($line->amount ?? $account->opening_balance), 2);
        if ($amount <= 0) {
            throw new RuntimeException(__('This account was opened with nothing in it, so it needs no opening entry.'));
        }

        $ledger = $account->chart_of_account_id ? ChartOfAccount::find($account->chart_of_account_id) : null;
        if (! $ledger) {
            throw new RuntimeException(__('Link this account to its account in the books first (571 cash, 521 bank...): the opening entry goes there.'));
        }

        // Dated the day the balance was counted, or the first day of these
        // books when it was counted before them.
        $date = Carbon::parse($line->transaction_date ?? now())->toDateString();
        $start = FiscalYear::min('start_date');
        if ($start && $date < Carbon::parse($start)->toDateString()) {
            $date = Carbon::parse($start)->toDateString();
        }

        $capital = $this->capitalAccount();

        return DB::transaction(function () use ($account, $amount, $ledger, $capital, $date, $userId) {
            $entry = JournalEntry::create([
                'entry_number' => JournalEntry::generateEntryNumber($date),
                'entry_date' => $date,
                'fiscal_year_id' => FiscalYear::forDate($date)?->id,
                'accounting_period_id' => AccountingPeriod::forDate($date)?->id,
                'journal_type' => 'opening',
                'reference_type' => self::REF_PAYMENT_ACCOUNT,
                'reference_id' => $account->id,
                'description' => __('Opening balance of :account', ['account' => $account->title]),
                'is_posted' => false,
                'is_system_generated' => false,
                'created_by' => $userId ?? auth()->id(),
            ]);
            $entry->lines()->create(['account_id' => $ledger->id, 'line_number' => 1, 'debit' => $amount, 'credit' => 0,
                'description' => __('Money held when the account was opened')]);
            $entry->lines()->create(['account_id' => $capital->id, 'line_number' => 2, 'debit' => 0, 'credit' => $amount,
                'description' => __('Opening balance')]);
            $entry->recalcTotals();

            AuditLog::log('opening_entry_prepared', PaymentAccount::class, $account->id, null, ['entry' => $entry->entry_number]);

            return $entry->fresh('lines');
        });
    }

    /** Opening capital: 121 (retained earnings brought forward), else 12, 101, 10. */
    private function capitalAccount(): ChartOfAccount
    {
        foreach (['121', '12', '101', '10'] as $prefix) {
            $account = ChartOfAccount::postable()->where('account_code', 'like', $prefix.'%')->orderBy('account_code')->first();
            if ($account) {
                return $account;
            }
        }

        throw new RuntimeException(__('The :account account is missing from the chart of accounts.', ['account' => __('Capital')]));
    }
}
