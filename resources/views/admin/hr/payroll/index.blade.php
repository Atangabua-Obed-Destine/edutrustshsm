@extends('layouts.admin')

@section('title', __('Payroll'))
@section('breadcrumb', __('Human Resources > Payrolls'))

@php($months = [1=>'January',2=>'February',3=>'March',4=>'April',5=>'May',6=>'June',7=>'July',8=>'August',9=>'September',10=>'October',11=>'November',12=>'December'])

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Payroll') }}</h3>
        <div class="flex flex-wrap gap-2 text-sm">
            @can('payroll.pay')<a href="{{ route('admin.payroll.bank-file', ['salary_month' => $salaryMonth]) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg">{{ __('Bank transfer file') }}</a>@endcan
            @can('staff-loan.view')<a href="{{ route('admin.staff-loans.index') }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg">{{ __('Staff loans') }}</a>@endcan
            @can('payroll.report')<a href="{{ route('admin.payroll-hours.index') }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg">{{ __('Hours paid') }}</a>@endcan
            @can('payroll.settings')<a href="{{ route('admin.hourly-rates.index') }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg">{{ __('Hourly rate card') }}</a>@endcan
            @can('payroll.settings')<a href="{{ route('admin.payroll-settings.index') }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg">{{ __('Payroll settings') }}</a>@endcan
        </div>
    </div>

    @if(session('payroll_bulk_result'))
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 text-sm">
            <p class="font-semibold text-gray-700">{{ __('Done') }}: {{ count(session('payroll_bulk_result')['done']) }}</p>
            @if(session('payroll_bulk_result')['skipped'])
                <p class="font-semibold text-amber-700 mt-2">{{ __('Skipped') }}:</p>
                <ul class="list-disc list-inside text-amber-800">@foreach(session('payroll_bulk_result')['skipped'] as $line)<li>{{ $line }}</li>@endforeach</ul>
            @endif
            @if(session('payroll_bulk_result')['notes'] ?? [])
                <p class="font-semibold text-amber-700 mt-2">{{ __('Made, but check') }}:</p>
                <ul class="list-disc list-inside text-amber-800">@foreach(session('payroll_bulk_result')['notes'] as $line)<li>{{ $line }}</li>@endforeach</ul>
            @endif
        </div>
    @endif

    <form method="GET" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 grid grid-cols-1 md:grid-cols-5 gap-3 items-end">
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Salary Type') }}</label>
            <select name="salary_type" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                <option value="">{{ __('All') }}</option>
                <option value="1" {{ request('salary_type')==='1'?'selected':'' }}>{{ __('Fixed') }}</option>
                <option value="2" {{ request('salary_type')==='2'?'selected':'' }}>{{ __('Hourly') }}</option>
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Department') }}</label>
            <select name="department_id" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                <option value="">{{ __('All') }}</option>
                @foreach($departments as $d)<option value="{{ $d->id }}" {{ (string)request('department_id')===(string)$d->id?'selected':'' }}>{{ $d->name }}</option>@endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Month') }} *</label>
            <select name="month" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                @foreach($months as $n => $name)<option value="{{ $n }}" {{ $month==$n?'selected':'' }}>{{ __($name) }}</option>@endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Year') }} *</label>
            <input type="number" name="year" value="{{ $year }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <button type="submit" class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Filter') }}</button>
    </form>

    <form method="POST" action="{{ route('admin.payroll.bulk') }}" id="payroll-bulk">
    @csrf
    <input type="hidden" name="salary_month" value="{{ $salaryMonth }}">
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex flex-wrap items-end gap-3 text-sm">
        <p class="text-gray-500 w-full">{{ __('Tick staff below, then act on all of them at once. Each one is done separately: one that cannot be done is listed and the rest carry on.') }}</p>
        @can('payroll.generate')<button type="submit" name="action" value="generate" class="bg-blue-500 hover:bg-blue-600 text-white px-3 py-2 rounded-lg">{{ __('Generate') }}</button>@endcan
        @if($requireApproval)@can('payroll.approve')<button type="submit" name="action" value="approve" class="bg-indigo-500 hover:bg-indigo-600 text-white px-3 py-2 rounded-lg">{{ __('Approve') }}</button>@endcan @endif
        @can('payroll.pay')
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('Method') }}</label>
                <select name="payment_method" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg">@foreach(['Bank','Cash','MTN Mobile Money','Orange Money'] as $m)<option value="{{ $m }}">{{ __($m) }}</option>@endforeach</select></div>
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('Paid from') }} @if($paymentAccounts->isNotEmpty())<span class="text-red-600">*</span>@endif</label>
                <select name="payment_account_id" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg"><option value="">—</option>@foreach($paymentAccounts as $a)<option value="{{ $a->id }}">{{ $a->title }}</option>@endforeach</select></div>
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('Pay Date') }}</label><input type="date" name="pay_date" value="{{ now()->toDateString() }}" class="px-3 py-2 border border-gray-300 rounded-lg"></div>
            <button type="submit" name="action" value="pay" class="bg-green-600 hover:bg-green-700 text-white px-3 py-2 rounded-lg"
                    data-review="{{ __('I have checked the staff ticked, the account, the date and every ledger entry above.') }}"
                    data-review-label="{{ __('Yes, pay and post') }}">{{ __('Pay & Post to Ledger') }}</button>
            @if($salaryExpenses->isNotEmpty())
                <div class="w-full rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-amber-900">
                    <p class="mb-1">{{ __('Salaries are already recorded as an expense in this month or the next. Paying payslips too would count them twice:') }}</p>
                    <ul class="list-disc pl-5 mb-2">@foreach($salaryExpenses as $e)<li>{{ $e->title }} · {{ format_date($e->date) }} · {{ format_amount($e->amount) }}</li>@endforeach</ul>
                    <label class="flex items-start gap-2"><input type="checkbox" name="salary_expense_ok" value="1" class="mt-0.5 rounded"> <span>{{ __('I checked: these are not the salaries on the payslips ticked.') }}</span></label>
                </div>
            @endif
        @endcan
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <p class="px-4 py-3 text-center font-semibold text-gray-600">{{ strtoupper(__($months[$month])) }} {{ $year }}</p>
        <table class="w-full">
            <thead class="bg-blue-500 text-white">
                <tr>
                    <th class="px-4 py-3"><input type="checkbox" onclick="document.querySelectorAll('#payroll-bulk .pick').forEach(c => c.checked = this.checked)"></th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase">{{ __('Staff ID') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase">{{ __('Name') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase">{{ __('Department') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase">{{ __('Designation') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase">{{ __('Salary Type') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase">{{ __('Status') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase">{{ __('Action') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @forelse($staff as $s)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-3"><input type="checkbox" name="users[]" value="{{ $s->id }}" class="pick"></td>
                    <td class="px-4 py-3 text-sm font-mono text-gray-700">{{ $s->staff_id }}</td>
                    <td class="px-4 py-3 text-sm font-medium text-gray-900">{{ $s->full_name }}@unless($s->is_active)<span class="block text-xs font-normal text-amber-700">{{ $s->ending_date ? __('Left on :date', ['date' => format_date($s->ending_date)]) : __('Inactive') }}</span>@endunless</td>
                    <td class="px-4 py-3 text-sm text-gray-600">{{ $s->department?->name ?? '—' }}</td>
                    <td class="px-4 py-3 text-sm text-gray-600">{{ $s->designation?->title ?? '—' }}</td>
                    <td class="px-4 py-3 text-sm text-gray-600">{{ $s->salary_type == 2 ? __('Hourly') : __('Fixed') }}@if($payrolls->get($s->id)?->hours_worked)<span class="block text-xs text-gray-400">{{ \App\Models\HourlyRate::plain($payrolls->get($s->id)->hours_worked) }} h</span>@endif</td>
                    <td class="px-4 py-3">
                        @if($payrolls->get($s->id)?->isPaid())<span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-green-600 text-white">{{ __('Paid') }}</span>
                        @elseif($payrolls->get($s->id)?->isApproved())<span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-indigo-100 text-indigo-700">{{ __('Approved') }}</span>
                        @elseif($existing->has($s->id))<span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-green-100 text-green-700">{{ __('Generated') }}</span>
                        @else<span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-red-100 text-red-700">{{ __('Not Generated') }}</span>@endif
                    </td>
                    <td class="px-4 py-3 text-right">
                        <a href="{{ route('admin.payroll.generate', ['staff' => $s->id, 'month' => $month, 'year' => $year]) }}" class="bg-blue-500 hover:bg-blue-600 text-white px-3 py-1.5 rounded text-sm">{{ $existing->has($s->id) ? __('View') : '+' }}</a>
                    </td>
                </tr>
                @empty
                <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">{{ __('No staff with a salary configured.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    </form>
</div>
@endsection
