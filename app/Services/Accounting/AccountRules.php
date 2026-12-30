<?php

namespace App\Services\Accounting;

use App\Models\ChartOfAccount;
use Illuminate\Support\Facades\DB;

/**
 * What may be done to an account of the chart, and what it may be used for.
 * The same rules as paxhitestbed's AccountRules (its commit 9671883).
 *
 * An account's class, type and side decide where its money stands on the
 * statements. Changed after entries were posted, they moved the money of past
 * years from one statement to the other with no entry to show for it. So they
 * are free while the account is empty and fixed once it is not; the name can
 * always be corrected.
 */
class AccountRules
{
    /** The types an account of each class can have. Class 8 takes any. */
    private const TYPES = [
        1 => ['equity', 'liability'],
        2 => ['asset'],
        3 => ['asset'],
        4 => ['asset', 'liability'],
        5 => ['asset', 'liability'],
        6 => ['expense'],
        7 => ['revenue'],
    ];

    /** Where each kind of record may be booked, by class, beside its cash side. */
    private const BOOKED_TO = [
        'fee' => ['credit', [4, 7]],
        'income' => ['credit', [1, 4, 7]],
        'expense' => ['debit', [2, 3, 4, 6]],
        'payroll' => ['debit', [4, 6]],
    ];

    /** Mapping types here, by the kind of record they book. */
    private const KINDS = ['fee_payment' => 'fee', 'income' => 'income', 'expense' => 'expense'];

    /** Why an account cannot have this code, class and type together, or null. */
    public function shapeRefusal(string $code, int $class, string $type): ?string
    {
        if (ctype_digit(substr($code, 0, 1)) && (int) $code[0] !== $class) {
            return __('An account that begins with :digit belongs to class :digit, not class :class.', ['digit' => $code[0], 'class' => $class]);
        }
        if (isset(self::TYPES[$class]) && ! in_array($type, self::TYPES[$class], true)) {
            return __('An account of class :class is :types.', ['class' => $class, 'types' => implode(' / ', array_map(fn ($t) => __(ucfirst($t)), self::TYPES[$class]))]);
        }

        return null;
    }

    public function hasEntries(ChartOfAccount $account): bool
    {
        return DB::table('journal_entry_lines')->where('account_id', $account->id)->exists();
    }

    /**
     * Why these changes cannot be made to this account, or null.
     *
     * @param  array{account_code:string, class_number:int|string, account_type:string, account_category:string, normal_balance:string}  $new
     */
    public function changeRefusal(ChartOfAccount $account, array $new): ?string
    {
        $moved = (int) $new['class_number'] !== (int) $account->class_number
            || $new['account_type'] !== $account->account_type
            || $new['normal_balance'] !== $account->normal_balance
            || (string) $new['account_code'] !== (string) $account->account_code;
        // A heading that holds money may be made a detail account: that is the cure.
        $toHeading = $new['account_category'] !== $account->account_category && $new['account_category'] !== 'detail';

        if (($moved || $toHeading) && $this->hasEntries($account)) {
            return __('Nothing was changed: account :code already has entries, so its code, class, type and side stay as they are. Changing them would alter the results of past months without an entry. The name can be corrected; to move the money, create the right account and pass a journal entry between the two.', ['code' => $account->account_code]);
        }

        return $moved || $new['account_category'] !== $account->account_category
            ? $this->shapeRefusal((string) $new['account_code'], (int) $new['class_number'], (string) $new['account_type'])
            : null;
    }

    /** Why this account cannot be switched off, or null. */
    public function switchOffRefusal(ChartOfAccount $account): ?string
    {
        $balance = round((float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $account->id)->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->sum(DB::raw('l.debit - l.credit')), 2);
        if (abs($balance) >= 0.01) {
            return __('Account :code still holds :amount. Move it with a journal entry before switching the account off.', [
                'code' => $account->account_code,
                'amount' => format_amount(abs($balance)).' '.(\App\Models\SchoolSetting::current()?->money_name ?? 'FCFA'),
            ]);
        }

        $uses = [];
        if (DB::table('default_account_mappings')->where(fn ($q) => $q->where('debit_account_id', $account->id)->orWhere('credit_account_id', $account->id))->exists()) {
            $uses[] = __('the account mappings');
        }
        if (DB::table('payment_accounts')->where('chart_of_account_id', $account->id)->exists()) {
            $uses[] = __('a payment account');
        }
        if (DB::table('tax_settings')->where('liability_account_id', $account->id)->exists()) {
            $uses[] = __('the payroll taxes');
        }
        if (DB::table('fixed_asset_categories')->where(fn ($q) => $q->where('asset_account_id', $account->id)
            ->orWhere('depreciation_account_id', $account->id)->orWhere('accumulated_account_id', $account->id))->exists()) {
            $uses[] = __('an asset category');
        }

        return $uses ? __('Account :code is still used by :uses. Choose another account there first.', ['code' => $account->account_code, 'uses' => implode(', ', $uses)]) : null;
    }

    /**
     * Why records of this kind cannot be booked to these accounts, or null.
     * $kind: fee, income, expense or payroll, or a mapping type (fee_payment...).
     * Kinds without a rule (credits, refunds) are not judged.
     */
    public function bookingRefusal(string $kind, $debitId, $creditId): ?string
    {
        $kind = self::KINDS[$kind] ?? str_replace('_category', '', $kind);
        $rule = self::BOOKED_TO[$kind] ?? null;
        if (! $rule) {
            return null;
        }
        [$side, $classes] = $rule;
        $account = ChartOfAccount::find($side === 'debit' ? $debitId : $creditId);
        if (! $account) {
            return null;
        }
        $suppliers = $side === 'credit' && str_starts_with((string) $account->account_code, '40');
        if (in_array((int) $account->class_number, $classes, true) && ! $suppliers) {
            return null;
        }

        return $side === 'credit'
            ? __(':account cannot receive this money as income. Choose an income account (class 7), or a class 4 account for money held for others.', ['account' => $account->account_code.' '.$account->account_name])
            : __(':account cannot carry this cost. Choose an expense account (class 6), or class 2 for equipment and buildings.', ['account' => $account->account_code.' '.$account->account_name]);
    }
}
