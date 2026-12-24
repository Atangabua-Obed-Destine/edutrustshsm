@extends('layouts.admin')

@section('title', __('Supplier statement').' - '.$supplier->name)
@section('breadcrumb', __('Accounting > Payables > Suppliers > Statement'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Statement of account') }}: {{ $supplier->name }}</h3>
            <p class="text-sm text-gray-500">{{ __('Bills and payments in the order the ledger recorded them, with what was owed after each.') }}</p>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('admin.suppliers.statement', ['supplier' => $supplier, 'from' => $statement['from'], 'to' => $statement['to'], 'print' => 1]) }}" target="_blank"
               class="border border-gray-300 bg-white hover:bg-gray-50 px-4 py-2 rounded-lg text-sm">{{ __('Print') }}</a>
            @can('supplier-bill.pay')
                @if($owedNow > 0)
                    <a href="{{ route('admin.supplier-payments.create', ['supplier_id' => $supplier->id]) }}" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Pay this supplier') }}</a>
                @endif
            @endcan
        </div>
    </div>

    @include('admin.accounting.payables.partials.nav')

    <form method="GET" class="bg-white rounded-lg border border-gray-200 p-3 flex flex-wrap items-end gap-3">
        <div>
            <label for="from" class="block text-xs text-gray-500 mb-1">{{ __('From') }}</label>
            <input type="date" id="from" name="from" value="{{ $statement['from'] }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <div>
            <label for="to" class="block text-xs text-gray-500 mb-1">{{ __('To') }}</label>
            <input type="date" id="to" name="to" value="{{ $statement['to'] }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <button type="submit" class="border border-gray-300 bg-white hover:bg-gray-50 px-4 py-2 rounded-lg text-sm">{{ __('Show') }}</button>
    </form>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <x-stat :label="__('Owed at the start')" :value="format_amount($statement['opening'])" :hint="format_date($statement['from'])" />
        <x-stat :label="__('Billed')" :value="format_amount($statement['billed'])" tone="blue" />
        <x-stat :label="__('Paid')" :value="format_amount($statement['paid'])" tone="green" />
        <x-stat :label="__('Owed at the end')" :value="format_amount($statement['closing'])" tone="amber" :hint="format_date($statement['to'])" />
    </div>

    <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
        @include('admin.accounting.payables.suppliers._statement-table', ['links' => true])
    </div>
</div>
@endsection
