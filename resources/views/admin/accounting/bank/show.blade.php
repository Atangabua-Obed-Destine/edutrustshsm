@extends('layouts.admin')

@section('title', __('Bank Reconciliation'))
@section('breadcrumb', __('Accounting > Bank Reconciliation > Statement'))

@section('content')
@php
    // A figure that follows the ticks live: the server's figure until Alpine takes over.
    $live = fn (string $getter, $amount) => new \Illuminate\Support\HtmlString(
        '<span x-text="fmt('.$getter.')">'.e(format_amount($amount)).'</span>'
    );
@endphp
<div class="space-y-4 max-w-6xl"
     x-data="bankReconciliation({
        items: @js($rec->items->map(fn ($i) => ['id' => $i->id, 'amount' => (float) $i->amount, 'cleared' => (bool) $i->is_cleared, 'adjustment' => (bool) $i->is_adjustment])->values()),
        closing: @js((float) $rec->statement_closing_balance),
        book: @js((float) $position['book']),
        editable: @js($editable),
     })">

    {{-- Heading and actions --}}
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">
                <span class="font-mono">{{ $rec->account?->account_code }}</span> {{ $rec->account?->account_name }}
            </h3>
            <p class="text-sm text-gray-500 mt-1">
                {{ __('Statement of :date', ['date' => format_date($rec->statement_date)]) }}
                @if($rec->statement_reference) · {{ __('Reference') }}: {{ $rec->statement_reference }} @endif
                · {{ __('Opening balance on the statement') }}: {{ format_amount($rec->statement_opening_balance) }}
                · {{ __('Payment account') }}: {{ $cashBook?->title ?? __('None linked') }}
            </p>
            <p class="mt-1">
                @if($rec->isCompleted())
                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-green-100 text-green-800">{{ __('Completed') }}</span>
                    <span class="text-xs text-gray-500">{{ __('by :name on :date', ['name' => $rec->completedBy?->full_name ?? '—', 'date' => format_date($rec->completed_at, true)]) }}</span>
                @else
                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-amber-100 text-amber-800">{{ __('In progress') }}</span>
                @endif
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('admin.bank-reconciliations.index') }}" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">{{ __('All reconciliations') }}</a>
            @if($rec->isCompleted())
                <a href="{{ route('admin.bank-reconciliations.report', $rec) }}" target="_blank" rel="noopener" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Print report') }}</a>
            @else
                @can('bank-reconciliation.delete')
                    <form method="POST" action="{{ route('admin.bank-reconciliations.destroy', $rec) }}" data-ask="{{ __('Delete this reconciliation? Its ticks are lost; nothing posted is changed.') }}">
                        @csrf @method('DELETE')
                        <button type="submit" class="rounded-lg border border-red-300 bg-white px-4 py-2 text-sm text-red-700 hover:bg-red-50">{{ __('Delete') }}</button>
                    </form>
                @endcan
                @can('bank-reconciliation.complete')
                    <form id="complete-form" method="POST" action="{{ route('admin.bank-reconciliations.complete', $rec) }}">@csrf</form>
                    <button type="button"
                            :disabled="dirty"
                            data-review-url="{{ route('admin.bank-reconciliations.complete.preview', $rec) }}"
                            data-confirm-form="complete-form"
                            data-confirm-label="{{ __('Complete') }}"
                            data-confirm-check="{{ __('I have checked the figures above against the statement.') }}"
                            class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-40 disabled:cursor-not-allowed">{{ __('Complete') }}</button>
                @endcan
            @endif
        </div>
    </div>

    @if($errors->any())
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    {{-- The position --}}
    {{-- Each figure follows the ticks live (x-text); the server's figure is the starting text. --}}
    <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
        <x-stat :label="__('Statement closing balance')" :value="$live('closing', $position['statement'])" />
        <x-stat :label="__('Add deposits in transit')" :value="$live('inTransit', $position['in_transit'])" tone="blue" :hint="__('Money in, not yet on the statement')" />
        <x-stat :label="__('Less outstanding payments')" :value="$live('outstanding', $position['outstanding'])" tone="amber" :hint="__('Money out, not yet on the statement')" />
        <x-stat :label="__('Adjusted bank balance')" :value="$live('adjusted', $position['adjusted'])" tone="indigo" />
        <x-stat :label="__('Balance in the books')" :value="format_amount($position['book'])" :hint="__('Ledger at the statement date')" />
        <x-stat :label="__('Difference')" :value="$live('diff', $position['difference'])"
                :tone="abs($position['difference']) < 0.005 ? 'green' : 'red'" :hint="__('Must be nil to complete')"
                x-bind:class="{ 'border-l-emerald-500': Math.abs(diff) < 0.005, 'border-l-red-500': Math.abs(diff) >= 0.005 }" />
    </div>

    @if($editable)
        <p class="text-sm" x-cloak>
            <span x-show="dirty" class="text-amber-700">{{ __('Ticks or the closing balance have changed. Save them before posting a charge or completing.') }}</span>
            <span x-show="!dirty && Math.abs(diff) < 0.005" class="text-green-700">{{ __('The statement agrees with the books. The reconciliation can be completed.') }}</span>
            <span x-show="!dirty && Math.abs(diff) >= 0.005" class="text-gray-600">{{ __('Tick the lines that appear on the statement. A charge or interest on the statement that is not in the books is posted below.') }}</span>
        </p>
    @endif

    {{-- Lines --}}
    <form id="ticks-form" method="POST" action="{{ route('admin.bank-reconciliations.ticks', $rec) }}" class="bg-white rounded-lg border border-gray-200 overflow-hidden">
        @csrf
        <div class="px-4 py-3 border-b border-gray-200 flex flex-wrap items-end gap-4">
            <div>
                <label for="statement_closing_balance" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Statement closing balance') }}</label>
                <input type="number" step="0.01" id="statement_closing_balance" name="statement_closing_balance" required
                       x-model.number="closing" @input="dirty = true" @if(! $editable) disabled @endif
                       class="w-44 px-3 py-1.5 border border-gray-300 rounded-lg text-sm text-right">
            </div>
            <div>
                <label for="statement_reference" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Statement reference') }}</label>
                <input type="text" id="statement_reference" name="statement_reference" maxlength="100" value="{{ $rec->statement_reference }}"
                       @input="dirty = true" @if(! $editable) disabled @endif
                       class="w-48 px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
            </div>
            <div class="flex-1 min-w-48">
                <label for="notes" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Notes') }}</label>
                <input type="text" id="notes" name="notes" maxlength="2000" value="{{ $rec->notes }}"
                       @input="dirty = true" @if(! $editable) disabled @endif
                       class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
            </div>
            @if($editable)
                <div class="flex items-center gap-2">
                    <button type="button" @click="tickAll(true)" class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-100">{{ __('Tick all') }}</button>
                    <button type="button" @click="tickAll(false)" class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-100">{{ __('Untick all') }}</button>
                    @can('bank-reconciliation.create')
                        <button type="submit" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-1.5 rounded-lg text-sm font-medium">{{ __('Save ticks') }}</button>
                    @endcan
                </div>
            @endif
        </div>

        <table class="w-full text-sm">
            <thead class="bg-gray-50 border-b border-gray-200 text-xs uppercase text-gray-500">
                <tr>
                    <th class="px-4 py-2 text-left font-semibold w-16">{{ __('On statement') }}</th>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Date') }}</th>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Entry') }}</th>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Description') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Money in') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Money out') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($rec->items as $index => $item)
                    <tr class="hover:bg-gray-50" :class="items[{{ $index }}].cleared ? '' : 'bg-amber-50/40'">
                        <td class="px-4 py-2">
                            <input type="checkbox" name="cleared[]" value="{{ $item->id }}" x-model="items[{{ $index }}].cleared" @change="dirty = true"
                                   class="rounded border-gray-300" aria-label="{{ __('On statement') }}"
                                   @if($item->is_cleared) checked @endif
                                   @if(! $editable || $item->is_adjustment) disabled @endif>
                        </td>
                        <td class="px-4 py-2 text-gray-700 whitespace-nowrap">{{ format_date($item->entry_date) }}</td>
                        <td class="px-4 py-2 font-mono text-gray-700 whitespace-nowrap">
                            @if($item->line?->journalEntry)
                                <a href="{{ route('admin.journal-entries.show', $item->line->journal_entry_id) }}" class="text-blue-600 hover:underline">{{ $item->line->journalEntry->entry_number }}</a>
                            @else
                                —
                            @endif
                        </td>
                        <td class="px-4 py-2 text-gray-700">
                            {{ $item->description }}
                            @if($item->is_adjustment)<span class="ml-1 inline-flex px-1.5 py-0.5 rounded text-xs bg-slate-100 text-slate-700">{{ __('Posted from this reconciliation') }}</span>@endif
                        </td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ (float) $item->amount > 0 ? format_amount($item->amount) : '' }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ (float) $item->amount < 0 ? format_amount(-(float) $item->amount) : '' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-6 text-center text-gray-500">{{ __('No posted line on this account is waiting to be reconciled up to the statement date.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </form>

    {{-- Charges and interest --}}
    @if($editable)
        @can('bank-reconciliation.create')
            <form id="adjustment-form" method="POST" action="{{ route('admin.bank-reconciliations.adjustment', $rec) }}"
                  x-data="{ kind: @js(old('kind', 'charge')) }"
                  class="bg-white rounded-lg border border-gray-200 p-4 space-y-3">
                @csrf
                <div>
                    <h4 class="text-sm font-semibold text-gray-700">{{ __('Post a bank charge or interest') }}</h4>
                    <p class="text-xs text-gray-500 mt-0.5">
                        @if($cashBook)
                            {{ __('Recorded as an expense or an income on :account, under the category you choose: the ledger posts through its mapping, the cash book moves and the budget sheet counts it. The line joins this reconciliation already ticked.', ['account' => $cashBook->title]) }}
                        @else
                            {{ __('No payment account is linked to this ledger account, so this posts a direct ledger entry through the category\'s mapped account. The line joins this reconciliation already ticked.') }}
                        @endif
                    </p>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-6 gap-3 items-end">
                    <div>
                        <label for="adj-kind" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Type') }}</label>
                        <select id="adj-kind" name="kind" x-model="kind" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
                            <option value="charge">{{ __('Bank charges') }}</option>
                            <option value="interest">{{ __('Bank interest') }}</option>
                        </select>
                    </div>
                    <div class="md:col-span-2">
                        <label for="adj-category" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Category') }}</label>
                        <select id="adj-category" name="category_id" required x-show="kind === 'charge'" :disabled="kind !== 'charge'" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
                            <option value="">{{ __('Choose an expense category') }}</option>
                            @foreach($expenseCategories as $category)
                                <option value="{{ $category->id }}" @selected(old('kind', 'charge') === 'charge' && (string) old('category_id') === (string) $category->id)>{{ $category->title }}</option>
                            @endforeach
                        </select>
                        <select name="category_id" required x-show="kind === 'interest'" :disabled="kind !== 'interest'" disabled style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm" aria-label="{{ __('Category') }}">
                            <option value="">{{ __('Choose an income category') }}</option>
                            @foreach($incomeCategories as $category)
                                <option value="{{ $category->id }}" @selected(old('kind') === 'interest' && (string) old('category_id') === (string) $category->id)>{{ $category->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="adj-amount" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Amount') }}</label>
                        <input type="number" step="0.01" min="0.01" id="adj-amount" name="amount" required value="{{ old('amount') }}" class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm text-right">
                    </div>
                    <div>
                        <label for="adj-date" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Date') }}</label>
                        <input type="date" id="adj-date" name="date" required max="{{ min($rec->statement_date->toDateString(), now()->toDateString()) }}" value="{{ old('date', min($rec->statement_date->toDateString(), now()->toDateString())) }}" class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
                    </div>
                    <div>
                        <button type="button"
                                :disabled="dirty"
                                data-review-url="{{ route('admin.bank-reconciliations.adjustment.preview', $rec) }}"
                                data-review-form="adjustment-form"
                                data-confirm-form="adjustment-form"
                                data-confirm-label="{{ __('Post') }}"
                                class="w-full bg-slate-800 hover:bg-slate-900 text-white px-4 py-1.5 rounded-lg text-sm font-medium disabled:opacity-40 disabled:cursor-not-allowed">{{ __('Review and post') }}</button>
                    </div>
                </div>
                <div>
                    <label for="adj-description" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Description (optional)') }}</label>
                    <input type="text" id="adj-description" name="description" maxlength="120" value="{{ old('description') }}" class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
                </div>
            </form>
        @endcan
    @endif

    @if($rec->notes && ! $editable)
        <div class="bg-white rounded-lg border border-gray-200 p-4 text-sm text-gray-700">
            <span class="font-medium">{{ __('Notes') }}:</span> {{ $rec->notes }}
        </div>
    @endif
</div>

@include('admin.accounting.partials.review-dialog')
@endsection

@push('scripts')
<script>
    // The position, worked out again as boxes are ticked: the same sums as
    // BankReconciliationService::position(). The server's figures stand once saved.
    function bankReconciliation(init) {
        const sum = (list) => Math.round(list.reduce((s, i) => s + i.amount, 0) * 100) / 100;

        return {
            items: init.items,
            closing: init.closing,
            book: init.book,
            editable: init.editable,
            dirty: false,
            get inTransit() { return sum(this.items.filter((i) => !i.cleared && i.amount > 0)); },
            get outstanding() { return -sum(this.items.filter((i) => !i.cleared && i.amount < 0)); },
            get adjusted() { return Math.round(((Number(this.closing) || 0) + this.inTransit - this.outstanding) * 100) / 100; },
            get diff() { return Math.round((this.adjusted - this.book) * 100) / 100; },
            // As format_amount(): whole units, a non-breaking space between thousands.
            fmt(n) {
                const r = Math.round(Number(n) || 0);
                if (r === 0) return '0';
                const text = Math.abs(r).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
                return r < 0 ? '-' + text : text;
            },
            tickAll(on) {
                this.items.forEach((i) => { if (!i.adjustment) i.cleared = on; });
                this.dirty = true;
            },
        };
    }
</script>
@endpush
