<?php

namespace App\Services\Accounting;

use App\Models\DefaultAccountMapping;
use App\Models\FeeCategory;
use App\Models\FiscalYear;
use App\Models\PaymentAccount;

/**
 * Whether money taken today reaches the accounts (round 4, M17).
 *
 * A new school took its first fees with no fiscal year and no mapping. Every
 * receipt was right and none of it was in the books, and only Configuration
 * Health, a screen the bursar does not open, said so.
 */
class BooksReady
{
    /** @return list<string> what is still missing, in words; empty when the books follow */
    public static function missing(): array
    {
        $missing = [];
        if (! FiscalYear::forDate(today()->toDateString())) {
            $missing[] = __('there is no fiscal year for today');
        }
        $mapped = DefaultAccountMapping::where('mapping_type', 'fee_payment')->where('status', 'active')
            ->whereNotNull('category_id')->whereNotNull('debit_account_id')->whereNotNull('credit_account_id')->pluck('category_id');
        $fees = FeeCategory::where('is_active', true)->whereNotIn('id', $mapped)->orderBy('name')->pluck('name');
        if ($fees->isNotEmpty()) {
            $missing[] = trans_choice('{1} this fee has no ledger account: :names|[2,*] these fees have no ledger account: :names', $fees->count(), [
                'names' => $fees->take(5)->implode(', ').($fees->count() > 5 ? ', …' : ''),
            ]);
        }
        if (! PaymentAccount::active()->exists()) {
            $missing[] = __('there is no cash box or bank account to put it in');
        }

        return $missing;
    }
}
