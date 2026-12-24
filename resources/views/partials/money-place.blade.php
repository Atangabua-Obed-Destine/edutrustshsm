{{-- Asks when the method and the account do not go together: cash into the
     bank, a transfer into the cash box (App\Support\MoneyPlace). Put inside
     the form that has payment_method and payment_account_id; $paidBy when the
     method is not chosen on the page (not $method: in many forms that is PUT or POST). --}}
<div data-money-place @isset($paidBy) data-method="{{ $paidBy }}" @endisset class="{{ $errors->has('place_checked') || old('place_checked') ? '' : 'hidden' }} rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 {{ $class ?? '' }}">
    <p data-money-place-text>{{ $errors->first('place_checked') }}</p>
    <label class="mt-2 flex items-start gap-2 font-medium">
        <input type="checkbox" name="place_checked" value="1" class="mt-0.5 rounded" @checked(old('place_checked'))>
        <span>{{ __('This is right: the money is in that account.') }}</span>
    </label>
</div>
@include('partials.money-place-script')
