{{-- What a deposit or withdrawal is for, and the ledger account it goes to. $in: money coming in. --}}
<div class="grid grid-cols-1 md:grid-cols-2 gap-4" data-money-reason>
    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">{{ $in ? __('What is this money?') : __('What is it for?') }} <span class="text-red-500">*</span></label>
        <select name="reason" required style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-4 py-2 border border-gray-300 rounded-lg outline-none focus:ring-2 focus:ring-blue-500">
            <option value="">{{ __('Choose…') }}</option>
            @foreach($reasons as $key => $r)<option value="{{ $key }}" data-account="{{ $usual[$key] ?? '' }}" @selected(old('reason') === $key)>{{ __($r[0]) }}</option>@endforeach
        </select>
        @error('reason') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
    </div>
    @if($account->chart_of_account_id)
    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Ledger account') }} <span class="text-red-500">*</span></label>
        <select name="ledger_account_id" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-4 py-2 border border-gray-300 rounded-lg outline-none focus:ring-2 focus:ring-blue-500">
            <option value="">{{ __('The usual account for this') }}</option>
            @foreach($ledgerAccounts as $a)<option value="{{ $a->id }}" @selected((int) old('ledger_account_id') === $a->id)>{{ $a->account_code }} · {{ app()->getLocale() === 'fr' && $a->account_name_fr ? $a->account_name_fr : $a->account_name }}</option>@endforeach
        </select>
        @error('ledger_account_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
    </div>
    @endif
</div>
<p class="text-xs text-gray-500">
    {{ $in
        ? __('For money that is neither fees nor other income of the school: those are recorded under Collect Fees and Income. Money moved from another cash box or bank is a Fund Transfer.')
        : __('For money that is neither an expense nor a salary: those are recorded under Expenses and Payroll. Money moved to another cash box or bank is a Fund Transfer.') }}
    @if($account->chart_of_account_id)
    <span data-when-posted>{{ __('The entry is posted to the ledger: :box on one side, the account chosen here on the other.', ['box' => $account->ledgerAccount?->account_code.' '.$account->title]) }}</span>
    <span data-when-book-only hidden>{{ __('Nothing is posted: only this book moves. Use it for a gap that Ledger Health shows and no receipt, expense or salary explains, and write why in the description. Money that has its own receipt, expense or salary is not typed again: link it from Unlinked Transactions.') }}</span>
    @else
    {{ __('This account is not linked to the ledger, so nothing is posted there.') }}
    @endif
</p>
@push('scripts')
<script>
    // The usual account follows the reason. One the person picked before
    // saying what the money is stays; once the reason changes, the account
    // is the usual one of the new reason, to be changed again if need be.
    document.querySelectorAll('[data-money-reason]').forEach(box => {
        const reason = box.querySelector('[name=reason]'), ledger = box.querySelector('[name=ledger_account_id]');
        if (!ledger) return;
        const usual = () => reason.selectedOptions[0]?.dataset.account || '';
        let own = ledger.value !== '' && ledger.value !== usual(), before = reason.value;
        // The ledger already has it: no account to choose, nothing posted.
        const bookOnly = () => {
            const only = reason.value === 'book_only', note = box.nextElementSibling;
            ledger.disabled = only;
            if (only) ledger.value = '';
            ledger.parentElement.hidden = only;
            reason.parentElement.style.gridColumn = only ? '1 / -1' : '';
            note.querySelector('[data-when-posted]').hidden = only;
            note.querySelector('[data-when-book-only]').hidden = !only;
        };
        bookOnly();
        ledger.addEventListener('change', () => { own = ledger.value !== ''; });
        reason.addEventListener('change', () => { if (!own || before !== '') ledger.value = usual(); own = false; before = reason.value; bookOnly(); });
    });
</script>
@endpush
