<p>{{ __('Dear :name,', ['name' => $payroll->user?->full_name]) }}</p>
<p>{{ __('Please find attached your payslip for :month.', ['month' => \Illuminate\Support\Carbon::parse($payroll->salary_month.'-01')->translatedFormat('F Y')]) }}</p>
<p>{{ __('Net pay') }}: <strong>{{ format_currency($payroll->net_salary) }}</strong></p>
<p>{{ $schoolName }}</p>
