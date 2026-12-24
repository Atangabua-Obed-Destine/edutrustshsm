<?php

namespace App\Services;

use App\Models\AllowanceType;
use App\Models\DeductionType;
use App\Models\StaffLoan;
use App\Models\User;
use Carbon\Carbon;

/**
 * Works out one payslip, on the server, from the staff record and the lines
 * typed on the screen. The single place payroll figures are computed: the
 * screen, the bulk run and the save all call this (paxhitestbed parity,
 * 2026-11-23; their gotcha: never trust figures computed in the browser).
 *
 *   earning         basic salary, prorated for a part month when the school
 *                   turns that on (joined or left during the month)
 *   taxable salary  earning + TAXABLE allowances + bonus. No deduction lowers
 *                   it: a loan repayment or union due is paid out of taxed pay.
 *   gross           earning + allowances + bonus - deductions
 *   net             gross - employee tax
 *   total cost      net + employee tax + employer tax
 */
class PayrollCalculator
{
    public function __construct(private TaxCalculationService $tax)
    {
    }

    /**
     * @param  array<int, array{title?: string, amount?: mixed}>  $allowances
     * @param  array<int, array{title?: string, amount?: mixed, staff_loan_id?: mixed}>  $deductions
     * @return array<string, mixed>
     */
    public function calculate(User $staff, string $month, array $allowances = [], array $deductions = [], float $bonus = 0.0, ?int $existingPayrollId = null): array
    {
        $problems = [];
        $start = Carbon::parse($month.'-01')->startOfMonth();
        $payDate = $start->copy()->endOfMonth()->toDateString();

        $basic = round((float) $staff->basic_salary, 2);
        // Hours cannot be entered on a payslip yet, so an hourly rate would be
        // paid as if it were the month's salary (paxhitestbed round 4, point 6).
        if ((int) ($staff->salary_type ?? 1) === 2) {
            $problems[] = __(':name is paid by the hour, and hours cannot be entered on a payslip yet. Pay them as a fixed salary (Staff list: salary type Fixed, with the agreed monthly amount) or record the payment as an expense.', ['name' => $staff->full_name]);
        }
        if ($basic <= 0) {
            $problems[] = __(':name has no basic salary on their staff record.', ['name' => $staff->full_name]);
        }

        [$paidDays, $periodDays] = $this->proration($staff, $start);
        $earning = $periodDays ? round($basic * $paidDays / $periodDays, 2) : $basic;

        $allowanceLines = $this->allowanceLines($allowances);
        $deductionLines = $this->deductionLines($staff, $deductions, $existingPayrollId, $problems);

        $totalAllowance = round(array_sum(array_column($allowanceLines, 'amount')), 2);
        $taxableAllowance = round(array_sum(array_map(fn ($l) => $l['is_taxable'] ? $l['amount'] : 0, $allowanceLines)), 2);
        $totalDeduction = round(array_sum(array_column($deductionLines, 'amount')), 2);
        $bonus = round(max(0.0, $bonus), 2);

        $taxableSalary = round($earning + $taxableAllowance + $bonus, 2);
        $breakdown = $this->tax->calculate($taxableSalary, $payDate, $staff);
        $taxLines = array_values(array_filter(array_map(fn ($l) => array_merge($l, [
            'employee' => round((float) $l['employee'], 2),
            'employer' => round((float) $l['employer'], 2),
        ]), $breakdown['lines']), fn ($l) => abs($l['employee']) + abs($l['employer']) > 0.004));
        $tax = round(array_sum(array_column($taxLines, 'employee')), 2);
        $employerTax = round(array_sum(array_column($taxLines, 'employer')), 2);

        $gross = round($earning + $totalAllowance + $bonus - $totalDeduction, 2);
        $net = round($gross - $tax, 2);
        if ($net < -0.005) {
            $problems[] = __('The deductions and tax come to more than the pay: net would be :net.', ['net' => format_amount($net)]);
        }

        return [
            'basic_salary' => $basic,
            'total_earning' => $earning,
            'paid_days' => $paidDays,
            'period_days' => $periodDays,
            'total_allowance' => $totalAllowance,
            'taxable_allowance' => $taxableAllowance,
            'bonus' => $bonus,
            'total_deduction' => $totalDeduction,
            'taxable_salary' => $taxableSalary,
            'gross_salary' => $gross,
            'tax' => $tax,
            'employer_tax' => $employerTax,
            'net_salary' => $net,
            'total_cost' => round($net + $tax + $employerTax, 2),
            'pay_date' => $payDate,
            'allowances' => $allowanceLines,
            'deductions' => $deductionLines,
            'tax_lines' => $taxLines,
            'problems' => $problems,
        ];
    }

    /**
     * Days paid and days in the month, when the school prorates part months
     * and the staff member joined or left during it; [null, null] otherwise.
     *
     * @return array{0: ?float, 1: ?float}
     */
    private function proration(User $staff, Carbon $start): array
    {
        if (! setting('payroll.prorate_partial_months', false) || (int) ($staff->salary_type ?? 1) !== 1) {
            return [null, null];
        }

        $end = $start->copy()->endOfMonth();
        $from = $staff->joining_date ? Carbon::parse($staff->joining_date)->startOfDay() : null;
        $to = $staff->ending_date ? Carbon::parse($staff->ending_date)->startOfDay() : null;

        $spanFrom = $from && $from->gt($start) ? $from : $start;
        $spanTo = $to && $to->lt($end) ? $to : $end;
        if ($spanFrom->equalTo($start) && $spanTo->isSameDay($end)) {
            return [null, null];   // a full month
        }

        $workingDays = setting('payroll.proration_basis', 'calendar_days') === 'working_days';
        $count = fn (Carbon $a, Carbon $b) => $a->gt($b) ? 0 : ($workingDays
            ? collect(range(0, (int) $a->diffInDays($b)))->filter(fn ($d) => ! $a->copy()->addDays($d)->isWeekend())->count()
            : (int) $a->diffInDays($b) + 1);

        return [(float) $count($spanFrom, $spanTo), (float) $count($start, $end->copy()->startOfDay())];
    }

    /** @return array<int, array{title: string, amount: float, is_taxable: bool}> */
    private function allowanceLines(array $rows): array
    {
        $types = AllowanceType::where('status', true)->get()->keyBy(fn ($t) => mb_strtolower(trim($t->title)));

        return collect($rows)
            ->map(fn ($r) => ['title' => trim((string) ($r['title'] ?? '')), 'amount' => $this->amount($r['amount'] ?? null)])
            ->filter(fn ($r) => $r['title'] !== '' && $r['amount'] > 0.005)
            ->map(fn ($r) => $r + [
                // An allowance not on the list is taxed: it is never safe to
                // under-tax because a title was typed freehand.
                'is_taxable' => (bool) ($types->get(mb_strtolower($r['title']))?->is_taxable ?? true),
            ])
            ->values()->all();
    }

    /** @return array<int, array{title: string, amount: float, deduction_type_id: ?int, liability_account_id: ?int, staff_loan_id: ?int}> */
    private function deductionLines(User $staff, array $rows, ?int $existingPayrollId, array &$problems): array
    {
        $types = DeductionType::where('status', true)->get()->keyBy(fn ($t) => mb_strtolower(trim($t->title)));
        $lines = [];

        foreach ($rows as $r) {
            $amount = $this->amount($r['amount'] ?? null);
            $title = trim((string) ($r['title'] ?? ''));
            if ($amount <= 0.005) {
                continue;
            }

            if (! empty($r['staff_loan_id'])) {
                $loan = StaffLoan::where('id', (int) $r['staff_loan_id'])->where('user_id', $staff->id)
                    ->where('status', StaffLoan::STATUS_ACTIVE)->first();
                if (! $loan) {
                    $problems[] = __('A loan repayment refers to a loan that is not open for :name.', ['name' => $staff->full_name]);

                    continue;
                }
                $available = $loan->available($existingPayrollId);
                if ($amount - $available > 0.005) {
                    $problems[] = __(':loan: :amount is more than the :left still owed.', ['loan' => $loan->title, 'amount' => format_amount($amount), 'left' => format_amount($available)]);
                }
                $lines[] = ['title' => $loan->title, 'amount' => $amount, 'deduction_type_id' => null, 'liability_account_id' => null, 'staff_loan_id' => $loan->id];

                continue;
            }

            if ($title === '') {
                continue;
            }
            $type = $types->get(mb_strtolower($title));
            $lines[] = [
                'title' => $title, 'amount' => $amount,
                'deduction_type_id' => $type?->id,
                // Owed to someone else (union, cooperative): credited there
                // when the salary is paid. Without one, it lowers the cost.
                'liability_account_id' => $type?->liability_account_id,
                'staff_loan_id' => null,
            ];
        }

        return $lines;
    }

    private function amount(mixed $value): float
    {
        $clean = str_replace([',', ' ', "\u{00A0}"], '', (string) $value);

        return is_numeric($clean) ? round(max(0.0, (float) $clean), 2) : 0.0;
    }
}
