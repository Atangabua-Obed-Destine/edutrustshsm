@extends('layouts.admin')

@section('title', $entry ? __('Edit Draft Entry') : __('Add Journal Entry'))
@section('breadcrumb', $entry ? __('Accounting > Journal Entries > Edit') : __('Accounting > Journal Entries > Add'))

@section('content')
<div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
    <?php
        $from = $entry ?? $copy;
        $boxNotes = $from?->reference_type === \App\Services\Accounting\OpeningEntries::REF_PAYMENT_ACCOUNT ? (object) [] : $boxes;
        $savedLines = ($from?->lines ?? collect())->map(fn ($l) => ['account_id' => $l->account_id, 'description' => $l->description, 'debit' => (float) $l->debit ?: '', 'credit' => (float) $l->credit ?: ''])->values();
    ?>
    <h3 class="text-lg font-semibold text-gray-700 mb-6">{{ $entry ? __('Edit draft :n', ['n' => $entry->entry_number]) : __('Add Journal Entry') }}</h3>
    @if($copy)
    <p class="mb-4 text-sm text-blue-700 bg-blue-50 border border-blue-200 rounded-lg px-4 py-2">{{ __('A copy of :n. Check the date and figures, then save it as a new draft.', ['n' => $copy->entry_number]) }}</p>
    @endif

    <form method="POST" action="{{ $entry ? route('admin.journal-entries.update', $entry) : route('admin.journal-entries.store') }}">
        @csrf
        @if($entry) @method('PUT') @endif
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-5">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Date') }} <span class="text-red-500">*</span></label>
                <input type="date" name="entry_date" value="{{ old('entry_date', $entry?->entry_date?->toDateString() ?? now()->toDateString()) }}" class="w-full px-4 py-2 border border-gray-300 rounded-lg outline-none" required>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Journal Type') }} <span class="text-red-500">*</span></label>
                <select name="journal_type" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-4 py-2 border border-gray-300 rounded-lg outline-none">
                    @foreach(['general','sales','purchase','cash','bank','adjustment','opening'] as $t)<option value="{{ $t }}" {{ old('journal_type', $from?->journal_type) === $t ? 'selected' : '' }}>{{ say_code($t) }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Description') }}</label>
                <input type="text" name="description" maxlength="255" value="{{ old('description', $from?->description) }}" class="w-full px-4 py-2 border border-gray-300 rounded-lg outline-none">
            </div>
        </div>

        <div class="overflow-x-auto">
            {{-- On a phone the table scrolls rather than squeezing the account box to nothing. --}}
            <table class="w-full" id="lines-table" style="min-width: 640px;">
                <thead class="bg-gray-50 border-y border-gray-200">
                    <tr>
                        <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Account') }}</th>
                        <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Description') }}</th>
                        <th class="px-3 py-2 text-right text-xs font-semibold text-gray-500 uppercase w-40">{{ __('Debit') }}</th>
                        <th class="px-3 py-2 text-right text-xs font-semibold text-gray-500 uppercase w-40">{{ __('Credit') }}</th>
                        <th class="w-10"></th>
                    </tr>
                </thead>
                <tbody id="lines-body"></tbody>
                <tfoot class="border-t border-gray-200">
                    <tr>
                        <td colspan="2" class="px-3 py-2 text-right text-sm font-semibold">{{ __('Totals') }}</td>
                        <td class="px-3 py-2 text-right text-sm font-bold" id="total-debit">0.00</td>
                        <td class="px-3 py-2 text-right text-sm font-bold" id="total-credit">0.00</td>
                        <td></td>
                    </tr>
                    <tr>
                        <td colspan="3" class="px-3 py-2 text-right text-sm font-semibold">{{ __('Difference') }}</td>
                        <td class="px-3 py-2 text-right text-sm font-bold" id="diff">0.00</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <button type="button" id="add-line" class="mt-3 text-sm text-blue-600 hover:underline">+ {{ __('Add Line') }}</button>

        <div class="flex flex-wrap items-center justify-end gap-3 mt-6">
            <span id="balance-flag" class="text-sm font-medium text-red-600">{{ __('Not balanced') }}</span>
            <a href="{{ route('admin.journal-entries.index') }}" class="px-4 py-2 text-sm text-gray-600 hover:text-gray-800">{{ __('Cancel') }}</a>
            <button type="submit" id="save-btn" class="bg-slate-800 hover:bg-slate-900 text-white px-6 py-2 rounded-lg text-sm font-medium">{{ $entry ? __('Save Draft') : __('Save Entry') }}</button>
            @can('journal-entry.post')
            <button type="submit" id="save-post-btn" name="post_now" value="1"
                    data-review="{{ __('I have checked every line of this entry.') }}"
                    class="bg-green-600 hover:bg-green-700 text-white px-6 py-2 rounded-lg text-sm font-medium">{{ __('Save and post') }}</button>
            @endcan
        </div>
    </form>
</div>

@push('scripts')
<script>
    const accounts = @json($accounts->map(fn($a) => ['id' => $a->id, 'label' => $a->account_code.' — '.$a->account_name]));
    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => '&#' + c.charCodeAt(0) + ';');
    const saved = @json($savedLines);
    const typed = Object.values(@json(old('lines', [])) || {});
    // Ledger accounts kept by a cash box or bank, and their names. Not on a
    // box's own opening draft: that money is already in its account book.
    const boxes = @json($boxNotes);
    const boxWords = @json(__('Money in or out of :box is recorded with Income, Expense, Deposit or Withdraw. This entry will not appear in its account book.'));
    const body = document.getElementById('lines-body');
    let idx = 0;

    function accountOptions(selected) {
        return '<option value="">{{ __('Select account') }}</option>' + accounts.map(a => `<option value="${a.id}" ${String(a.id) === String(selected) ? 'selected' : ''}>${esc(a.label)}</option>`).join('');
    }
    function addLine(line = {}) {
        const i = idx++;
        const tr = document.createElement('tr');
        tr.className = 'border-b border-gray-100';
        tr.innerHTML = `
            <td class="px-3 py-2"><select name="lines[${i}][account_id]" data-find style="appearance:auto;-webkit-appearance:menulist;" class="account w-full px-2 py-1.5 border border-gray-300 rounded text-sm">${accountOptions(line.account_id)}</select><p class="box-note hidden text-xs text-amber-700 mt-1"></p></td>
            <td class="px-3 py-2"><input type="text" name="lines[${i}][description]" maxlength="255" value="${esc(line.description)}" class="w-full px-2 py-1.5 border border-gray-300 rounded text-sm"></td>
            <td class="px-3 py-2"><input type="number" step="0.01" min="0" name="lines[${i}][debit]" value="${esc(line.debit)}" class="debit w-full px-2 py-1.5 border border-gray-300 rounded text-sm text-right"></td>
            <td class="px-3 py-2"><input type="number" step="0.01" min="0" name="lines[${i}][credit]" value="${esc(line.credit)}" class="credit w-full px-2 py-1.5 border border-gray-300 rounded text-sm text-right"></td>
            <td class="px-3 py-2 text-center"><button type="button" class="remove text-red-500 hover:text-red-700">&times;</button></td>`;
        body.appendChild(tr);
        tr.querySelectorAll('.debit,.credit').forEach(el => el.addEventListener('input', recalc));
        const select = tr.querySelector('.account'), note = tr.querySelector('.box-note');
        const sayBox = () => { const box = boxes[select.value]; note.textContent = box ? boxWords.replace(':box', box) : ''; note.classList.toggle('hidden', !box); };
        select.addEventListener('change', sayBox); sayBox();
        tr.querySelector('.remove').addEventListener('click', () => { tr.remove(); recalc(); });
    }
    function recalc() {
        let d = 0, c = 0;
        body.querySelectorAll('.debit').forEach(el => d += parseFloat(el.value || 0));
        body.querySelectorAll('.credit').forEach(el => c += parseFloat(el.value || 0));
        document.getElementById('total-debit').textContent = d.toFixed(2);
        document.getElementById('total-credit').textContent = c.toFixed(2);
        const diff = d - c;
        document.getElementById('diff').textContent = diff.toFixed(2);
        const balanced = Math.abs(diff) < 0.01 && d > 0;
        const flag = document.getElementById('balance-flag');
        flag.textContent = balanced ? '{{ __('Balanced') }}' : '{{ __('Not balanced') }}';
        flag.className = 'text-sm font-medium ' + (balanced ? 'text-green-600' : 'text-red-600');
    }
    document.getElementById('add-line').addEventListener('click', () => addLine());
    // What was typed before a refusal, or two empty lines.
    (typed.length ? typed : (saved.length ? saved : [{}, {}])).forEach((line) => addLine(line || {}));
    recalc();
</script>
@endpush
@endsection
