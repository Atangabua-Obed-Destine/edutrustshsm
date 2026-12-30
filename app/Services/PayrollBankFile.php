<?php

namespace App\Services;

use App\Models\Payroll;
use App\Support\SchoolCsv;

/**
 * The CSV a bank needs to pay the month's salaries by transfer
 * (paxhitestbed parity). Columns, separator, header row and the payment
 * reference are school settings, because every bank asks for its own layout.
 */
class PayrollBankFile
{
    /** Columns a school can put in the file, with their header labels. */
    public const COLUMNS = [
        'staff_id' => 'Staff ID',
        'name' => 'Name',
        'account_name' => 'Account name',
        'bank_name' => 'Bank',
        'branch' => 'Branch',
        'account_number' => 'Account number',
        'bank_code' => 'Bank code',
        'amount' => 'Amount',
        'currency' => 'Currency',
        'reference' => 'Reference',
        'month' => 'Month',
    ];

    public const DEFAULT_COLUMNS = ['staff_id', 'name', 'bank_name', 'account_number', 'amount', 'reference'];

    /**
     * @param  string  $which  unpaid | paid | all
     * @return array{csv: string, rows: int, total: float, missing: array<int, string>}
     */
    public function build(string $month, string $which = 'unpaid'): array
    {
        $columns = array_values(array_intersect((array) setting('payroll.bank_file_columns', self::DEFAULT_COLUMNS), array_keys(self::COLUMNS)))
            ?: self::DEFAULT_COLUMNS;
        $delimiter = (string) setting('payroll.bank_file_delimiter', ',');
        $delimiter = in_array($delimiter, ['tab', '\t'], true) ? "\t" : (mb_substr($delimiter, 0, 1) ?: ',');
        $decimals = max(0, min(2, (int) setting('payroll.bank_file_decimals', 0)));
        $template = (string) setting('payroll.bank_file_reference', 'SALARY {MONTH} {YEAR}');
        $currency = \App\Models\SchoolSetting::current()?->currency ?: 'XAF';

        $payrolls = Payroll::with(['user.bankAccounts', 'bankAccount'])
            ->where('salary_month', $month)
            ->when($which === 'unpaid', fn ($q) => $q->where('status', Payroll::STATUS_UNPAID))
            ->when($which === 'paid', fn ($q) => $q->where('status', Payroll::STATUS_PAID))
            ->get()
            // Unapproved payslips are not sent to the bank when approval is required.
            ->filter(fn (Payroll $p) => $which === 'paid' || ! setting('payroll.require_approval', false) || $p->isPaid() || $p->isApproved())
            ->sortBy(fn ($p) => $p->user?->staff_id);

        $date = \Illuminate\Support\Carbon::parse($month.'-01');
        $rows = [];
        $missing = [];
        $total = 0.0;

        foreach ($payrolls as $payroll) {
            $user = $payroll->user;
            $account = ($payroll->bankAccount && (int) $payroll->bankAccount->user_id === (int) $payroll->user_id)
                ? $payroll->bankAccount
                : $user?->bankAccounts->sortByDesc('id')->first();
            if (! $account || blank($account->account_number)) {
                $missing[] = $user?->full_name ?? '#'.$payroll->user_id;

                continue;
            }

            $reference = strtr($template, [
                '{MONTH}' => mb_strtoupper($date->format('M')), '{MONTH_NUMBER}' => $date->format('m'), '{YEAR}' => $date->format('Y'),
                '{STAFF_ID}' => (string) $user?->staff_id, '{NAME}' => (string) $user?->full_name,
            ]);
            $values = [
                'staff_id' => $user?->staff_id, 'name' => $user?->full_name,
                'account_name' => $account->account_name ?: $user?->full_name, 'bank_name' => $account->bank_name,
                'branch' => $account->bank_branch, 'account_number' => $account->account_number, 'bank_code' => $account->ifsc_code,
                // Raw figure, no thousands separator: the bank's system reads it.
                'amount' => number_format((float) $payroll->net_salary, $decimals, '.', ''),
                'currency' => $currency, 'reference' => $reference, 'month' => $month,
            ];
            $rows[] = array_map(fn ($c) => $this->cell($values[$c] ?? ''), $columns);
            $total += (float) $payroll->net_salary;
        }

        $out = fopen('php://temp', 'r+');
        if (setting('payroll.bank_file_header', true)) {
            SchoolCsv::put($out, array_map(fn ($c) => self::COLUMNS[$c], $columns), $delimiter);
        }
        foreach ($rows as $row) {
            SchoolCsv::put($out, $row, $delimiter);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return ['csv' => $csv, 'rows' => count($rows), 'total' => round($total, 2), 'missing' => $missing];
    }

    /** A cell a spreadsheet will not run as a formula. */
    private function cell(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '@', '-'], true) && ! is_numeric($value) ? "'".$value : $value;
    }
}
