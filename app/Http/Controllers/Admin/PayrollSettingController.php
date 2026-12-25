<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Services\PayrollBankFile;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/** How the school runs payroll: approval, proration, payslips, the bank file. */
class PayrollSettingController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'payroll';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [static::can('payroll.settings', ['index', 'update'])];
    }

    public function index()
    {
        return view('admin.hr.payroll.settings', [
            'columns' => PayrollBankFile::COLUMNS,
            'chosen' => (array) setting('payroll.bank_file_columns', PayrollBankFile::DEFAULT_COLUMNS),
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'require_approval' => ['nullable', 'boolean'],
            'carry_over_lines' => ['nullable', 'boolean'],
            'prorate_partial_months' => ['nullable', 'boolean'],
            'tax_hourly_staff' => ['nullable', 'boolean'],
            'hours_warning_threshold' => ['nullable', 'integer', 'min:0', 'max:744'],
            'proration_basis' => ['required', 'in:calendar_days,working_days'],
            'email_payslip_on_pay' => ['nullable', 'boolean'],
            'staff_payslips_enabled' => ['nullable', 'boolean'],
            'bank_file_columns' => ['required', 'array', 'min:1'],
            'bank_file_columns.*' => ['in:'.implode(',', array_keys(PayrollBankFile::COLUMNS))],
            'bank_file_delimiter' => ['required', \Illuminate\Validation\Rule::in([',', ';', 'tab', '|'])],
            'bank_file_header' => ['nullable', 'boolean'],
            'bank_file_reference' => ['required', 'string', 'max:100'],
            'bank_file_decimals' => ['required', 'integer', 'min:0', 'max:2'],
        ]);

        $wereTaxed = (bool) setting('payroll.tax_hourly_staff', true);
        $values = [];
        foreach (['require_approval', 'carry_over_lines', 'prorate_partial_months', 'email_payslip_on_pay', 'staff_payslips_enabled', 'bank_file_header'] as $flag) {
            $values['payroll.'.$flag] = (bool) ($validated[$flag] ?? false);
        }
        // Left out of an older form: as it was.
        $values['payroll.tax_hourly_staff'] = $request->has('tax_hourly_staff') ? $request->boolean('tax_hourly_staff') : $wereTaxed;
        if ($request->has('hours_warning_threshold')) {
            $values['payroll.hours_warning_threshold'] = (int) ($validated['hours_warning_threshold'] ?? 0);
        }
        $values['payroll.proration_basis'] = $validated['proration_basis'];
        $values['payroll.bank_file_columns'] = array_values($validated['bank_file_columns']);
        $values['payroll.bank_file_delimiter'] = $validated['bank_file_delimiter'];
        $values['payroll.bank_file_reference'] = $validated['bank_file_reference'];
        $values['payroll.bank_file_decimals'] = (int) $validated['bank_file_decimals'];

        setting($values);

        // Payslips already made keep the tax they were saved with.
        $unpaid = $values['payroll.tax_hourly_staff'] === $wereTaxed ? 0
            : \App\Models\Payroll::where('salary_type', 2)->where('status', \App\Models\Payroll::STATUS_UNPAID)->count();

        return back()->with('success', __('Payroll settings saved.').($unpaid === 0 ? '' : ' '.trans_choice(
            ':count unpaid payslip of staff paid by the hour was made before this change and keeps its old tax: open it and save it again before paying it.|:count unpaid payslips of staff paid by the hour were made before this change and keep their old tax: open them and save them again before paying them.',
            $unpaid, ['count' => $unpaid])));
    }
}
