@extends('layouts.admin')

@section('title', __('Suppliers'))
@section('breadcrumb', __('Accounting > Payables > Suppliers'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Suppliers') }}</h3>
            <p class="text-sm text-gray-500">{{ __('The people the school buys from on credit. What is owed is worked out from their approved bills and the payments against them.') }}</p>
        </div>
        @can('supplier.create')
            <a href="{{ route('admin.suppliers.create') }}" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Add supplier') }}</a>
        @endcan
    </div>

    @include('admin.accounting.payables.partials.nav')

    <form method="GET" class="bg-white rounded-lg border border-gray-200 p-3 flex flex-wrap items-end gap-3">
        <div>
            <label for="q" class="block text-xs text-gray-500 mb-1">{{ __('Search') }}</label>
            <input type="text" id="q" name="q" value="{{ request('q') }}" placeholder="{{ __('Name, phone or NIU') }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm w-64">
        </div>
        <div>
            <label for="status" class="block text-xs text-gray-500 mb-1">{{ __('Status') }}</label>
            <select id="status" name="status" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
                <option value="active" @selected(request('status', 'active') === 'active')>{{ __('Active') }}</option>
                <option value="inactive" @selected(request('status') === 'inactive')>{{ __('Inactive') }}</option>
                <option value="all" @selected(request('status') === 'all')>{{ __('All') }}</option>
            </select>
        </div>
        <button type="submit" class="border border-gray-300 bg-white hover:bg-gray-50 px-4 py-2 rounded-lg text-sm">{{ __('Filter') }}</button>
    </form>

    <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                <tr>
                    <th class="px-4 py-3 text-left">{{ __('Name') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Phone') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('NIU') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Payment terms') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Owed') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Status') }}</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($suppliers as $s)
                    <tr>
                        <td class="px-4 py-2.5 font-medium text-gray-800">{{ $s->name }}</td>
                        <td class="px-4 py-2.5 text-gray-600">{{ $s->phone ?: '—' }}</td>
                        <td class="px-4 py-2.5 text-gray-600">{{ $s->tax_number ?: '—' }}</td>
                        <td class="px-4 py-2.5 text-right text-gray-600">{{ $s->payment_terms_days ? __(':count days', ['count' => $s->payment_terms_days]) : __('On the bill date') }}</td>
                        <td class="px-4 py-2.5 text-right tabular-nums font-medium">{{ format_amount($owed[$s->id] ?? 0) }}</td>
                        <td class="px-4 py-2.5">{{ $s->is_active ? __('Active') : __('Inactive') }}</td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap space-x-3">
                            <a href="{{ route('admin.suppliers.statement', $s) }}" class="text-blue-600 hover:underline text-xs">{{ __('Statement') }}</a>
                            @can('supplier-bill.create')
                                <a href="{{ route('admin.supplier-bills.create', ['supplier_id' => $s->id]) }}" class="text-blue-600 hover:underline text-xs">{{ __('New bill') }}</a>
                            @endcan
                            @can('supplier.edit')
                                <a href="{{ route('admin.suppliers.edit', $s) }}" class="text-blue-600 hover:underline text-xs">{{ __('Edit') }}</a>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-8 text-center text-gray-500">{{ __('No suppliers yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $suppliers->links() }}
</div>
@endsection
