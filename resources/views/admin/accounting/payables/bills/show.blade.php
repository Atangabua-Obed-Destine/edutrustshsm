@extends('layouts.admin')

@section('title', __('Bill :number', ['number' => $bill->number]))
@section('breadcrumb', __('Accounting > Payables > Bills'))

@section('content')
@php
    $overdue = $bill->isApproved() && $owed > 0.005 && $bill->due_date->toDateString() < now()->toDateString();
@endphp
<div class="space-y-4 max-w-5xl">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">
                {{ $bill->isOpeningBalance() ? __('Opening balance') : __('Supplier bill') }} {{ $bill->number }}
                @include('admin.accounting.payables.partials.state', ['state' => $state, 'overdue' => $overdue])
            </h3>
            <p class="text-sm text-gray-500">{{ $bill->supplier->name ?? '—' }}@if($bill->supplier_reference) · {{ __('Their invoice') }} {{ $bill->supplier_reference }}@endif</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('admin.supplier-bills.index') }}" class="border border-gray-300 bg-white hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Back to bills') }}</a>

            @if($bill->isDraft())
                @can('supplier-bill.create')
                    <a href="{{ route('admin.supplier-bills.edit', $bill) }}" class="border border-gray-300 bg-white hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Edit') }}</a>
                    <form method="POST" action="{{ route('admin.supplier-bills.destroy', $bill) }}" data-ask="{{ __('Delete this draft? It has posted nothing, so nothing else changes.') }}">
                        @csrf @method('DELETE')
                        <button type="submit" class="border border-red-200 bg-white text-red-700 hover:bg-red-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Delete draft') }}</button>
                    </form>
                @endcan
                @can('supplier-bill.approve')
                    <form id="approve-form" method="POST" action="{{ route('admin.supplier-bills.approve', $bill) }}" class="hidden">@csrf</form>
                    <button type="button" id="approve-trigger" class="bg-slate-800 hover:bg-slate-900 text-white px-3 py-1.5 rounded-lg text-sm font-medium"
                            data-review-url="{{ route('admin.supplier-bills.preview-approve', $bill) }}"
                            data-confirm-form="approve-form"
                            data-confirm-label="{{ __('Approve and post') }}"
                            data-confirm-check="{{ __('I have checked the supplier, the invoice number, the amounts and the ledger entry, and confirm this bill is correct.') }}">{{ __('Review and approve') }}</button>
                @endcan
            @endif

            @if($bill->isApproved() && $owed > 0.005)
                @can('supplier-bill.pay')
                    <a href="{{ route('admin.supplier-payments.create', ['supplier_id' => $bill->supplier_id, 'bill_id' => $bill->id]) }}" class="bg-slate-800 hover:bg-slate-900 text-white px-3 py-1.5 rounded-lg text-sm font-medium">{{ __('Pay this bill') }}</a>
                @endcan
            @endif

            @if($bill->isApproved())
                @can('supplier-bill.void')
                    <form id="void-form" method="POST" action="{{ route('admin.supplier-bills.void', $bill) }}" class="hidden">@csrf</form>
                    <button type="button" class="border border-red-200 bg-white text-red-700 hover:bg-red-50 px-3 py-1.5 rounded-lg text-sm"
                            data-review-url="{{ route('admin.supplier-bills.preview-void', $bill) }}"
                            data-confirm-form="void-form"
                            data-confirm-label="{{ __('Void and reverse') }}"
                            data-confirm-tone="danger"
                            data-needs-reason="1"
                            data-reason-field="reason"
                            data-confirm-check="{{ __('I understand this reverses the bill in the ledger and on its budget line.') }}">{{ __('Void') }}</button>
                @endcan
            @endif
        </div>
    </div>

    @include('admin.accounting.payables.partials.errors')

    @if($bill->isDraft())
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">{{ __('This is a draft. It posts nothing to the ledger and is not owed until it is approved.') }}</div>
    @endif
    @if($duplicate)
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">
            {{ __('Invoice :ref from this supplier is already entered as :number. One invoice cannot be entered twice.', ['ref' => $bill->supplier_reference, 'number' => $duplicate->number]) }}
            <a href="{{ route('admin.supplier-bills.show', $duplicate) }}" class="underline">{{ __('Open it') }}</a>
        </div>
    @endif
    @if($bill->isVoid())
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">
            {{ __('Voided on :date by :name.', ['date' => format_date($bill->voided_at, true), 'name' => $bill->voider->full_name ?? '—']) }}
            {{ __('Reason') }}: {{ $bill->void_reason ?: '—' }}
        </div>
    @endif

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <x-stat :label="__('Total')" :value="format_amount($bill->total)" />
        <x-stat :label="__('Paid')" :value="$bill->isApproved() ? format_amount((float) $bill->total - $owed) : '—'" tone="green" />
        <x-stat :label="__('Still owed')" :value="$bill->isApproved() ? format_amount($owed) : '—'" :tone="$overdue ? 'red' : 'blue'" />
        <x-stat :label="__('Due date')" :value="format_date($bill->due_date)" :tone="$overdue ? 'red' : 'slate'" :hint="__('Billed :date', ['date' => format_date($bill->bill_date)])" />
    </div>

    <div class="bg-white rounded-lg border border-gray-200 p-5 grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-2 text-sm">
        <dl class="space-y-1.5">
            <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Supplier') }}</dt><dd class="text-gray-800">
                @if($bill->supplier)<a href="{{ route('admin.suppliers.statement', $bill->supplier) }}" class="text-blue-600 hover:underline">{{ $bill->supplier->name }}</a>@else — @endif
                @if($bill->supplier?->tax_number)<span class="text-gray-500"> · {{ __('NIU') }} {{ $bill->supplier->tax_number }}</span>@endif
            </dd></div>
            <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Their invoice') }}</dt><dd class="text-gray-800">{{ $bill->supplier_reference ?: '—' }}</dd></div>
            <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Description') }}</dt><dd class="text-gray-800">{{ $bill->description ?: '—' }}</dd></div>
        </dl>
        <dl class="space-y-1.5">
            <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Entered') }}</dt><dd class="text-gray-800">{{ $bill->creator->full_name ?? '—' }}, {{ format_date($bill->created_at, true) }}</dd></div>
            @if($bill->approved_at)
                <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Approved') }}</dt><dd class="text-gray-800">{{ $bill->approver->full_name ?? '—' }}, {{ format_date($bill->approved_at, true) }}</dd></div>
            @endif
            @if($bill->journalEntry)
                <div class="flex gap-3"><dt class="w-36 text-gray-500">{{ __('Ledger') }}</dt><dd class="text-gray-800">
                    <a href="{{ route('admin.journal-entries.show', $bill->journalEntry) }}" class="text-blue-600 hover:underline">{{ $bill->journalEntry->entry_number }}</a>
                    <span class="text-gray-500">({{ format_date($bill->journalEntry->entry_date) }})</span>
                    @if($bill->voidJournalEntry)
                        · {{ __('reversed by') }} <a href="{{ route('admin.journal-entries.show', $bill->voidJournalEntry) }}" class="text-blue-600 hover:underline">{{ $bill->voidJournalEntry->entry_number }}</a>
                    @endif
                </dd></div>
            @endif
        </dl>
    </div>

    <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
        <div class="px-4 py-2 border-b border-gray-100 text-sm font-semibold text-gray-700">{{ __('Lines') }}</div>
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                <tr>
                    <th class="px-4 py-2 text-left w-10">#</th>
                    <th class="px-4 py-2 text-left">{{ $bill->isOpeningBalance() ? __('Set against') : __('Expense category') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Ledger account') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @foreach($bill->lines as $line)
                    <tr>
                        <td class="px-4 py-2 text-gray-500">{{ $line->line_number }}</td>
                        <td class="px-4 py-2">{{ $bill->isOpeningBalance() ? __('Opening balance') : ($line->category->title ?? '—') }}</td>
                        <td class="px-4 py-2 text-gray-600">{{ $line->description ?: '—' }}</td>
                        <td class="px-4 py-2">
                            @if($line->account)
                                {{ $line->account->account_code }} {{ $line->account->account_name }}
                            @elseif(array_key_exists($line->id, $mapped))
                                @if($mapped[$line->id])
                                    <span class="text-gray-500">{{ $mapped[$line->id]->account_code }} {{ $mapped[$line->id]->account_name }} ({{ __('on approval') }})</span>
                                @else
                                    <span class="text-red-700">{{ __('No ledger account mapped: approval will be refused') }}</span>
                                @endif
                            @else
                                —
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($line->amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="border-t border-gray-200 font-semibold">
                <tr>
                    <td class="px-4 py-2" colspan="4">{{ __('Total') }}</td>
                    <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($bill->total) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>

    @if($bill->allocations->isNotEmpty())
        <div class="bg-white rounded-lg border border-gray-200 overflow-x-auto">
            <div class="px-4 py-2 border-b border-gray-100 text-sm font-semibold text-gray-700">{{ __('Payments') }}</div>
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                    <tr>
                        <th class="px-4 py-2 text-left">{{ __('Payment') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Date') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Reference') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('Applied to this bill') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($bill->allocations as $a)
                        <tr class="{{ $a->payment?->isVoid() ? 'text-gray-400' : '' }}">
                            <td class="px-4 py-2"><a href="{{ route('admin.supplier-payments.show', $a->supplier_payment_id) }}" class="text-blue-600 hover:underline">{{ $a->payment->number ?? '#' }}</a></td>
                            <td class="px-4 py-2">{{ $a->payment ? format_date($a->payment->payment_date) : '—' }}</td>
                            <td class="px-4 py-2">{{ $a->payment->reference ?? '—' }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($a->amount) }}</td>
                            <td class="px-4 py-2">{{ $a->payment?->isVoid() ? __('Void') : __('Posted') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

@include('admin.accounting.partials.review-dialog')

@if(request('review') === 'approve' && $bill->isDraft())
    @can('supplier-bill.approve')
        @push('scripts')
        <script>document.addEventListener('DOMContentLoaded', () => document.getElementById('approve-trigger')?.click());</script>
        @endpush
    @endcan
@endif
@endsection
