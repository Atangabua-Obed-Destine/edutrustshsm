@extends('layouts.admin')

@section('title', __('Pay a supplier'))
@section('breadcrumb', __('Accounting > Payables > Payments'))

@section('content')
@php
    $inputClass = 'w-full px-3 py-2 border border-gray-300 rounded-lg text-sm';
    $owedTotal = round($open->sum('owed'), 2);
    $mode = old('allocation_mode', $chosenBill ? 'chosen' : 'oldest');
    $oldAllocations = old('allocations', $chosenBill ? [$chosenBill => $open->firstWhere('id', $chosenBill)?->owed] : []);
    $defaultAmount = old('amount', $chosenBill ? $open->firstWhere('id', $chosenBill)?->owed : '');
@endphp
<div class="space-y-4 max-w-5xl">
    <div>
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Pay a supplier') }}</h3>
        <p class="text-sm text-gray-500">{{ __('The payment settles the supplier\'s approved bills, oldest due first unless you choose them. It cannot be more than is owed. You review the ledger entry before it is posted.') }}</p>
    </div>

    @include('admin.accounting.payables.partials.nav')
    @include('admin.accounting.payables.partials.errors')

    <form method="GET" action="{{ route('admin.supplier-payments.create') }}" class="bg-white rounded-lg border border-gray-200 p-4 flex flex-wrap items-end gap-3">
        <div class="min-w-[20rem]">
            <label for="pick-supplier" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Supplier') }} <span class="text-red-600">*</span></label>
            <select id="pick-supplier" name="supplier_id" onchange="this.form.submit()" style="appearance:auto;-webkit-appearance:menulist;" class="{{ $inputClass }}">
                <option value="">{{ __('Select') }}</option>
                @foreach($suppliers as $s)
                    <option value="{{ $s->id }}" @selected($supplier?->id === $s->id)>{{ $s->name }}{{ isset($owedBySupplier[$s->id]) ? ' - '.__('owed :amount', ['amount' => format_amount($owedBySupplier[$s->id])]) : '' }}</option>
                @endforeach
            </select>
        </div>
        <noscript><button type="submit" class="border border-gray-300 bg-white px-4 py-2 rounded-lg text-sm">{{ __('Show bills') }}</button></noscript>
    </form>

    @if($supplier)
        @if($open->isEmpty())
            <div class="rounded-lg border border-gray-200 bg-white px-4 py-6 text-center text-sm text-gray-500">{{ __('Nothing is owed to :supplier: there is no approved bill left to pay.', ['supplier' => $supplier->name]) }}</div>
        @else
            <form method="POST" id="pay-form" action="{{ route('admin.supplier-payments.store') }}" class="bg-white rounded-lg border border-gray-200">
                @csrf
                <input type="hidden" name="supplier_id" value="{{ $supplier->id }}">

                <div class="p-5 grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div>
                        <label for="payment_date" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Date') }} <span class="text-red-600">*</span></label>
                        <input type="date" id="payment_date" name="payment_date" required max="{{ now()->toDateString() }}" value="{{ old('payment_date', now()->toDateString()) }}" class="{{ $inputClass }}">
                    </div>
                    <div>
                        <label for="amount" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Amount') }} <span class="text-red-600">*</span></label>
                        <input type="number" id="amount" name="amount" required min="0.01" step="0.01" max="{{ $owedTotal }}" value="{{ $defaultAmount }}" class="text-right {{ $inputClass }}">
                        <p class="mt-1 text-xs text-gray-500">{{ __('Owed in all: :amount', ['amount' => format_amount($owedTotal)]) }}</p>
                    </div>
                    <div class="md:col-span-2">
                        <label for="payment_account_id" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Paid from') }} <span class="text-red-600">*</span></label>
                        <select id="payment_account_id" name="payment_account_id" required style="appearance:auto;-webkit-appearance:menulist;" class="{{ $inputClass }}">
                            <option value="">{{ __('Select') }}</option>
                            @foreach($paymentAccounts as $a)
                                <option value="{{ $a->id }}" @selected(old('payment_account_id') == $a->id)>{{ $a->title }} ({{ format_amount($a->current_balance) }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="payment_method" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Method') }}</label>
                        <select id="payment_method" name="payment_method" style="appearance:auto;-webkit-appearance:menulist;" class="{{ $inputClass }}">
                            <option value="">{{ __('Select') }}</option>
                            @foreach($methods as $m)
                                <option value="{{ $m }}" @selected(old('payment_method') === $m)>{{ __($m) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="reference" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Cheque or transfer number') }}</label>
                        <input type="text" id="reference" name="reference" maxlength="100" value="{{ old('reference') }}" class="{{ $inputClass }}">
                    </div>
                    <div class="md:col-span-2">
                        <label for="note" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Note') }}</label>
                        <input type="text" id="note" name="note" maxlength="1000" value="{{ old('note') }}" class="{{ $inputClass }}">
                    </div>
                </div>

                <div class="border-t border-gray-100 p-5 space-y-3">
                    <fieldset class="flex flex-wrap gap-6 text-sm text-gray-700">
                        <legend class="sr-only">{{ __('Which bills') }}</legend>
                        <label class="flex items-center gap-2"><input type="radio" name="allocation_mode" value="oldest" class="mode-choice" @checked($mode === 'oldest')> {{ __('Oldest due first') }}</label>
                        <label class="flex items-center gap-2"><input type="radio" name="allocation_mode" value="chosen" class="mode-choice" @checked($mode === 'chosen')> {{ __('The bills I choose') }}</label>
                    </fieldset>

                    <table class="w-full text-sm" id="open-bills">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                            <tr>
                                <th class="px-3 py-2 text-left">{{ __('Bill') }}</th>
                                <th class="px-3 py-2 text-left">{{ __('Their invoice') }}</th>
                                <th class="px-3 py-2 text-left">{{ __('Bill date') }}</th>
                                <th class="px-3 py-2 text-left">{{ __('Due date') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('Total') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('Owed') }}</th>
                                <th class="px-3 py-2 text-right w-44">{{ __('Pay now') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach($open as $b)
                                <tr>
                                    <td class="px-3 py-2"><a href="{{ route('admin.supplier-bills.show', $b->id) }}" target="_blank" class="text-blue-600 hover:underline">{{ $b->number }}</a></td>
                                    <td class="px-3 py-2 text-gray-600">{{ $b->supplier_reference ?: '—' }}</td>
                                    <td class="px-3 py-2">{{ format_date($b->bill_date) }}</td>
                                    <td class="px-3 py-2 {{ $b->due_date < now()->toDateString() ? 'text-red-700 font-medium' : '' }}">{{ format_date($b->due_date) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ format_amount($b->total) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums font-medium">{{ format_amount($b->owed) }}</td>
                                    <td class="px-3 py-1.5">
                                        <input type="number" step="0.01" min="0" max="{{ $b->owed }}" name="allocations[{{ $b->id }}]"
                                               value="{{ $oldAllocations[$b->id] ?? '' }}" data-owed="{{ $b->owed }}" class="allocation text-right {{ $inputClass }}">
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="flex flex-wrap items-center gap-2 border-t border-gray-100 bg-gray-50 px-5 py-3 rounded-b-lg">
                    <button type="button" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium"
                            data-review-url="{{ route('admin.supplier-payments.preview') }}"
                            data-review-form="pay-form"
                            data-confirm-form="pay-form"
                            data-confirm-label="{{ __('Record and post the payment') }}"
                            data-confirm-check="{{ __('I have checked the amount, the account it is paid from and the bills it settles.') }}">{{ __('Review payment') }}</button>
                    <span class="text-xs text-gray-500">{{ __('Nothing is posted until you have reviewed the entry and confirmed it.') }}</span>
                    <a href="{{ route('admin.supplier-bills.index') }}" class="ml-auto text-sm text-gray-600 hover:underline">{{ __('Cancel') }}</a>
                </div>
            </form>
        @endif
    @endif
</div>

@include('admin.accounting.partials.review-dialog')
@endsection

@push('scripts')
<script>
(function () {
    const form = document.getElementById('pay-form');
    if (!form) return;
    const amount = document.getElementById('amount');
    const inputs = form.querySelectorAll('.allocation');

    // Chosen bills: the amount is what is put against them. Oldest first:
    // the bill inputs are not sent.
    function mode() {
        const chosen = form.querySelector('.mode-choice[value="chosen"]').checked;
        inputs.forEach((i) => { i.disabled = !chosen; i.classList.toggle('bg-gray-50', !chosen); });
        if (chosen) sum();
    }
    function sum() {
        let s = 0;
        inputs.forEach((i) => { s += parseFloat(i.value) || 0; });
        amount.value = s > 0 ? Math.round(s * 100) / 100 : '';
    }
    form.querySelectorAll('.mode-choice').forEach((r) => r.addEventListener('change', mode));
    inputs.forEach((i) => i.addEventListener('input', sum));
    mode();
})();
</script>
@endpush
