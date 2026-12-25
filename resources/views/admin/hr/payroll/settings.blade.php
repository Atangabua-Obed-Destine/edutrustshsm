@extends('layouts.admin')

@section('title', __('Payroll Settings'))
@section('breadcrumb', __('Human Resources > Payroll > Settings'))

@section('content')
<form method="POST" action="{{ route('admin.payroll-settings.update') }}" class="space-y-4 max-w-3xl">
    @csrf
    @method('PUT')
    <h3 class="text-lg font-semibold text-gray-700">{{ __('Payroll settings') }}</h3>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5 space-y-3 text-sm">
        @foreach([
            'require_approval' => [__('A payslip must be approved before it is paid'), __('A second person (with the Approve permission) confirms the figures. Saving a payslip again clears its approval.'), false],
            'carry_over_lines' => [__('Start each month from last month\'s allowances and deductions'), __('Loan instalments are always worked out fresh.'), true],
            'tax_hourly_staff' => [__('Tax staff who are paid by the hour'), __('Unticked: nothing is withheld from them and the school pays no share for them. Salaried staff, with any extra hours they teach, are still taxed. Payslips already made do not change.'), true],
            'prorate_partial_months' => [__('Pay part of the month to staff who join or leave during it'), __('Uses the joining and leaving dates on the staff record.'), false],
            'email_payslip_on_pay' => [__('Email the payslip when the salary is paid'), __('Sent to the staff member\'s email address with the PDF attached. A failed email never undoes the payment.'), false],
            'staff_payslips_enabled' => [__('Staff can see their own payslips'), __('Adds "My payslips" for every member of staff: only their own, only once paid.'), false],
        ] as $key => [$label, $help, $default])
            <label class="flex items-start gap-2">
                <input type="hidden" name="{{ $key }}" value="0">
                <input type="checkbox" name="{{ $key }}" value="1" @checked(setting('payroll.'.$key, $default)) class="mt-0.5 rounded border-gray-300">
                <span><span class="font-medium text-gray-800">{{ $label }}</span><span class="block text-xs text-gray-500">{{ $help }}</span></span>
            </label>
        @endforeach
        <div>
            <label class="block text-xs text-gray-500 mb-1">{{ __('Warn when a payslip has more hours than') }}</label>
            <input type="number" min="0" max="744" name="hours_warning_threshold" value="{{ old('hours_warning_threshold', setting('payroll.hours_warning_threshold', 120)) }}" style="width: 8rem;" class="px-3 py-2 border border-gray-300 rounded-lg">
            <p class="text-xs text-gray-500 mt-1">{{ __('For staff paid by the hour: a reminder to check the claim form. 0: no warning.') }} <a href="{{ route('admin.hourly-rates.index') }}" class="text-blue-600 hover:underline">{{ __('Hourly rate card') }}</a></p>
        </div>
        <div>
            <label class="block text-xs text-gray-500 mb-1">{{ __('Part months are counted in') }}</label>
            <select name="proration_basis" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg">
                <option value="calendar_days" @selected(setting('payroll.proration_basis', 'calendar_days') === 'calendar_days')>{{ __('Calendar days') }}</option>
                <option value="working_days" @selected(setting('payroll.proration_basis') === 'working_days')>{{ __('Working days (Monday to Friday)') }}</option>
            </select>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5 space-y-3 text-sm">
        <h4 class="font-semibold text-gray-700">{{ __('Bank transfer file') }}</h4>
        <p class="text-xs text-gray-500">{{ __('Tick the columns your bank asks for. Amounts are written as plain numbers so the bank\'s system can read them.') }}</p>
        <div class="grid grid-cols-2 md:grid-cols-3 gap-2">
            @foreach($columns as $key => $label)
                <label class="flex items-center gap-2"><input type="checkbox" name="bank_file_columns[]" value="{{ $key }}" @checked(in_array($key, $chosen, true)) class="rounded border-gray-300"> {{ __($label) }}</label>
            @endforeach
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('Separator') }}</label>
                <select name="bank_file_delimiter" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                    @foreach([',' => __('Comma'), ';' => __('Semicolon'), 'tab' => __('Tab'), '|' => '|'] as $v => $l)<option value="{{ $v }}" @selected(setting('payroll.bank_file_delimiter', ',') === $v)>{{ $l }}</option>@endforeach
                </select></div>
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('Decimals') }}</label>
                <select name="bank_file_decimals" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                    @foreach([0, 1, 2] as $d)<option value="{{ $d }}" @selected((int) setting('payroll.bank_file_decimals', 0) === $d)>{{ $d }}</option>@endforeach
                </select></div>
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('Payment reference') }}</label>
                <input type="text" name="bank_file_reference" value="{{ setting('payroll.bank_file_reference', 'SALARY {MONTH} {YEAR}') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg"></div>
        </div>
        <p class="text-xs text-gray-400">{{ __('The reference may use {MONTH}, {MONTH_NUMBER}, {YEAR}, {STAFF_ID} and {NAME}.') }}</p>
        <label class="flex items-center gap-2"><input type="hidden" name="bank_file_header" value="0"><input type="checkbox" name="bank_file_header" value="1" @checked(setting('payroll.bank_file_header', true)) class="rounded border-gray-300"> {{ __('First row holds the column names') }}</label>
    </div>

    <div class="flex justify-end"><button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Save settings') }}</button></div>
</form>
@endsection
