@extends('layouts.admin')

@section('title', __('Edit Fee Amount'))
@section('breadcrumb', __('Fees > Fee Structures > Edit'))

@section('content')
<div style="max-width: 640px;">
    <div style="background: #fff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; padding: 24px;">
        <h3 style="font-size: 1.1rem; font-weight: 600; color: #1e293b; margin-bottom: 8px;">{{ __('Edit Fee Amount') }}</h3>
        <p style="font-size: 0.825rem; color: #64748b; margin-bottom: 20px;">
            <strong style="color: #334155;">{{ $feeStructure->feeCategory->name }}</strong> &mdash;
            {{ $feeStructure->form->name }}{{ $feeStructure->stream ? ' / ' . $feeStructure->stream->name : '' }}
            @if($feeStructure->academicSession)
                &mdash; {{ $feeStructure->academicSession->name }}
            @endif
        </p>

        <form method="POST" action="{{ route('admin.fee-structures.update', $feeStructure) }}">
            @csrf @method('PUT')

            {{-- Amount --}}
            <div style="margin-bottom: 20px;">
                <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Amount (XAF)') }} <span style="color: #ef4444;">*</span></label>
                <input type="number" name="amount" id="feeAmountInput"
                       value="{{ old('amount', (float) $feeStructure->amount) }}" min="0" step="100" required
                       style="width: 100%; padding: 10px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.95rem; font-family: monospace; text-align: right; outline: none;"
                       onfocus="this.style.borderColor='#0ea5e9'; this.style.boxShadow='0 0 0 3px rgba(14,165,233,0.1)'"
                       onblur="this.style.borderColor='#d1d5db'; this.style.boxShadow='none'"
                       oninput="updateBreakdownCheck(); updateParts()">
                @error('amount') <p style="font-size: 0.75rem; color: #dc2626; margin-top: 4px;">{{ $message }}</p> @enderror
            </div>

            {{-- What becomes of the bills already made --}}
            @if($billed->isNotEmpty())
            <fieldset style="margin-bottom: 20px; padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 8px;">
                <legend style="font-size: 0.8rem; font-weight: 600; color: #374151; padding: 0 6px;">{{ __('Pupils already billed') }}</legend>
                <label style="display: flex; gap: 8px; align-items: flex-start; font-size: 0.82rem; color: #334155; margin-bottom: 8px;">
                    <input type="radio" name="billed" value="keep" @checked(old('billed') === 'keep') style="margin-top: 3px;">
                    <span>{{ __('Leave their bills as they are. The new price is for pupils who join from now on.') }}</span>
                </label>
                <label style="display: flex; gap: 8px; align-items: flex-start; font-size: 0.82rem; color: #334155;">
                    <input type="radio" name="billed" value="change" @checked(old('billed') === 'change') style="margin-top: 3px;">
                    <span>{{ __('Change these bills to the new price. What a family has paid above it goes to what else they owe, then to their credit.') }}</span>
                </label>
                <div style="margin: 6px 0 0 26px; display: flex; flex-direction: column; gap: 4px;">
                    <input type="hidden" name="prices[]" value="-1">
                    @foreach($billed as $row)
                    <label style="display: flex; gap: 8px; align-items: center; font-size: 0.8rem; color: #475569;">
                        <input type="checkbox" name="prices[]" value="{{ $row['price'] }}" @checked(in_array($row['price'], old('prices') !== null ? array_map('floatval', old('prices')) : $had, true))>
                        <span>{{ trans_choice('{1} :count pupil billed :price|[2,*] :count pupils billed :price', $row['pupils'], ['count' => $row['pupils'], 'price' => format_amount($row['price']).' FCFA']) }}@unless(in_array($row['price'], $had, true)) <span style="color: #b45309;">({{ __('never the price of the class: agreed with the family?') }})</span>@endunless</span>
                    </label>
                    @endforeach
                </div>
                @error('billed') <p style="font-size: 0.75rem; color: #dc2626; margin-top: 6px;">{{ $message }}</p> @enderror
            </fieldset>
            @endif

            {{-- When it is to be paid --}}
            <div style="margin-bottom: 20px;">
                <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 4px;">{{ __('To be paid by') }}</label>
                <p style="font-size: 0.75rem; color: #64748b; margin-bottom: 8px;">{{ __('One line for each part: a day and an amount. Together they make the fee. Late fees, reminders and the ageing report go by these days; with none, the fee is never late.') }}</p>
                <div style="display: flex; flex-direction: column; gap: 6px;">
                    @for($i = 0; $i < \App\Support\FeeCalendar::PARTS; $i++)
                    <div style="display: grid; grid-template-columns: 1fr 160px; gap: 8px;">
                        <input type="date" name="instalments[{{ $i }}][due]" value="{{ old("instalments.$i.due", $feeStructure->instalments[$i]['due'] ?? '') }}" aria-label="{{ __('Day of part :n', ['n' => $i + 1]) }}"
                               style="padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 0.82rem;">
                        <input type="number" name="instalments[{{ $i }}][amount]" value="{{ old("instalments.$i.amount", $feeStructure->instalments[$i]['amount'] ?? '') }}" min="0" step="1" aria-label="{{ __('Amount of part :n', ['n' => $i + 1]) }}"
                               class="part-amount" oninput="updateParts()"
                               style="padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 0.82rem; font-family: monospace; text-align: right;">
                    </div>
                    @endfor
                </div>
                <p id="partsLeft" style="display: none; font-size: 0.75rem; color: #b45309; margin-top: 6px;"></p>
                @error('instalments') <p style="font-size: 0.75rem; color: #dc2626; margin-top: 6px;">{{ $message }}</p> @enderror
                <label style="display: flex; gap: 8px; align-items: flex-start; font-size: 0.8rem; color: #334155; margin-top: 10px;">
                    <input type="checkbox" name="every_class" value="1" @checked(old('every_class')) style="margin-top: 2px;">
                    <span>{{ __('Put the same days on :fee in every class. Each class pays its own price, in the same proportions.', ['fee' => $feeStructure->feeCategory->name]) }}</span>
                </label>
            </div>

            {{-- Fee Breakdown --}}
            <div style="margin-bottom: 20px;">
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px;">
                    <label style="font-size: 0.8rem; font-weight: 600; color: #374151;">{{ __('Fee Breakdown') }}</label>
                    <button type="button" id="addBreakdownBtn"
                            style="display: inline-flex; align-items: center; gap: 4px; padding: 4px 12px; font-size: 0.75rem; font-weight: 600; color: #0ea5e9; background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 6px; cursor: pointer; transition: all .15s;"
                            onmouseover="this.style.background='#e0f2fe'" onmouseout="this.style.background='#f0f9ff'">
                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                        {{ __('Add Item') }}
                    </button>
                </div>

                <div id="breakdownRows" style="display: flex; flex-direction: column; gap: 8px;">
                    @foreach($feeStructure->breakdowns as $i => $bd)
                    <div style="display: grid; grid-template-columns: 1fr 140px 36px; gap: 8px; align-items: center;">
                        <input type="text" name="breakdowns[{{ $i }}][name]" value="{{ old("breakdowns.{$i}.name", $bd->name) }}"
                               placeholder="{{ __('Item name') }}"
                               style="padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 0.82rem; outline: none;"
                               onfocus="this.style.borderColor='#0ea5e9'" onblur="this.style.borderColor='#d1d5db'">
                        <input type="number" name="breakdowns[{{ $i }}][amount]" value="{{ old("breakdowns.{$i}.amount", (float) $bd->amount) }}"
                               min="0" step="100" placeholder="0"
                               class="bd-amount"
                               style="padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 0.82rem; font-family: monospace; text-align: right; outline: none;"
                               onfocus="this.style.borderColor='#0ea5e9'" onblur="this.style.borderColor='#d1d5db'"
                               oninput="updateBreakdownCheck()">
                        <button type="button" onclick="this.parentElement.remove(); reindexRows(); updateBreakdownCheck();"
                                style="width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border: 1px solid #fecaca; background: #fef2f2; border-radius: 6px; color: #dc2626; cursor: pointer;"
                                onmouseover="this.style.background='#fee2e2'" onmouseout="this.style.background='#fef2f2'">
                            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>
                    @endforeach
                </div>

                <div id="breakdownSummary" style="{{ $feeStructure->breakdowns->count() ? '' : 'display:none;' }} margin-top: 10px; padding: 8px 12px; background: #f8fafc; border-radius: 6px; border: 1px dashed #cbd5e1;">
                    <div style="display: flex; justify-content: space-between;">
                        <span style="font-size: 0.78rem; color: #64748b;">{{ __('Breakdown Total:') }}</span>
                        <span id="bdTotal" style="font-family: monospace; font-weight: 600; color: #334155; font-size: 0.85rem;">0 FCFA</span>
                    </div>
                    <div id="bdMismatch" style="display: none; margin-top: 4px; font-size: 0.75rem; color: #dc2626;">
                        {{ __('Breakdown total does not match the fee amount.') }}
                    </div>
                </div>
            </div>

            <div style="display: flex; align-items: center; justify-content: flex-end; gap: 12px;">
                <a href="{{ route('admin.fee-structures.index') }}"
                   style="padding: 10px 18px; font-size: 0.85rem; color: #475569; text-decoration: none;"
                   onmouseover="this.style.color='#1e293b'" onmouseout="this.style.color='#475569'">{{ __('Cancel') }}</a>
                <button type="submit"
                        style="padding: 10px 24px; background: #1e293b; color: #fff; border: none; border-radius: 8px; font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: all .15s;"
                        onmouseover="this.style.backgroundColor='#334155'" onmouseout="this.style.backgroundColor='#1e293b'">
                    {{ __('Save') }}
                </button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function() {
    const rowsDiv = document.getElementById('breakdownRows');
    const addBtn = document.getElementById('addBreakdownBtn');

    addBtn.addEventListener('click', function() {
        const idx = rowsDiv.children.length;
        const row = document.createElement('div');
        row.style.cssText = 'display: grid; grid-template-columns: 1fr 140px 36px; gap: 8px; align-items: center;';
        row.innerHTML = `
            <input type="text" name="breakdowns[${idx}][name]" placeholder="{{ __('Item name') }}"
                   style="padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 0.82rem; outline: none;"
                   onfocus="this.style.borderColor='#0ea5e9'" onblur="this.style.borderColor='#d1d5db'">
            <input type="number" name="breakdowns[${idx}][amount]" min="0" step="100" placeholder="0"
                   class="bd-amount"
                   style="padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 0.82rem; font-family: monospace; text-align: right; outline: none;"
                   onfocus="this.style.borderColor='#0ea5e9'" onblur="this.style.borderColor='#d1d5db'"
                   oninput="updateBreakdownCheck()">
            <button type="button" onclick="this.parentElement.remove(); reindexRows(); updateBreakdownCheck();"
                    style="width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border: 1px solid #fecaca; background: #fef2f2; border-radius: 6px; color: #dc2626; cursor: pointer;"
                    onmouseover="this.style.background='#fee2e2'" onmouseout="this.style.background='#fef2f2'">
                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        `;
        rowsDiv.appendChild(row);
        row.querySelector('input[type="text"]').focus();
        updateBreakdownCheck();
    });

    window.reindexRows = function() {
        Array.from(rowsDiv.children).forEach((row, i) => {
            const nameInput = row.querySelector('input[type="text"]');
            const amountInput = row.querySelector('input[type="number"]');
            if (nameInput) nameInput.name = `breakdowns[${i}][name]`;
            if (amountInput) amountInput.name = `breakdowns[${i}][amount]`;
        });
    };

    window.updateBreakdownCheck = function() {
        const amounts = document.querySelectorAll('.bd-amount');
        const summary = document.getElementById('breakdownSummary');
        const totalSpan = document.getElementById('bdTotal');
        const mismatch = document.getElementById('bdMismatch');
        const feeAmount = parseFloat(document.getElementById('feeAmountInput').value) || 0;

        if (amounts.length === 0) { summary.style.display = 'none'; return; }

        let total = 0;
        amounts.forEach(a => total += parseFloat(a.value) || 0);
        summary.style.display = 'block';
        totalSpan.textContent = Math.round(total).toLocaleString('fr-FR') + ' FCFA';

        if (feeAmount > 0 && total > 0 && Math.abs(total - feeAmount) > 0.01) {
            mismatch.style.display = 'block';
            totalSpan.style.color = '#dc2626';
        } else {
            mismatch.style.display = 'none';
            totalSpan.style.color = '#334155';
        }
    };

    // How far the parts are from the fee, while they are typed.
    window.updateParts = function() {
        const typed = Array.from(document.querySelectorAll('.part-amount')).filter(i => i.value !== '');
        const said = document.getElementById('partsLeft');
        const gap = Math.round((parseFloat(document.getElementById('feeAmountInput').value) || 0) - typed.reduce((sum, i) => sum + (parseFloat(i.value) || 0), 0));
        said.style.display = typed.length && gap !== 0 ? 'block' : 'none';
        said.textContent = (gap > 0 ? @json(__('Still to share out: :amount')) : @json(__('Too much by: :amount'))).replace(':amount', Math.abs(gap).toLocaleString('fr-FR') + ' FCFA');
    };

    updateBreakdownCheck();
    updateParts();
});
</script>
@endpush
