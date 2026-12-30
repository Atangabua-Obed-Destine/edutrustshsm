@extends('layouts.admin')

@section('title', $bill->exists ? __('Edit bill :number', ['number' => $bill->number]) : __('Enter a supplier bill'))
@section('breadcrumb', __('Accounting > Payables > Bills'))

@section('content')
@php
    $kind = old('kind', $bill->kind ?: 'bill');
    $openingLine = $bill->exists && $bill->isOpeningBalance() ? $bill->lines->first() : null;
    $lines = old('lines', $bill->exists && ! $bill->isOpeningBalance()
        ? $bill->lines->map(fn ($l) => ['description' => $l->description, 'expense_category_id' => $l->expense_category_id, 'amount' => (float) $l->amount])->all()
        : []);
    if (! $lines) {
        $lines = [['description' => '', 'expense_category_id' => '', 'amount' => '']];
    }
    $inputClass = 'w-full px-3 py-2 border border-gray-300 rounded-lg text-sm';
@endphp
<div class="space-y-4 max-w-5xl">
    <div>
        <h3 class="text-lg font-semibold text-gray-700">{{ $bill->exists ? __('Edit bill :number', ['number' => $bill->number]) : __('Enter a supplier bill') }}</h3>
        <p class="text-sm text-gray-500">{{ __('Saved as a draft, which posts nothing. Approving it, after a review of the ledger entry, posts the cost and the debt.') }}</p>
    </div>

    @include('admin.accounting.payables.partials.errors')

    <form method="POST" id="bill-form" action="{{ $bill->exists ? route('admin.supplier-bills.update', $bill) : route('admin.supplier-bills.store') }}"
          class="bg-white rounded-lg border border-gray-200">
        @csrf
        @if($bill->exists) @method('PUT') @endif

        <div class="p-5 grid grid-cols-1 md:grid-cols-4 gap-4">
            <fieldset class="md:col-span-4">
                <legend class="block text-sm font-medium text-gray-700 mb-1">{{ __('What is this?') }}</legend>
                <div class="flex flex-wrap gap-6 text-sm text-gray-700">
                    <label class="flex items-center gap-2"><input type="radio" name="kind" value="bill" class="kind-choice" @checked($kind === 'bill')> {{ __('A bill from a supplier') }}</label>
                    <label class="flex items-center gap-2"><input type="radio" name="kind" value="opening_balance" class="kind-choice" @checked($kind === 'opening_balance')> {{ __('An opening balance: owed before the school started using this screen') }}</label>
                </div>
            </fieldset>

            <div class="md:col-span-2">
                <label for="supplier_id" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Supplier') }} <span class="text-red-600">*</span></label>
                <select id="supplier_id" name="supplier_id" required style="appearance:auto;-webkit-appearance:menulist;" class="{{ $inputClass }}">
                    <option value="">{{ __('Select') }}</option>
                    @foreach($suppliers as $s)
                        <option value="{{ $s->id }}" data-terms="{{ (int) $s->payment_terms_days }}" @selected(old('supplier_id', $bill->supplier_id) == $s->id)>{{ $s->name }}</option>
                    @endforeach
                </select>
                @can('supplier.create')
                    <a href="{{ route('admin.suppliers.create') }}" target="_blank" class="mt-1 inline-block text-xs text-blue-600 hover:underline">{{ __('Add a supplier') }}</a>
                @endcan
            </div>
            <div class="md:col-span-2">
                <label for="supplier_reference" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Their invoice number') }}</label>
                <input type="text" id="supplier_reference" name="supplier_reference" maxlength="100" value="{{ old('supplier_reference', $bill->supplier_reference) }}" class="{{ $inputClass }}">
                <p class="mt-1 text-xs text-gray-500">{{ __('Checked per supplier, so one invoice cannot be entered twice.') }}</p>
            </div>
            <div>
                <label for="bill_date" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Bill date') }} <span class="text-red-600">*</span></label>
                <input type="date" id="bill_date" name="bill_date" required max="{{ now()->toDateString() }}"
                       value="{{ old('bill_date', $bill->bill_date?->toDateString() ?? now()->toDateString()) }}" class="{{ $inputClass }}">
            </div>
            <div>
                <label for="due_date" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Due date') }}</label>
                <input type="date" id="due_date" name="due_date" value="{{ old('due_date', $bill->due_date?->toDateString()) }}" class="{{ $inputClass }}">
                <p class="mt-1 text-xs text-gray-500" id="due-hint">{{ __('Empty: from the supplier\'s payment terms.') }}</p>
            </div>
            <div class="md:col-span-2">
                <label for="description" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Description') }}</label>
                <input type="text" id="description" name="description" maxlength="255" value="{{ old('description', $bill->description) }}" class="{{ $inputClass }}">
            </div>
        </div>

        {{-- The lines of a bill --}}
        <div id="bill-lines" class="border-t border-gray-100 p-5 space-y-2 {{ $kind === 'opening_balance' ? 'hidden' : '' }}">
            <h4 class="text-sm font-semibold text-gray-700">{{ __('Lines') }}</h4>
            <p class="text-xs text-gray-500">{{ __('Each line is filed under an expense category, which decides the ledger account and the budget line, exactly as an expense does. A category with no ledger account mapped cannot be approved.') }}</p>
            <table class="w-full text-sm" id="lines-table">
                <thead class="text-xs text-gray-500 uppercase">
                    <tr>
                        <th class="py-2 pr-3 text-left w-2/5">{{ __('Expense category') }} <span class="text-red-600">*</span></th>
                        <th class="py-2 pr-3 text-left">{{ __('Description') }}</th>
                        <th class="py-2 pr-3 text-right w-44">{{ __('Amount') }} <span class="text-red-600">*</span></th>
                        <th class="py-2 w-10"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($lines as $i => $line)
                        <tr class="bill-line">
                            <td class="py-1 pr-3">
                                <select name="lines[{{ $i }}][expense_category_id]" style="appearance:auto;-webkit-appearance:menulist;" class="line-category {{ $inputClass }}">
                                    <option value="">{{ __('Select') }}</option>
                                    @foreach($categories as $c)
                                        <option value="{{ $c->id }}" @selected(($line['expense_category_id'] ?? '') == $c->id)>{{ $c->title }}{{ in_array($c->id, $mappedCategories, true) ? '' : ' - '.__('no ledger account mapped') }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td class="py-1 pr-3"><input type="text" name="lines[{{ $i }}][description]" maxlength="255" value="{{ $line['description'] ?? '' }}" class="{{ $inputClass }}"></td>
                            <td class="py-1 pr-3"><input type="number" step="0.01" min="0" name="lines[{{ $i }}][amount]" value="{{ $line['amount'] ?? '' }}" class="line-amount text-right {{ $inputClass }}"></td>
                            <td class="py-1 text-right"><button type="button" class="remove-line text-gray-400 hover:text-red-600 px-2" aria-label="{{ __('Remove line') }}">&times;</button></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td class="pt-2"><button type="button" id="add-line" class="border border-gray-300 bg-white hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Add a line') }}</button></td>
                        <td class="pt-2 pr-3 text-right font-medium text-gray-700">{{ __('Total') }}</td>
                        <td class="pt-2 pr-3 text-right font-semibold tabular-nums" id="lines-total">0</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        {{-- An opening balance --}}
        <div id="opening-fields" class="border-t border-gray-100 p-5 grid grid-cols-1 md:grid-cols-4 gap-4 {{ $kind === 'opening_balance' ? '' : 'hidden' }}">
            <p class="md:col-span-4 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-600">{{ __('An opening balance is what the school already owed this supplier on the day it started using this screen. It is paid and aged like any bill, but it was an earlier year\'s cost: it is set against an equity account and never touches this year\'s budget.') }}</p>
            <div class="md:col-span-2">
                <label for="opening_account_id" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Set against') }} <span class="text-red-600">*</span></label>
                <select id="opening_account_id" name="opening_account_id" data-find style="appearance:auto;-webkit-appearance:menulist;" class="{{ $inputClass }}">
                    <option value="">{{ __('Select') }}</option>
                    @foreach($openingAccounts as $acc)
                        <option value="{{ $acc->id }}" @selected(old('opening_account_id', $openingLine->account_id ?? $defaultOpeningAccountId) == $acc->id)>{{ $acc->account_code }} {{ $acc->account_name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="opening_amount" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Amount owed') }} <span class="text-red-600">*</span></label>
                <input type="number" step="0.01" min="0" id="opening_amount" name="opening_amount" value="{{ old('opening_amount', $openingLine ? (float) $openingLine->amount : '') }}" class="text-right {{ $inputClass }}">
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2 border-t border-gray-100 bg-gray-50 px-5 py-3 rounded-b-lg">
            <button type="submit" name="after" value="draft" class="border border-gray-300 bg-white hover:bg-gray-100 px-4 py-2 rounded-lg text-sm font-medium">{{ __('Save as draft') }}</button>
            @can('supplier-bill.approve')
                <button type="submit" name="after" value="approve" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Save and review for approval') }}</button>
            @endcan
            <a href="{{ $bill->exists ? route('admin.supplier-bills.show', $bill) : route('admin.supplier-bills.index') }}" class="ml-auto text-sm text-gray-600 hover:underline">{{ __('Cancel') }}</a>
        </div>
    </form>
</div>

<template id="line-template">
    <tr class="bill-line">
        <td class="py-1 pr-3">
            <select name="lines[__i__][expense_category_id]" style="appearance:auto;-webkit-appearance:menulist;" class="line-category {{ $inputClass }}">
                <option value="">{{ __('Select') }}</option>
                @foreach($categories as $c)
                    <option value="{{ $c->id }}">{{ $c->title }}{{ in_array($c->id, $mappedCategories, true) ? '' : ' - '.__('no ledger account mapped') }}</option>
                @endforeach
            </select>
        </td>
        <td class="py-1 pr-3"><input type="text" name="lines[__i__][description]" maxlength="255" class="{{ $inputClass }}"></td>
        <td class="py-1 pr-3"><input type="number" step="0.01" min="0" name="lines[__i__][amount]" class="line-amount text-right {{ $inputClass }}"></td>
        <td class="py-1 text-right"><button type="button" class="remove-line text-gray-400 hover:text-red-600 px-2" aria-label="{{ __('Remove line') }}">&times;</button></td>
    </tr>
</template>
@endsection

@push('scripts')
<script>
(function () {
    const tbody = document.querySelector('#lines-table tbody');
    let next = tbody.querySelectorAll('tr').length;
    const fmt = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 });
    const T = { fromTerms: @js(__('Empty: due :date, from the supplier\'s terms.')), noTerms: @js(__('Empty: from the supplier\'s payment terms.')) };

    function total() {
        let sum = 0;
        tbody.querySelectorAll('.line-amount').forEach((i) => { sum += parseFloat(i.value) || 0; });
        document.getElementById('lines-total').textContent = fmt.format(Math.round(sum));
    }

    document.getElementById('add-line').addEventListener('click', () => {
        tbody.insertAdjacentHTML('beforeend', document.getElementById('line-template').innerHTML.replace(/__i__/g, next++));
    });
    tbody.addEventListener('click', (e) => {
        const btn = e.target.closest('.remove-line');
        if (!btn) return;
        if (tbody.querySelectorAll('tr').length > 1) {
            btn.closest('tr').remove();
        } else {
            btn.closest('tr').querySelectorAll('input, select').forEach((i) => { i.value = ''; });
        }
        total();
    });
    tbody.addEventListener('input', total);
    total();

    // Bill or opening balance.
    function kind() {
        const opening = document.querySelector('.kind-choice[value="opening_balance"]').checked;
        document.getElementById('bill-lines').classList.toggle('hidden', opening);
        document.getElementById('opening-fields').classList.toggle('hidden', !opening);
    }
    document.querySelectorAll('.kind-choice').forEach((r) => r.addEventListener('change', kind));

    // What an empty due date will become.
    const supplier = document.getElementById('supplier_id');
    const billDate = document.getElementById('bill_date');
    function dueHint() {
        const opt = supplier.selectedOptions[0];
        const hint = document.getElementById('due-hint');
        if (!opt || !opt.value || !billDate.value) { hint.textContent = T.noTerms; return; }
        const d = new Date(billDate.value + 'T00:00:00');
        d.setDate(d.getDate() + (parseInt(opt.dataset.terms, 10) || 0));
        const p = (n) => String(n).padStart(2, '0');
        hint.textContent = T.fromTerms.replace(':date', p(d.getDate()) + '/' + p(d.getMonth() + 1) + '/' + d.getFullYear());
    }
    supplier.addEventListener('change', dueHint);
    billDate.addEventListener('change', dueHint);
    dueHint();
})();
</script>
@endpush
