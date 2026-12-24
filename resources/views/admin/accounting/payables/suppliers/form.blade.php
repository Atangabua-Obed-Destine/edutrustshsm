@extends('layouts.admin')

@section('title', $supplier->exists ? __('Edit supplier') : __('Add supplier'))
@section('breadcrumb', __('Accounting > Payables > Suppliers'))

@section('content')
<div class="space-y-4 max-w-3xl">
    <div>
        <h3 class="text-lg font-semibold text-gray-700">{{ $supplier->exists ? __('Edit supplier') : __('Add supplier') }}</h3>
        <p class="text-sm text-gray-500">{{ __('The payment terms set the due date of each new bill: that many days after the bill date.') }}</p>
    </div>

    @include('admin.accounting.payables.partials.errors')

    <form method="POST" action="{{ $supplier->exists ? route('admin.suppliers.update', $supplier) : route('admin.suppliers.store') }}"
          class="bg-white rounded-lg border border-gray-200 p-5 grid grid-cols-1 md:grid-cols-2 gap-4">
        @csrf
        @if($supplier->exists) @method('PUT') @endif

        <div class="md:col-span-2">
            <label for="name" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Name') }} <span class="text-red-600">*</span></label>
            <input type="text" id="name" name="name" required maxlength="255" value="{{ old('name', $supplier->name) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <div>
            <label for="phone" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Phone') }}</label>
            <input type="text" id="phone" name="phone" maxlength="50" value="{{ old('phone', $supplier->phone) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <div>
            <label for="email" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Email') }}</label>
            <input type="email" id="email" name="email" maxlength="255" value="{{ old('email', $supplier->email) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <div class="md:col-span-2">
            <label for="address" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Address') }}</label>
            <input type="text" id="address" name="address" maxlength="255" value="{{ old('address', $supplier->address) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <div>
            <label for="tax_number" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Tax number (NIU)') }}</label>
            <input type="text" id="tax_number" name="tax_number" maxlength="64" value="{{ old('tax_number', $supplier->tax_number) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <div>
            <label for="payment_terms_days" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Payment terms (days)') }}</label>
            <input type="number" id="payment_terms_days" name="payment_terms_days" min="0" max="365" step="1" value="{{ old('payment_terms_days', $supplier->payment_terms_days) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
            <p class="mt-1 text-xs text-gray-500">{{ __('Empty: due on the bill date.') }}</p>
        </div>
        <div class="md:col-span-2">
            <label for="bank_details" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Bank details') }}</label>
            <input type="text" id="bank_details" name="bank_details" maxlength="255" value="{{ old('bank_details', $supplier->bank_details) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <label class="md:col-span-2 flex items-center gap-2 text-sm text-gray-700">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" class="rounded border-gray-300" @checked(old('is_active', $supplier->is_active))>
            {{ __('Active: offered on new bills and payments') }}
        </label>

        <div class="md:col-span-2 flex justify-end gap-2 border-t border-gray-100 pt-4">
            <a href="{{ route('admin.suppliers.index') }}" class="border border-gray-300 bg-white hover:bg-gray-50 px-4 py-2 rounded-lg text-sm">{{ __('Cancel') }}</a>
            <button type="submit" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Save supplier') }}</button>
        </div>
    </form>
</div>
@endsection
