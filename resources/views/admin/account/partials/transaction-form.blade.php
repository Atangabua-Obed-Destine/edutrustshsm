{{--
    Recording or correcting one income or one expense, in the three questions
    paxhitestbed's form asks: what it is, how it was paid, what proves it. One
    page part for all four forms, so they cannot drift apart.

    $kind income|expense; $row the record being corrected, absent for a new one;
    $choices, $accounts, $methods; $budgets and $allocations for an expense being corrected.
--}}
<?php
    $row = $row ?? null;
    $base = 'admin.account.'.$kind;
    $field = 'w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none';
    $label = 'block text-sm font-medium text-gray-700 mb-1';
    $needsAccount = $accounts->isNotEmpty() && (! $row || $row->payment_account_id);
    $readBack = ['category_id' => __('Category'), 'title' => __('Title'), 'amount' => __('Amount'), 'date' => __('Date'), 'payment_method' => __('Payment Method'), 'payment_account_id' => __('Payment Account')];
?>
<div class="bg-white rounded-xl shadow-sm border border-gray-200 max-w-5xl">
    <div class="px-6 pt-5">
        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $kind === 'income' ? __('Income') : __('Expense') }}</p>
        <h3 class="text-lg font-semibold text-gray-800">{{ $row ? __('Correct this entry') : __('Record a new entry') }}</h3>
        @if($row)
            <p class="text-xs text-gray-500 mt-1">{{ $row->recordedBy ? __('Recorded on :date by :name', ['date' => format_date($row->created_at), 'name' => $row->recordedBy->full_name]) : __('Recorded on :date', ['date' => format_date($row->created_at)]) }}</p>
        @endif
    </div>

    <form method="POST" action="{{ $row ? route($base.'.update', $row) : route($base.'.store') }}" enctype="multipart/form-data"
          data-entry-check="{{ route('admin.account.entry-check') }}" data-kind="{{ $kind }}" data-ignore="{{ $row?->id }}"
          x-data="confirmFigures(@js($readBack))" @submit="check($event)">
        @csrf
        @if($row) @method('PUT') @endif

        <section class="px-6 py-5">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-3">{{ __('What it is') }}</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                @include('admin.account.partials.budget-line-category', ['selected' => old('category_id', $row?->category_id)])
                @if($row?->budgetLine)
                    <p class="md:col-span-3 text-xs text-gray-500">{{ __('This entry was put on :line by hand. It stays there unless its category is changed.', ['line' => $row->budgetLine->label]) }}</p>
                @endif

                @isset($budgets)
                    <div>
                        <label for="budget-select" class="{{ $label }}">{{ __('Budget') }}</label>
                        <select name="budget_id" id="budget-select" style="appearance:auto;-webkit-appearance:menulist;" class="{{ $field }}">
                            <option value="">{{ __('Select (Optional)') }}</option>
                            @foreach($budgets as $b)
                                <option value="{{ $b->id }}" @selected((string) old('budget_id', $row?->budget_id) === (string) $b->id)>{{ $b->title }} ({{ $b->budget_code }})</option>
                            @endforeach
                        </select>
                        <p class="text-xs text-gray-500 mt-1">{{ __('Link this expense to an active budget.') }}</p>
                    </div>
                    <div>
                        <label for="allocation-select" class="{{ $label }}">{{ __('Budget Allocation') }}</label>
                        <select name="budget_allocation_id" id="allocation-select" style="appearance:auto;-webkit-appearance:menulist;" class="{{ $field }}">
                            <option value="">{{ __('Select budget first') }}</option>
                            @foreach($allocations as $a)
                                <option value="{{ $a->id }}" @selected((string) old('budget_allocation_id', $row?->budget_allocation_id) === (string) $a->id)>{{ $a->title }} — {{ $a->expenseCategory?->title }} ({{ __(':amount left', ['amount' => format_amount($a->available_amount)]) }})</option>
                            @endforeach
                        </select>
                    </div>
                @endisset

                <div>
                    <label for="title" class="{{ $label }}">{{ __('Title') }} <span class="text-red-500">*</span></label>
                    <input type="text" name="title" id="title" value="{{ old('title', $row?->title) }}" maxlength="191" class="{{ $field }}" required>
                    @error('title') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="amount" class="{{ $label }}">{{ __('Amount') }} ({{ \App\Models\SchoolSetting::current()->money_name ?? 'FCFA' }}) <span class="text-red-500">*</span></label>
                    <input type="number" step="0.01" min="0.01" name="amount" id="amount" value="{{ old('amount', $row?->amount) }}" class="{{ $field }}" required>
                    @error('amount') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="date" class="{{ $label }}">{{ __('Date') }} <span class="text-red-500">*</span></label>
                    <input type="date" name="date" id="date" value="{{ old('date', $row?->date?->toDateString() ?? now()->toDateString()) }}" max="{{ now()->toDateString() }}" class="{{ $field }}" required>
                    @error('date') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                @if($kind === 'expense' && ($errors->has('salary_expense_checked') || old('salary_expense_checked')))
                    <div class="md:col-span-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                        @error('salary_expense_checked') <p class="mb-2">{{ $message }}</p> @enderror
                        <label class="flex items-start gap-2"><input type="checkbox" name="salary_expense_checked" value="1" class="mt-0.5 rounded" @checked(old('salary_expense_checked'))>
                            <span>{{ __('This salary is not paid through Payroll.') }}</span></label>
                    </div>
                @endif
            </div>
        </section>

        <section class="px-6 py-5 border-t border-gray-100">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-3">{{ $kind === 'income' ? __('How it was received') : __('How it was paid') }}</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label for="payment_method" class="{{ $label }}">{{ __('Method') }} <span class="text-red-500">*</span></label>
                    <select name="payment_method" id="payment_method" required style="appearance:auto;-webkit-appearance:menulist;" class="{{ $field }}">
                        <option value="">{{ __('Select') }}</option>
                        @foreach($methods as $m)
                            <option value="{{ $m }}" @selected(old('payment_method', $row?->payment_method) === $m)>{{ __($m) }}</option>
                        @endforeach
                        <?php $older = $row?->payment_method; ?>
                        @if($older && ! in_array($older, $methods, true))
                            <option value="{{ $older }}" @selected(old('payment_method', $older) === $older)>{{ say_code($older) }}</option>
                        @endif
                    </select>
                    @error('payment_method') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="payment_account_id" class="{{ $label }}">{{ __('Payment Account') }} @if($needsAccount) <span class="text-red-500">*</span> @endif</label>
                    <select name="payment_account_id" id="payment_account_id" @required($needsAccount) style="appearance:auto;-webkit-appearance:menulist;" class="{{ $field }}">
                        <option value="">{{ __('Select') }}</option>
                        @foreach($accounts as $a)
                            <option value="{{ $a->id }}" @selected((string) old('payment_account_id', $row?->payment_account_id) === (string) $a->id)>{{ $a->title }} ({{ format_amount($a->current_balance) }})</option>
                        @endforeach
                    </select>
                    @error('payment_account_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    <p class="text-xs text-gray-500 mt-1">{{ $kind === 'income' ? __('The money goes into this account.') : __('The money leaves this account. It must have enough in it.') }}</p>
                </div>
                <div>
                    <label for="invoice_id" class="{{ $label }}">{{ __('Invoice ID') }}</label>
                    <input type="text" name="invoice_id" id="invoice_id" value="{{ old('invoice_id', $row?->invoice_id) }}" maxlength="191" class="{{ $field }}">
                </div>
                @include('partials.money-place', ['class' => 'md:col-span-3'])
                <div>
                    <label for="reference" class="{{ $label }}">{{ __('Reference') }}</label>
                    <input type="text" name="reference" id="reference" value="{{ old('reference', $row?->reference) }}" maxlength="191" class="{{ $field }}">
                </div>
            </div>
        </section>

        <section class="px-6 py-5 border-t border-gray-100">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-3">{{ __('Evidence') }}</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label for="attach" class="{{ $label }}">{{ __('Attachment') }}</label>
                    <input type="file" name="attach" id="attach" class="w-full text-sm text-gray-600">
                    @if($row?->attach)
                        <p class="text-xs text-gray-600 mt-1">{{ __('Already attached') }}: <a href="{{ private_file_url($kind, $row, 'attach') }}" target="_blank" class="text-blue-600 hover:underline">{{ __('View current file') }}</a>. {{ __('Choosing a file replaces it.') }}</p>
                    @elseif($row)
                        <p class="text-xs text-gray-500 mt-1">{{ __('No receipt attached.') }}</p>
                    @endif
                    @error('attach') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="md:col-span-2">
                    <label for="note" class="{{ $label }}">{{ __('Note') }}</label>
                    <textarea name="note" id="note" rows="3" class="{{ $field }}">{{ old('note', $row?->note) }}</textarea>
                </div>
            </div>
        </section>

        <div class="px-6 py-4 border-t border-gray-100 flex items-center gap-3">
            <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-6 py-2 rounded-lg text-sm font-medium">{{ __('Save') }}</button>
            <a href="{{ route($base.'.index') }}" class="px-4 py-2 text-sm text-gray-600 hover:text-gray-800">{{ __('Back') }}</a>
        </div>
        @include('admin.account.partials.confirm-figures')
    </form>
</div>

@isset($budgets)
@push('scripts')
<script>
(() => {
    const budget = document.getElementById('budget-select'), allocation = document.getElementById('allocation-select');
    const only = (text) => { const o = document.createElement('option'); o.value = ''; o.textContent = text; allocation.replaceChildren(o); };
    budget.addEventListener('change', () => {
        if (!budget.value) return only(@js(__('Select budget first')));
        only(@js(__('Loading…')));
        fetch(@js(url('admin/budget')) + '/' + budget.value + '/allocations-json').then((r) => r.json()).then((rows) => {
            only(@js(__('Select (Optional)')));
            rows.forEach((a) => { const o = document.createElement('option'); o.value = a.id; o.textContent = a.label; allocation.append(o); });
        });
    });
})();
</script>
@endpush
@endisset
