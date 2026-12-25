<?php

namespace App\Services;

use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\PayrollTaxLine;
use App\Models\StaffLoan;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Saves a payslip computed by PayrollCalculator: the payroll row, its
 * allowance and deduction lines, the hours it pays, and its tax lines (who
 * each tax is owed to).
 *
 * Saving again replaces the lines and clears any approval: changed figures
 * have to be approved again. A paid payslip is never rewritten; un-pay first.
 */
class PayrollWriter
{
    /** What the payslip saved last should be checked for (PayrollCalculator's notes): a bulk run shows them. */
    public array $notes = [];

    public function __construct(private PayrollCalculator $calculator)
    {
    }

    /**
     * @param  array{allowances?: array, deductions?: array, bonus?: mixed, hours?: ?array, claim_reference?: ?string}  $input
     *         Without `hours`: those the payslip has, or the register's.
     *
     * @throws RuntimeException when the payslip is paid or cannot be computed,
     *         or a new one is asked for a month the person was not on the staff
     */
    public function save(User $staff, string $month, array $input): Payroll
    {
        $this->notes = [];

        return DB::transaction(function () use ($staff, $month, $input) {
            $existing = Payroll::where('user_id', $staff->id)->where('salary_month', $month)->lockForUpdate()->first();
            if ($existing?->isPaid()) {
                throw new RuntimeException(__('This payslip has already been paid. Un-pay it first if it needs correcting.'));
            }
            // A payslip already made can still be corrected; a new one is not
            // made for a month the person was not on the staff.
            if (! $existing) {
                $this->refuseIfNotOnTheStaff($staff, $month);
            }

            $calc = $this->calculator->calculate(
                $staff, $month,
                $input['allowances'] ?? [], $input['deductions'] ?? [],
                (float) ($input['bonus'] ?? 0), $existing?->id, $input['hours'] ?? null
            );
            if ($calc['problems'] !== []) {
                throw new RuntimeException(implode(' ', $calc['problems']));
            }
            $this->notes = $calc['notes'];

            $payroll = Payroll::updateOrCreate(
                ['user_id' => $staff->id, 'salary_month' => $month],
                [
                    'basic_salary' => $calc['basic_salary'],
                    'salary_type' => $calc['salary_type'],
                    'hours_worked' => $calc['hours_worked'],
                    'claim_reference' => array_key_exists('claim_reference', $input)
                        ? (trim((string) $input['claim_reference']) ?: null)
                        : $existing?->claim_reference,
                    'total_earning' => $calc['total_earning'],
                    'total_allowance' => $calc['total_allowance'],
                    'bonus' => $calc['bonus'],
                    'total_deduction' => $calc['total_deduction'],
                    'gross_salary' => $calc['gross_salary'],
                    'taxable_salary' => $calc['taxable_salary'],
                    'tax' => $calc['tax'],
                    'employer_tax' => $calc['employer_tax'],
                    'net_salary' => $calc['net_salary'],
                    'total_cost' => $calc['total_cost'],
                    'paid_days' => $calc['paid_days'],
                    'period_days' => $calc['period_days'],
                    'status' => Payroll::STATUS_UNPAID,
                    // Changed figures need a fresh approval.
                    'approved_by' => null,
                    'approved_at' => null,
                    'created_by' => $existing?->created_by ?? auth()->id(),
                ]
            );

            $payroll->details()->delete();
            foreach ($calc['allowances'] as $a) {
                $payroll->details()->create(['title' => $a['title'], 'amount' => $a['amount'], 'status' => PayrollDetail::TYPE_ALLOWANCE, 'is_taxable' => $a['is_taxable']]);
            }
            foreach ($calc['deductions'] as $d) {
                $payroll->details()->create(['title' => $d['title'], 'amount' => $d['amount'], 'status' => PayrollDetail::TYPE_DEDUCTION] + $d);
            }

            $payroll->hourLines()->delete();
            foreach ($calc['hour_lines'] as $i => $line) {
                $payroll->hourLines()->create(['sort' => $i] + $line);
            }

            $payroll->taxLines()->delete();
            foreach ($calc['tax_lines'] as $line) {
                PayrollTaxLine::create([
                    'payroll_id' => $payroll->id,
                    'user_id' => $staff->id,
                    'salary_month' => $month,
                    'tax_group_id' => $line['tax_group_id'] ?? null,
                    'tax_setting_id' => $line['tax_setting_id'] ?? null,
                    'label' => $line['title'],
                    'employee_amount' => $line['employee'],
                    'employer_amount' => $line['employer'],
                    'liability_account_id' => $line['liability_account_id'] ?? null,
                ]);
            }

            return $payroll->fresh(['details', 'taxLines', 'hourLines']);
        });
    }

    /** @throws RuntimeException */
    private function refuseIfNotOnTheStaff(User $staff, string $month): void
    {
        $first = Carbon::parse($month.'-01')->startOfMonth();
        $words = ['name' => $staff->full_name, 'month' => $first->translatedFormat('F Y')];

        if ($staff->ending_date && $staff->ending_date->lt($first)) {
            throw new RuntimeException(__(':name left on :date. No payslip is made for :month.', $words + ['date' => format_date($staff->ending_date)]));
        }
        if ($staff->joining_date && $staff->joining_date->gt($first->copy()->endOfMonth())) {
            throw new RuntimeException(__(':name joined on :date. No payslip is made for :month.', $words + ['date' => format_date($staff->joining_date)]));
        }
        if (! $staff->is_active && ! $staff->ending_date) {
            throw new RuntimeException(__(':name is no longer active and has no leaving date. Enter the date they left on the staff record, or make them active again.', $words));
        }
    }

    /**
     * The lines a new payslip starts from: last month's allowances and
     * ordinary deductions carried over (when the school wants that), plus the
     * loan instalments due this month.
     *
     * @return array{allowances: array, deductions: array, bonus: float}
     */
    public function startingLines(User $staff, string $month, ?Payroll $existing = null): array
    {
        if ($existing) {
            $lines = $existing->details;
            $allowances = $lines->where('status', PayrollDetail::TYPE_ALLOWANCE)->map(fn ($d) => ['title' => $d->title, 'amount' => (float) $d->amount])->values()->all();
            $deductions = $lines->where('status', PayrollDetail::TYPE_DEDUCTION)->map(fn ($d) => ['title' => $d->title, 'amount' => (float) $d->amount, 'staff_loan_id' => $d->staff_loan_id])->values()->all();
            $loanIds = array_filter(array_column($deductions, 'staff_loan_id'));
            foreach (StaffLoan::dueLines($staff->id, $month, $existing->id) as $due) {
                if (! in_array($due['staff_loan_id'], $loanIds)) {
                    $deductions[] = $due;   // a loan given since the payslip was made
                }
            }

            return ['allowances' => $allowances, 'deductions' => $deductions, 'bonus' => (float) $existing->bonus];
        }

        $allowances = [];
        $deductions = [];
        if (setting('payroll.carry_over_lines', true)) {
            $previous = Payroll::with('details')->where('user_id', $staff->id)->where('salary_month', '<', $month)->orderByDesc('salary_month')->first();
            if ($previous) {
                $allowances = $previous->details->where('status', PayrollDetail::TYPE_ALLOWANCE)->map(fn ($d) => ['title' => $d->title, 'amount' => (float) $d->amount])->values()->all();
                // Loan lines are never carried over: this month's instalment is worked out fresh.
                $deductions = $previous->details->where('status', PayrollDetail::TYPE_DEDUCTION)->whereNull('staff_loan_id')->map(fn ($d) => ['title' => $d->title, 'amount' => (float) $d->amount])->values()->all();
            }
        }

        return ['allowances' => $allowances, 'deductions' => array_merge($deductions, StaffLoan::dueLines($staff->id, $month)), 'bonus' => 0.0];
    }
}
