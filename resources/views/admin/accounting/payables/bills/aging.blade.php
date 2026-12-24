@extends('layouts.admin')

@section('title', __('Supplier aging'))
@section('breadcrumb', __('Accounting > Payables > Aging'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('What is owed to suppliers, by how late it is') }}</h3>
            <p class="text-sm text-gray-500">{{ __('Counted from each bill\'s due date, as the ledger stood on the date chosen. The total is checked against the balance of account 401 on the same date.') }}</p>
        </div>
        <a href="{{ route('admin.supplier-bills.aging', ['as_of' => $aging['as_of'], 'print' => 1]) }}" target="_blank"
           class="border border-gray-300 bg-white hover:bg-gray-50 px-4 py-2 rounded-lg text-sm">{{ __('Print') }}</a>
    </div>

    @include('admin.accounting.payables.partials.nav')

    <form method="GET" class="bg-white rounded-lg border border-gray-200 p-3 flex flex-wrap items-end gap-3">
        <div>
            <label for="as_of" class="block text-xs text-gray-500 mb-1">{{ __('As of') }}</label>
            <input type="date" id="as_of" name="as_of" value="{{ $aging['as_of'] }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <button type="submit" class="border border-gray-300 bg-white hover:bg-gray-50 px-4 py-2 rounded-lg text-sm">{{ __('Show') }}</button>
    </form>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <x-stat :label="__('Owed on the bills')" :value="format_amount($aging['totals']['total'])" tone="blue" :hint="format_date($aging['as_of'])" />
        <x-stat :label="__('Overdue')" :value="format_amount($aging['totals']['total'] - $aging['totals']['current'])" :tone="$aging['totals']['total'] - $aging['totals']['current'] > 0 ? 'red' : 'slate'" />
        <x-stat :label="__('Balance of account 401')" :value="format_amount($aging['ledger_balance'])" :hint="__('Posted entries up to this date')" />
        <x-stat :label="__('Difference')" :value="format_amount($aging['difference'])" :tone="abs($aging['difference']) < 0.01 ? 'green' : 'red'"
                :hint="abs($aging['difference']) < 0.01 ? __('The bills and the ledger agree') : __('Something was posted to 401 outside supplier bills')" />
    </div>

    @if(abs($aging['difference']) >= 0.01)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">
            {{ __('The balance of 401 differs from the bills by :amount. Look in the general ledger of 401 for an entry typed by hand or posted by another module, and record it as a bill or correct it.', ['amount' => format_amount($aging['difference'])]) }}
        </div>
    @endif

    <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
        @include('admin.accounting.payables.bills._aging-table', ['links' => true, 'detail' => true])
    </div>
</div>
@endsection
