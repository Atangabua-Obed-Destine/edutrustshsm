@extends('layouts.admin')

@section('title', __('Supplier payment :number', ['number' => $payment->number]))
@section('breadcrumb', __('Accounting > Payables > Payments'))

@section('content')
<div class="space-y-4 max-w-5xl">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">
                {{ __('Supplier payment :number', ['number' => $payment->number]) }}
                @if($payment->isVoid())
                    <span class="inline-block rounded border border-red-200 bg-red-50 px-1.5 py-0.5 text-xs font-medium text-red-700">{{ __('Void') }}</span>
                @else
                    <span class="inline-block rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-xs font-medium text-emerald-800">{{ __('Posted') }}</span>
                @endif
            </h3>
            <p class="text-sm text-gray-500">{{ $payment->supplier->name ?? '—' }} · {{ format_date($payment->payment_date) }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('admin.supplier-payments.index') }}" class="border border-gray-300 bg-white hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Back to payments') }}</a>
            <a href="{{ route('admin.supplier-payments.show', ['payment' => $payment, 'print' => 1]) }}" target="_blank" class="border border-gray-300 bg-white hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Print voucher') }}</a>
            @if(! $payment->isVoid())
                @can('supplier-bill.void')
                    <form id="void-payment-form" method="POST" action="{{ route('admin.supplier-payments.void', $payment) }}" class="hidden">@csrf</form>
                    <button type="button" class="border border-red-200 bg-white text-red-700 hover:bg-red-50 px-3 py-1.5 rounded-lg text-sm"
                            data-review-url="{{ route('admin.supplier-payments.preview-void', $payment) }}"
                            data-confirm-form="void-payment-form"
                            data-confirm-label="{{ __('Void and reverse') }}"
                            data-confirm-tone="danger"
                            data-needs-reason="1"
                            data-reason-field="reason"
                            data-confirm-check="{{ __('I understand the bills this payment settled will be owed again, and the money goes back into the account it was paid from.') }}">{{ __('Void payment') }}</button>
                @endcan
            @endif
        </div>
    </div>

    @include('admin.accounting.payables.partials.errors')

    @if($payment->isVoid())
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">
            {{ __('Voided on :date by :name.', ['date' => format_date($payment->voided_at, true), 'name' => $payment->voider->full_name ?? '—']) }}
            {{ __('Reason') }}: {{ $payment->void_reason ?: '—' }}
        </div>
    @endif

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <x-stat :label="__('Amount')" :value="format_amount($payment->amount)" tone="green" />
        <x-stat :label="__('Paid from')" :value="$payment->paymentAccount->title ?? '—'" :hint="$payment->cashAccount ? $payment->cashAccount->account_code.' '.$payment->cashAccount->account_name : null" />
        <x-stat :label="__('Method')" :value="$payment->payment_method ? __($payment->payment_method) : '—'" :hint="$payment->reference" />
        <x-stat :label="__('Bills settled')" :value="$payment->allocations->count()" />
    </div>

    <div class="bg-white rounded-lg border border-gray-200 p-5 grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-2 text-sm">
        <dl class="space-y-1.5">
            <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Supplier') }}</dt><dd>
                @if($payment->supplier)<a href="{{ route('admin.suppliers.statement', $payment->supplier) }}" class="text-blue-600 hover:underline">{{ $payment->supplier->name }}</a>@else — @endif
            </dd></div>
            <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Cheque or transfer number') }}</dt><dd>{{ $payment->reference ?: '—' }}</dd></div>
            <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Note') }}</dt><dd>{{ $payment->note ?: '—' }}</dd></div>
        </dl>
        <dl class="space-y-1.5">
            <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Entered') }}</dt><dd>{{ $payment->creator->full_name ?? '—' }}, {{ format_date($payment->created_at, true) }}</dd></div>
            @if($payment->journalEntry)
                <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Ledger') }}</dt><dd>
                    <a href="{{ route('admin.journal-entries.show', $payment->journalEntry) }}" class="text-blue-600 hover:underline">{{ $payment->journalEntry->entry_number }}</a>
                    <span class="text-gray-500">({{ format_date($payment->journalEntry->entry_date) }})</span>
                    @if($payment->voidJournalEntry)
                        · {{ __('reversed by') }} <a href="{{ route('admin.journal-entries.show', $payment->voidJournalEntry) }}" class="text-blue-600 hover:underline">{{ $payment->voidJournalEntry->entry_number }}</a>
                    @endif
                </dd></div>
            @endif
        </dl>
    </div>

    <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
        <div class="px-4 py-2 border-b border-gray-100 text-sm font-semibold text-gray-700">{{ __('Bills this payment settles') }}</div>
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Bill') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Their invoice') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Due date') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Bill total') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Applied') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Still owed now') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @foreach($payment->allocations as $a)
                    <tr>
                        <td class="px-4 py-2"><a href="{{ route('admin.supplier-bills.show', $a->supplier_bill_id) }}" class="text-blue-600 hover:underline">{{ $a->bill->number ?? '#' }}</a></td>
                        <td class="px-4 py-2 text-gray-600">{{ $a->bill->supplier_reference ?? '—' }}</td>
                        <td class="px-4 py-2">{{ $a->bill ? format_date($a->bill->due_date) : '—' }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($a->bill->total ?? 0) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($a->amount) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($owed[$a->supplier_bill_id] ?? 0) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

@include('admin.accounting.partials.review-dialog')
@endsection
