@extends('layouts.admin')

@section('title', __('Account Mapping Settings'))
@section('breadcrumb', __('Accounting > Transaction Mappings'))

@php
    $acctOptions = function ($selected) use ($accounts) {
        $selected = is_scalar($selected) ? (string) $selected : '';
        $html = '<option value="">' . __('Select an account') . '</option>';
        foreach ($accounts as $a) {
            $sel = (string) $selected === (string) $a->id ? 'selected' : '';
            $html .= "<option value=\"{$a->id}\" {$sel}>{$a->account_code} — {$a->account_name}</option>";
        }
        return $html;
    };
@endphp

@section('content')
<div class="space-y-4">
    <div class="flex items-center justify-between">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Account Mapping Settings') }}</h3>
            <p class="text-sm text-gray-500">{{ __('Configure the debit/credit accounts used to auto-post each category.') }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if($blank > 0 && auth()->user()->can('account-mapping.edit'))
            <form method="POST" action="{{ route('admin.account-mappings.fill-usual') }}">
                @csrf
                <button type="submit" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Fill the blanks with the usual accounts') }}</button>
            </form>
            @endif
            <a href="{{ route('admin.account-mappings.unmapped') }}" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('View Unmapped') }}</a>
        </div>
    </div>

    <div class="bg-blue-50 border border-blue-200 text-blue-800 text-sm rounded-lg px-4 py-3">
        {{ __('For each row pick a Debit and Credit account, then Save all mappings at the bottom. New income/expense records and fee payments are posted to the ledger automatically using these rules.') }}
        {{ __('A category without a rule is not posted: it waits on the Unmapped screen and on Ledger Health until you map it.') }}
    </div>

    @php
        $sections = [
            // One rule per fee category (tuition, boarding, PTA levy...): a
            // category without a rule does not post and shows as unmapped.
            ['fee_payment', __('Fee Payments'), $groups['fee_payment'], 'bg-blue-600'],
            ['income', __('Income Categories'), $groups['income'], 'bg-green-600'],
            ['expense', __('Expense Categories'), $groups['expense'], 'bg-amber-500'],
            // Student credit rules were accepted by the controller but had no row
            // here, so they could not be configured without editing the database.
            ['student_credit', __('Over-payments Held as Credit'), collect([(object)['id' => null, 'title' => __('DR Cash/Bank → CR Student Advances (419)')]]), 'bg-indigo-600'],
            ['credit_applied', __('Credit Applied to Fees'), collect([(object)['id' => null, 'title' => __('DR Student Advances (419) → CR Fee Revenue')]]), 'bg-indigo-500'],
            ['arrears_collected', __('Arrears From Before the System, Collected'), collect([(object)['id' => null, 'title' => __('DR Cash/Bank → CR Pupils\' receivables (411)')]]), 'bg-teal-600'],
            ['credit_refund', __('Credit Refunded to Families'), collect([(object)['id' => null, 'title' => __('DR Student Advances (419) → CR Cash/Bank')]]), 'bg-indigo-400'],
        ];
    @endphp

    {{-- One form, one Save for the whole page (review C5). --}}
    <?php $canEdit = auth()->user()->can('account-mapping.edit'); $n = 0; ?>
    <form method="POST" action="{{ route('admin.account-mappings.save') }}" id="mappings-form" class="space-y-4" data-mappings-form>
    @csrf
    {{-- Always sent, so a Save with nothing changed is read as the whole page (W1). --}}
    <input type="hidden" name="bulk" value="1">
    @foreach($sections as [$type, $heading, $cats, $color])
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="bg-gray-50 border-b border-gray-200 text-gray-800 px-4 py-2.5 font-semibold text-sm">{{ $heading }}</div>
        <div class="divide-y divide-gray-100">
            @foreach($cats as $cat)
                <?php $m = $mappings->get($type . ':' . ($cat->id ?? 'all')); $i = $n++; ?>
                <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end px-4 py-3" data-map-row>
                    <input type="hidden" name="rows[{{ $i }}][mapping_type]" value="{{ $type }}">
                    <input type="hidden" name="rows[{{ $i }}][category_id]" value="{{ $cat->id }}">
                    <div class="md:col-span-4 pb-2">
                        <span class="text-sm font-medium text-gray-700">{{ $cat->title }}</span>
                        <span hidden class="ml-2 inline-flex px-2 py-0.5 rounded-full text-xs bg-amber-100 text-amber-800" data-changed-flag>{{ __('Changed') }}</span>
                    </div>
                    <div class="md:col-span-4">
                        <div class="flex items-end justify-between gap-2 mb-1"><label class="block text-xs text-gray-500">{{ ['expense' => __('Debit (Expense Account)'), 'credit_applied' => __('Debit (Student Advances)'), 'credit_refund' => __('Debit (Student Advances)')][$type] ?? __('Debit (Payment / Asset)') }}</label><span data-find-slot></span></div>
                        <select name="rows[{{ $i }}][debit_account_id]" data-find="toggle" data-saved="{{ $m?->debit_account_id }}" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">{!! $acctOptions(old("rows.$i.debit_account_id", $m?->debit_account_id)) !!}</select>
                    </div>
                    <div class="md:col-span-4">
                        <div class="flex items-end justify-between gap-2 mb-1"><label class="block text-xs text-gray-500">{{ ['expense' => __('Credit (Payment / Asset)'), 'student_credit' => __('Credit (Student Advances)'), 'credit_refund' => __('Credit (Payment / Asset)')][$type] ?? __('Credit (Revenue Account)') }}</label><span data-find-slot></span></div>
                        <select name="rows[{{ $i }}][credit_account_id]" data-find="toggle" data-saved="{{ $m?->credit_account_id }}" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">{!! $acctOptions(old("rows.$i.credit_account_id", $m?->credit_account_id)) !!}</select>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
    @endforeach
    </form>
</div>

@if($canEdit)
@push('bottom-bar')
{{-- Below main, so it stays in view on a phone too (W3). --}}
<div data-bottom-bar class="bg-white border-t border-gray-200 shadow-sm px-4 lg:px-6 py-2 flex flex-wrap items-center justify-end gap-3">
    <span class="text-xs font-medium text-amber-800" data-changed-count hidden></span>
    <span class="text-xs text-gray-500" data-changed-none>{{ __('Change a row to save it.') }}</span>
    <button type="submit" form="mappings-form" data-save-all disabled class="bg-slate-800 hover:bg-slate-900 disabled:opacity-40 disabled:cursor-not-allowed text-white px-5 py-2 rounded-lg text-sm font-medium">{{ __('Save all mappings') }}</button>
</div>
@endpush
@endif

{{-- Changed rows are marked and counted; only they are sent (review V1). --}}
<script>
document.addEventListener('DOMContentLoaded', function () {
    var form = document.querySelector('[data-mappings-form]');
    if (!form) return;
    var rows = Array.prototype.slice.call(form.querySelectorAll('[data-map-row]'));
    var count = document.querySelector('[data-changed-count]');
    var none = document.querySelector('[data-changed-none]');
    var save = document.querySelector('[data-save-all]');
    var one = @json(__('1 row changed')), many = @json(__(':count rows changed'));
    function changed(row) {
        return Array.prototype.some.call(row.querySelectorAll('select[data-saved]'), function (s) { return s.value !== s.dataset.saved; });
    }
    function mark() {
        var n = 0;
        rows.forEach(function (row) {
            var c = changed(row);
            if (c) n++;
            row.classList.toggle('bg-amber-50', c);
            row.querySelector('[data-changed-flag]').hidden = !c;
        });
        if (count) { count.hidden = n === 0; count.textContent = n === 1 ? one : many.replace(':count', n); }
        if (none) none.hidden = n > 0;
        // Nothing changed: nothing to save (W1).
        if (save) save.disabled = n === 0;
    }
    form.addEventListener('change', mark);
    form.addEventListener('submit', function () {
        rows.forEach(function (row) {
            if (!changed(row)) row.querySelectorAll('input, select').forEach(function (el) { el.disabled = true; });
        });
    });
    // Back from a refused save, or the browser's Back: nothing stays switched off.
    window.addEventListener('pageshow', function () {
        form.querySelectorAll('[disabled]').forEach(function (el) { el.disabled = false; });
        mark();
    });
    mark();
});
</script>
@endsection
