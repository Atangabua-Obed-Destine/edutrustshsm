<?php

namespace App\Console\Commands;

use App\Models\Payroll;
use App\Models\StaffTaxExemption;
use App\Services\TaxCalculationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Payslips whose income tax and CNPS would come out differently under the
 * rule that judges an exemption on the payroll's month (paxhitestbed
 * cc18923). Before it, an exemption was judged on the day the payslip was
 * prepared: one prepared early kept an exemption that had ended by the
 * month, one prepared late lost an exemption that covered it.
 *
 * Reads only. A payslip listed here is for HR to look at: regenerate it if
 * it is unpaid, or settle the difference on the next one if it is paid.
 */
class PayrollExpiredExemptions extends Command
{
    protected $signature = 'payroll:expired-exemptions';

    protected $description = 'List payslips whose tax differs from what their exemptions give for that month (changes nothing)';

    public function handle(TaxCalculationService $tax): int
    {
        $staffIds = StaffTaxExemption::query()->distinct()->pluck('user_id');
        $rows = [];

        Payroll::with('user')->whereIn('user_id', $staffIds)->orderBy('salary_month')->orderBy('user_id')->get()
            ->each(function (Payroll $payroll) use ($tax, &$rows) {
                if (! $payroll->user) {
                    return;
                }
                $monthEnd = Carbon::parse($payroll->salary_month.'-01')->endOfMonth()->toDateString();
                $taxable = (float) ($payroll->taxable_salary ?? $payroll->gross_salary);
                $now = $tax->calculate($taxable, $monthEnd, $payroll->user);

                $storedEmployee = round((float) $payroll->tax, 2);
                $storedEmployer = round((float) $payroll->employer_tax, 2);
                if (abs($storedEmployee - $now['employee_tax']) < 0.01 && abs($storedEmployer - $now['employer_tax']) < 0.01) {
                    return;
                }

                $rows[] = [
                    $payroll->salary_month,
                    trim(($payroll->user->staff_id ? $payroll->user->staff_id.' ' : '').$payroll->user->full_name),
                    $payroll->isPaid() ? __('paid') : __('not paid'),
                    number_format($storedEmployee).' / '.number_format($storedEmployer),
                    number_format($now['employee_tax']).' / '.number_format($now['employer_tax']),
                ];
            });

        if ($rows === []) {
            $this->info(__('Every payslip of staff with an exemption agrees with the rule for its month.'));

            return self::SUCCESS;
        }

        $this->warn(__(':count payslip(s) differ from what the exemptions give for their month. Nothing has been changed.', ['count' => count($rows)]));
        $this->table([__('Month'), __('Staff'), __('Status'), __('Stored tax (staff / school)'), __('Tax for that month (staff / school)')], $rows);
        $this->line(__('Unpaid: open the payslip and save it again. Paid: settle the difference on the next payslip.'));

        return self::SUCCESS;
    }
}
