<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Payroll;
use App\Models\TransactionMapping;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The single HR→GL bridge. Paying a payslip posts one balanced OHADA entry;
 * un-paying reverses it. Follows paxhitestbed (the school's choice,
 * 2026-11-23):
 *
 *   DR 661 Salaries             gross + deductions owed to others + loan repayments
 *   DR 664 Employer charges     employer tax
 *      CR each authority        its taxes, from the payslip's tax lines
 *                               (State 447, CNPS 431...; per tax setting)
 *      CR deduction accounts    union dues, cooperative... (per deduction type)
 *      CR 425 Staff advances    loan / advance instalments repaid
 *      CR cash or bank          net pay
 *
 * A deduction with no account of its own simply lowers the salary cost (the
 * staff member earned less), so it is in neither column.
 */
class PayrollAccountingService
{
    public function createPayrollJournalEntry(Payroll $payroll): ?JournalEntry
    {
        // Idempotent: skip if already actively mapped.
        $existing = TransactionMapping::where('transaction_type', 'payroll')
            ->where('transaction_id', $payroll->id)->first();
        if ($existing && $existing->status === 'active') {
            return $existing->journalEntry;
        }

        $payroll->loadMissing(['details', 'taxLines']);

        $salaryExpense = $this->account(['661', '66', '6']);
        $employerCharges = $this->account(['664', '641', '661']);
        // Never a bare "44", nor 443: in SYSCOHADA those are VAT (paxhitestbed gotcha).
        $statePayable = $this->account(['447', \App\Console\Commands\ChartSyscohada::current('441')]);
        $socialPayable = $this->account(['431']) ?? $statePayable;
        $advances = $this->account([\App\Console\Commands\ChartSyscohada::current('425')]);
        $cash = $this->cashAccount($payroll);

        if (! $salaryExpense || ! $cash || ((float) $payroll->tax + (float) $payroll->employer_tax > 0 && ! $statePayable)) {
            throw new RuntimeException(__('Payroll accounts are not configured in the Chart of Accounts (need salary expense, tax payable, cash/bank).'));
        }

        // Deductions that are owed to someone: credited to them.
        $owed = [];
        foreach ($payroll->details->where('status', 0) as $d) {
            $accountId = $d->staff_loan_id ? $advances?->id : $d->liability_account_id;
            if ($accountId) {
                $owed[$accountId] = round(($owed[$accountId] ?? 0) + (float) $d->amount, 2);
            }
        }
        $postedDeductions = round(array_sum($owed), 2);

        $date = ($payroll->pay_date ?? now())->toDateString();
        $name = $payroll->user?->full_name ?? '';

        $lines = [
            ['account' => $salaryExpense, 'debit' => round((float) $payroll->gross_salary + $postedDeductions, 2), 'credit' => 0, 'desc' => 'Gross salary'],
            ['account' => $employerCharges ?? $salaryExpense, 'debit' => $payroll->employer_tax, 'credit' => 0, 'desc' => 'Employer charges'],
        ];
        foreach ($this->withholdings($payroll, $statePayable, $socialPayable) as $w) {
            $lines[] = ['account' => $w['account'], 'debit' => 0, 'credit' => $w['amount'], 'desc' => 'Withheld: '.$w['account']->account_name.' - '.$name];
        }
        foreach ($owed as $accountId => $amount) {
            $account = ChartOfAccount::find($accountId);
            $lines[] = ['account' => $account, 'debit' => 0, 'credit' => $amount, 'desc' => ($account?->id === $advances?->id ? 'Loan repayment' : 'Deduction owed').' - '.$name];
        }
        $lines[] = ['account' => $cash, 'debit' => 0, 'credit' => $payroll->net_salary, 'desc' => 'Net salary paid'];

        return DB::transaction(function () use ($payroll, $salaryExpense, $cash, $date, $lines) {
            // post() refuses an unbalanced entry: no balancing plug that
            // would hide a wrong figure (paxhitestbed gotcha).
            $entry = $this->buildEntry($payroll, $date, $lines);

            TransactionMapping::updateOrCreate(
                ['transaction_type' => 'payroll', 'transaction_id' => $payroll->id],
                [
                    'debit_account_id' => $salaryExpense->id,
                    'credit_account_id' => $cash->id,
                    'amount' => $entry->fresh()->total_debit,
                    'journal_entry_id' => $entry->id,
                    'status' => 'active',
                ]
            );

            return $entry;
        });
    }

    /**
     * Taxes withheld, one credit per authority, from the payslip's tax lines.
     * Payslips saved before tax lines existed (or whose lines no longer add
     * up) fall back to one State line for the employee's tax and one CNPS
     * line for the employer's.
     *
     * @return array<int, array{account: ChartOfAccount, amount: float}>
     */
    private function withholdings(Payroll $payroll, ?ChartOfAccount $state, ?ChartOfAccount $social): array
    {
        $sides = $this->sides($payroll, $state, $social);

        $total = [];
        foreach ($sides as $amounts) {
            foreach ($amounts as $accountId => $amount) {
                $total[$accountId] = round(($total[$accountId] ?? 0) + $amount, 2);
            }
        }

        return collect($total)
            ->map(fn ($amount, $accountId) => ['account' => ChartOfAccount::find($accountId), 'amount' => $amount])
            ->filter(fn ($w) => $w['account'] && $w['amount'] > 0.004)
            ->values()->all();
    }

    /**
     * What a payslip owes each authority, employee and employer apart, as
     * its payroll entry credits them: account id => [employee, employer].
     * For the tax remittance page and the declaration made from it.
     *
     * @return array<int, array{employee: float, employer: float}>
     */
    public function authoritySplit(Payroll $payroll): array
    {
        $payroll->loadMissing('taxLines');
        $state = $this->account(['447', \App\Console\Commands\ChartSyscohada::current('441')]);
        $social = $this->account(['431']) ?? $state;

        $split = [];
        foreach ($this->sides($payroll, $state, $social) as $side => $amounts) {
            foreach ($amounts as $accountId => $amount) {
                $split[$accountId] ??= ['employee' => 0.0, 'employer' => 0.0];
                $split[$accountId][$side] = round($split[$accountId][$side] + $amount, 2);
            }
        }

        return $split;
    }

    /**
     * Each side of a payslip's tax (employee, employer) per authority
     * account. From its tax lines, rounded back to the payslip's own figures
     * on the largest line of each side; payslips saved before tax lines
     * existed (or whose lines no longer add up) put the employee's tax on
     * the State and the employer's on the CNPS.
     *
     * @return array{employee: array<int, float>, employer: array<int, float>}
     */
    private function sides(Payroll $payroll, ?ChartOfAccount $state, ?ChartOfAccount $social): array
    {
        $tax = round((float) $payroll->tax, 2);
        $employer = round((float) $payroll->employer_tax, 2);
        $lines = $payroll->taxLines;

        $fromLines = $lines->isNotEmpty()
            && abs(($tax + $employer) - (float) $lines->sum(fn ($l) => (float) $l->employee_amount + (float) $l->employer_amount)) <= 0.51;

        if (! $fromLines) {
            return [
                'employee' => $state && $tax > 0.004 ? [$state->id => $tax] : [],
                'employer' => $social && $employer > 0.004 ? [$social->id => $employer] : [],
            ];
        }

        $sides = ['employee' => [], 'employer' => []];
        foreach ($lines as $l) {
            $sides['employee'][$l->liability_account_id ?: $state?->id] = ($sides['employee'][$l->liability_account_id ?: $state?->id] ?? 0) + (float) $l->employee_amount;
            $sides['employer'][$l->liability_account_id ?: $social?->id] = ($sides['employer'][$l->liability_account_id ?: $social?->id] ?? 0) + (float) $l->employer_amount;
        }
        foreach (['employee' => $tax, 'employer' => $employer] as $side => $target) {
            $sides[$side] = array_filter(array_map(fn ($v) => round($v, 2), $sides[$side]), fn ($v) => $v > 0.004);
            $diff = round($target - array_sum($sides[$side]), 2);
            if ($sides[$side] && abs($diff) >= 0.01) {
                $largest = array_search(max($sides[$side]), $sides[$side]);
                $sides[$side][$largest] = round($sides[$side][$largest] + $diff, 2);
            }
        }

        return $sides;
    }

    public function reversePayrollJournalEntry(Payroll $payroll): void
    {
        $mapping = TransactionMapping::where('transaction_type', 'payroll')
            ->where('transaction_id', $payroll->id)->where('status', 'active')->first();
        if (! $mapping || ! $mapping->journalEntry) {
            return;
        }

        $original = $mapping->journalEntry;

        DB::transaction(function () use ($payroll, $original, $mapping) {
            // Rebuild with debit/credit swapped to neutralise the original.
            $lines = $original->lines->map(fn ($l) => [
                'account' => $l->account,
                'debit' => $l->credit,
                'credit' => $l->debit,
                'desc' => 'Reversal: ' . $l->description,
            ])->all();

            $this->buildEntry($payroll, now()->toDateString(), $lines, reversedEntryId: $original->id, prefix: 'Reversal of ');
            $original->update(['is_reversed' => true]);
            $mapping->update(['status' => 'reversed']);
        });
    }

    private function buildEntry(Payroll $payroll, string $date, array $lines, ?int $reversedEntryId = null, string $prefix = ''): JournalEntry
    {
        $fy = FiscalYear::forDate($date);
        $period = AccountingPeriod::forDate($date);

        $entry = JournalEntry::create([
            'entry_number' => JournalEntry::generateEntryNumber($date),
            'entry_date' => $date,
            'fiscal_year_id' => $fy?->id,
            'accounting_period_id' => $period?->id,
            'journal_type' => 'general',
            'reference_type' => 'payroll',
            'reference_id' => $payroll->id,
            'description' => mb_substr($prefix.'Payroll '.$payroll->salary_month.' - '.($payroll->user?->full_name ?? ''), 0, 255),
            'is_system_generated' => true,
            'reversed_entry_id' => $reversedEntryId,
        ]);

        $n = 1;
        foreach ($lines as $line) {
            if (! $line['account'] || ((float) $line['debit'] == 0 && (float) $line['credit'] == 0)) {
                continue; // skip zero / missing-account lines
            }
            $entry->lines()->create([
                'account_id' => $line['account']->id,
                'line_number' => $n++,
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'description' => isset($line['desc']) ? mb_substr($line['desc'], 0, 255) : null,
            ]);
        }

        $entry->post();

        return $entry;
    }

    /** First postable account matching one of the given code prefixes. */
    private function account(array $codes): ?ChartOfAccount
    {
        foreach ($codes as $code) {
            $a = ChartOfAccount::postable()->where('account_code', $code)->first()
                ?? ChartOfAccount::postable()->where('account_code', 'like', $code . '%')->orderBy('account_code')->first();
            if ($a) {
                return $a;
            }
        }
        return null;
    }

    private function cashAccount(Payroll $payroll): ?ChartOfAccount
    {
        // The payment account the salary was paid from, when it is linked
        // to its account in the books.
        $linked = \App\Models\PaymentAccount::ledgerAccountIdFor($payroll->payment_account_id);
        if ($linked && ($a = ChartOfAccount::find($linked))) {
            return $a;
        }

        // Prefer bank (521) for bank transfers, cash box (571) otherwise.
        $method = strtolower((string) $payroll->payment_method);
        if (str_contains($method, 'cash')) {
            return $this->account(['571', '57', '521', '52']);
        }
        return $this->account(['521', '52', '571', '57']);
    }
}
