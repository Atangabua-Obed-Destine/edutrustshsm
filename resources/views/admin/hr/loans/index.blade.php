@extends('layouts.admin')

@section('title', __('Staff Loans'))
@section('breadcrumb', __('Human Resources > Payroll > Staff Loans'))

@section('content')
<div class="space-y-4">
    <div>
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Staff loans and salary advances') }}</h3>
        <p class="text-sm text-gray-500">{{ __('The money leaves the account you choose today; each month\'s instalment is taken from the payslip until the loan is repaid. Un-paying a payslip puts its instalment back on the balance.') }}</p>
    </div>

    @can('staff-loan.create')
    <form method="POST" action="{{ route('admin.staff-loans.store') }}" class="bg-white rounded-xl shadow-sm border border-gray-200 p-5 grid grid-cols-1 md:grid-cols-4 gap-3 items-end"
          data-review="{{ __('I have checked the member of staff, the amount, the instalment and the account it is paid from.') }}"
          data-review-label="{{ __('Yes, give the loan') }}">
        @csrf
        <div class="md:col-span-2"><label class="block text-xs text-gray-500 mb-1">{{ __('Staff') }}</label>
            <select name="user_id" required style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                <option value="">—</option>
                @foreach($staff as $s)<option value="{{ $s->id }}" @selected(old('user_id') == $s->id)>{{ $s->full_name }} {{ $s->staff_id ? '('.$s->staff_id.')' : '' }}</option>@endforeach
            </select>
        </div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Kind') }}</label>
            <select name="kind" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                @foreach(\App\Models\StaffLoan::KINDS as $k => $label)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ __($label) }}</option>@endforeach
            </select>
        </div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Title') }}</label><input type="text" name="title" value="{{ old('title') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Amount') }}</label><input type="number" step="1" min="1" name="amount" required value="{{ old('amount') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Monthly instalment') }}</label><input type="number" step="1" min="1" name="instalment" required value="{{ old('instalment') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('First repayment month') }}</label><input type="month" name="start_month" required value="{{ old('start_month', now()->addMonth()->format('Y-m')) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Given on') }}</label><input type="date" name="given_on" required value="{{ old('given_on', now()->toDateString()) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
        <div class="md:col-span-2"><label class="block text-xs text-gray-500 mb-1">{{ __('Paid from') }} @if($paymentAccounts->isNotEmpty())<span class="text-red-600">*</span>@endif</label>
            <select name="payment_account_id" @required($paymentAccounts->isNotEmpty()) style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                <option value="">—</option>
                @foreach($paymentAccounts as $a)<option value="{{ $a->id }}" @selected(old('payment_account_id') == $a->id)>{{ $a->title }} ({{ format_currency($a->current_balance) }})</option>@endforeach
            </select>
        </div>
        <div class="md:col-span-2"><label class="block text-xs text-gray-500 mb-1">{{ __('Note') }}</label><input type="text" name="note" value="{{ old('note') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
        <div class="md:col-span-4 flex justify-end"><button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Give loan') }}</button></div>
    </form>
    @endcan

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                <tr>
                    <th class="px-4 py-3 text-left">{{ __('Staff') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Title') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Given on') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Amount') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Instalment') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Repaid') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Balance') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Status') }}</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($loans as $loan)
                <tr>
                    <td class="px-4 py-2.5">{{ $loan->user?->full_name }}</td>
                    <td class="px-4 py-2.5">{{ $loan->title }} <span class="text-xs text-gray-400">{{ __(\App\Models\StaffLoan::KINDS[$loan->kind] ?? $loan->kind) }}</span></td>
                    <td class="px-4 py-2.5">{{ $loan->given_on->format('d/m/Y') }}</td>
                    <td class="px-4 py-2.5 text-right">{{ format_amount($loan->amount) }}</td>
                    <td class="px-4 py-2.5 text-right">{{ format_amount($loan->instalment) }}</td>
                    <td class="px-4 py-2.5 text-right">{{ format_amount($loan->repaid_amount) }}</td>
                    <td class="px-4 py-2.5 text-right font-medium">{{ format_amount(max(0, (float) $loan->amount - $loan->repaid_amount)) }}</td>
                    <td class="px-4 py-2.5">{{ ['open' => __('Open'), 'repaid' => __('Repaid'), 'cancelled' => __('Cancelled')][$loan->state] }}</td>
                    <td class="px-4 py-2.5 text-right">
                        @if($loan->state === 'open')
                            @can('staff-loan.cancel')
                                <form method="POST" action="{{ route('admin.staff-loans.cancel', $loan) }}"
                                      data-review="{{ __('I want this loan cancelled; the money goes back to the account it was paid from.') }}"
                                      data-review-label="{{ __('Yes, cancel the loan') }}" data-review-tone="danger">@csrf<button class="text-red-600 hover:underline text-xs">{{ __('Cancel') }}</button></form>
                            @endcan
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="9" class="px-4 py-8 text-center text-gray-500">{{ __('No loans yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
