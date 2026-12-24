@extends('layouts.admin')

@section('title', __('Supplier bills'))
@section('breadcrumb', __('Accounting > Payables > Bills'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Supplier bills') }}</h3>
            <p class="text-sm text-gray-500">{{ __('A draft posts nothing. Approving posts the cost and the debt to 401; voiding posts the reversing entry. What is still owed is the bill less its payments.') }}</p>
        </div>
        <div class="flex gap-2">
            @can('supplier-bill.pay')
                <a href="{{ route('admin.supplier-payments.create') }}" class="border border-gray-300 bg-white hover:bg-gray-50 px-4 py-2 rounded-lg text-sm">{{ __('Pay a supplier') }}</a>
            @endcan
            @can('supplier-bill.create')
                <a href="{{ route('admin.supplier-bills.create') }}" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Enter a bill') }}</a>
            @endcan
        </div>
    </div>

    @include('admin.accounting.payables.partials.nav')

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <x-stat :label="__('Owed to suppliers')" :value="format_amount($totalOwed)" tone="blue" />
        <x-stat :label="__('Overdue')" :value="format_amount($overdueOwed)" :tone="$overdueOwed > 0 ? 'red' : 'slate'"
                :hint="trans_choice(':count bill|:count bills', $overdueCount, ['count' => $overdueCount])" />
        <x-stat :label="__('Drafts waiting')" :value="$draftCount" :tone="$draftCount > 0 ? 'amber' : 'slate'" :hint="__('Not posted until approved')" />
        <x-stat :label="__('Shown')" :value="$bills->total()" />
    </div>

    <form method="GET" class="bg-white rounded-lg border border-gray-200 p-3 flex flex-wrap items-end gap-3">
        <div>
            <label for="q" class="block text-xs text-gray-500 mb-1">{{ __('Search') }}</label>
            <input type="text" id="q" name="q" value="{{ request('q') }}" placeholder="{{ __('Number, invoice or description') }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm w-60">
        </div>
        <div>
            <label for="supplier_id" class="block text-xs text-gray-500 mb-1">{{ __('Supplier') }}</label>
            <select id="supplier_id" name="supplier_id" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
                <option value="">{{ __('All suppliers') }}</option>
                @foreach($suppliers as $s)
                    <option value="{{ $s->id }}" @selected(request('supplier_id') == $s->id)>{{ $s->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="status" class="block text-xs text-gray-500 mb-1">{{ __('Status') }}</label>
            <select id="status" name="status" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
                <option value="">{{ __('All') }}</option>
                <option value="draft" @selected(request('status') === 'draft')>{{ __('Draft') }}</option>
                <option value="approved" @selected(request('status') === 'approved')>{{ __('Approved') }}</option>
                <option value="unpaid" @selected(request('status') === 'unpaid')>{{ __('Still owed') }}</option>
                <option value="void" @selected(request('status') === 'void')>{{ __('Void') }}</option>
            </select>
        </div>
        <label class="flex items-center gap-2 text-sm text-gray-700 pb-2">
            <input type="checkbox" name="overdue" value="1" class="rounded border-gray-300" @checked(request()->boolean('overdue'))>
            {{ __('Overdue only') }}
        </label>
        <button type="submit" class="border border-gray-300 bg-white hover:bg-gray-50 px-4 py-2 rounded-lg text-sm">{{ __('Filter') }}</button>
    </form>

    <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                <tr>
                    <th class="px-4 py-3 text-left">{{ __('Number') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Supplier') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Their invoice') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Bill date') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Due date') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Total') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Owed') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($bills as $bill)
                    @php
                        $billOwed = $bill->isApproved() ? (float) ($owed[$bill->id] ?? 0) : null;
                        $state = $payables->paymentState($bill, $billOwed ?? 0.0);
                        $overdue = $bill->isApproved() && $billOwed > 0.005 && $bill->due_date->toDateString() < now()->toDateString();
                    @endphp
                    <tr class="{{ $bill->isVoid() ? 'text-gray-400' : '' }}">
                        <td class="px-4 py-2.5 whitespace-nowrap"><a href="{{ route('admin.supplier-bills.show', $bill) }}" class="text-blue-600 hover:underline font-medium">{{ $bill->number }}</a>
                            @if($bill->isOpeningBalance())<span class="ml-1 text-xs text-gray-500">{{ __('Opening balance') }}</span>@endif</td>
                        <td class="px-4 py-2.5">{{ $bill->supplier->name ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-gray-600">{{ $bill->supplier_reference ?: '—' }}</td>
                        <td class="px-4 py-2.5 whitespace-nowrap">{{ format_date($bill->bill_date) }}</td>
                        <td class="px-4 py-2.5 whitespace-nowrap {{ $overdue ? 'text-red-700 font-medium' : '' }}">{{ format_date($bill->due_date) }}</td>
                        <td class="px-4 py-2.5 text-right tabular-nums">{{ format_amount($bill->total) }}</td>
                        <td class="px-4 py-2.5 text-right tabular-nums font-medium">{{ $billOwed === null ? '—' : format_amount($billOwed) }}</td>
                        <td class="px-4 py-2.5 whitespace-nowrap">@include('admin.accounting.payables.partials.state', ['state' => $state, 'overdue' => $overdue])</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">{{ __('No bills match.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $bills->links() }}
</div>
@endsection
