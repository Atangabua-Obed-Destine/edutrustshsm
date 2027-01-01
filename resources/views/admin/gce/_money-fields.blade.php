{{-- Amount (when $amount is not null), date, method, cash box or bank, reference. Uses $boxes. --}}
@if($amount !== null)
<div>
    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Amount') }}</label>
    <input type="number" step="1" min="1" name="amount" required value="{{ old('amount', $amount > 0 ? (float) $amount : '') }}" class="border w-full rounded-lg border-gray-200 text-sm">
</div>
@endif
<div class="grid grid-cols-2 gap-2">
    <div>
        <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Date') }}</label>
        <input type="date" name="payment_date" required max="{{ now()->toDateString() }}" value="{{ old('payment_date', now()->toDateString()) }}" class="border w-full rounded-lg border-gray-200 text-sm">
    </div>
    <div>
        <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Method') }}</label>
        <select name="payment_method" required class="border w-full rounded-lg border-gray-200 text-sm">
            @foreach(\App\Http\Controllers\Admin\IncomeController::METHODS as $method)
                <option value="{{ $method }}" @selected(old('payment_method', 'Cash') === $method)>{{ __($method) }}</option>
            @endforeach
        </select>
    </div>
</div>
<div>
    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Cash box or bank') }}</label>
    <select name="payment_account_id" required class="border w-full rounded-lg border-gray-200 text-sm">
        @foreach($boxes as $box)
            <option value="{{ $box->id }}" @selected(old('payment_account_id') == $box->id)>{{ $box->title }}</option>
        @endforeach
    </select>
</div>
<input type="text" name="reference" maxlength="100" value="{{ old('reference') }}" placeholder="{{ __('Reference (optional)') }}" class="border w-full rounded-lg border-gray-200 text-sm">
