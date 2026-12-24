@extends('layouts.admin')

@section('title', __('Supplier payments'))
@section('breadcrumb', __('Accounting > Payables > Payments'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Supplier payments') }}</h3>
            <p class="text-sm text-gray-500">{{ __('Money paid to suppliers. A payment is never deleted: voiding it posts the reversing entry and the bills it settled are owed again.') }}</p>
        </div>
        @can('supplier-bill.pay')
            <a href="{{ route('admin.supplier-payments.create') }}" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Pay a supplier') }}</a>
        @endcan
    </div>

    @include('admin.accounting.payables.partials.nav')

    <form method="GET" class="bg-white rounded-lg border border-gray-200 p-3 flex flex-wrap items-end gap-3">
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
                <option value="posted" @selected(request('status') === 'posted')>{{ __('Posted') }}</option>
                <option value="void" @selected(request('status') === 'void')>{{ __('Void') }}</option>
            </select>
        </div>
        <button type="submit" class="border border-gray-300 bg-white hover:bg-gray-50 px-4 py-2 rounded-lg text-sm">{{ __('Filter') }}</button>
    </form>

    <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                <tr>
                    <th class="px-4 py-3 text-left">{{ __('Number') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Date') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Supplier') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Paid from') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Reference') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Amount') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($payments as $p)
                    <tr class="{{ $p->isVoid() ? 'text-gray-400' : '' }}">
                        <td class="px-4 py-2.5"><a href="{{ route('admin.supplier-payments.show', $p) }}" class="text-blue-600 hover:underline font-medium">{{ $p->number }}</a></td>
                        <td class="px-4 py-2.5 whitespace-nowrap">{{ format_date($p->payment_date) }}</td>
                        <td class="px-4 py-2.5">{{ $p->supplier->name ?? '—' }}</td>
                        <td class="px-4 py-2.5">{{ $p->paymentAccount->title ?? '—' }}</td>
                        <td class="px-4 py-2.5">{{ $p->reference ?: '—' }}</td>
                        <td class="px-4 py-2.5 text-right tabular-nums">{{ format_amount($p->amount) }}</td>
                        <td class="px-4 py-2.5">{{ $p->isVoid() ? __('Void') : __('Posted') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-8 text-center text-gray-500">{{ __('No supplier payments yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $payments->links() }}
</div>
@endsection
