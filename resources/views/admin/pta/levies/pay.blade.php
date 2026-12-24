@extends('layouts.admin')
@section('title', __('Record a payment'))
@section('breadcrumb', __('PTA Management'))

@section('content')
<?php
    $into = old('into', $last && $maySchool ? 'school' : 'pta');
    $kind = old('category_id', $last?->category_id);
    $box = old('payment_account_id', $last?->payment_account_id);
    $confirm = [
        'title' => __('Record this PTA payment?'), 'amountField' => 'amount', 'amountLabel' => $student->full_name, 'currency' => $currency,
        'rows' => [[__('Levy'), $levy->title()], [__('Date'), 'field:payment_date'], [__('Method'), 'field:payment_method'],
            ...($maySchool ? [[__('Where does the money go?'), 'field:into'], [__('Cash box or bank account'), 'field:payment_account_id']] : [])],
        'rules' => [
            ['rule' => 'future', 'field' => 'payment_date', 'level' => 'stop', 'text' => __('The date is after today.')],
            ['rule' => 'max', 'field' => 'amount', 'max' => $left, 'level' => 'stop', 'text' => __('This is :amount more than what is left to pay.')],
        ],
    ];
?>
<div class="max-w-2xl mx-auto space-y-4" x-data="{ into: @js($into) }">
    <div>
        <a href="{{ route('admin.pta.levies.show', $levy) }}" class="text-xs text-gray-500 hover:text-gray-700">← {{ $levy->title() }}</a>
        <h3 class="text-lg font-semibold text-gray-800">{{ $student->full_name }}</h3>
        <p class="text-sm text-gray-500">{{ $student->student_id }} · {{ $enrollment?->classSection?->name }}</p>
    </div>

    @if(session('error'))
        <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ session('error') }}</div>
    @endif
    @if($errors->any())
        <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            @foreach($errors->all() as $e)<div>• {{ $e }}</div>@endforeach
        </div>
    @endif

    <div class="grid grid-cols-3 gap-3">
        @foreach([[__('Levy'), $levy->amount], [__('Paid'), $paid], [__('Left to pay'), $left]] as [$label, $figure])
            <div class="rounded-xl border border-gray-100 bg-white p-4 shadow-sm">
                <div class="text-xs text-gray-500">{{ $label }}</div>
                <div class="text-lg font-bold tabular-nums text-gray-800">{{ format_amount($figure) }}</div>
            </div>
        @endforeach
    </div>

    @if($left <= 0)
        <div class="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">{{ __(':name has already paid all of this levy.', ['name' => $student->full_name]) }}</div>
    @else
    <form method="POST" action="{{ route('admin.pta.levies.payments.store', [$levy, $student]) }}" class="space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-sm" data-confirm="{{ json_encode($confirm) }}">
        @csrf
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <div>
                <label for="amount" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Amount') }} ({{ $currency }}) *</label>
                <input id="amount" type="number" name="amount" step="any" min="1" max="{{ $left }}" required value="{{ old('amount', $left) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
            </div>
            <div>
                <label for="payment_date" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Date') }} *</label>
                <input id="payment_date" type="date" name="payment_date" required max="{{ now()->toDateString() }}" value="{{ old('payment_date', now()->toDateString()) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
            </div>
            <div>
                <label for="payment_method" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Method') }} *</label>
                <select id="payment_method" name="payment_method" required style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                    @foreach($methods as $m)<option value="{{ $m }}" @selected(old('payment_method', 'Cash') === $m)>{{ __($m) }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="reference" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Reference') }}</label>
                <input id="reference" type="text" name="reference" maxlength="120" value="{{ old('reference') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                <p class="mt-1 text-xs text-gray-500">{{ __('The transaction ID of a mobile-money payment, or the number on the bank slip.') }}</p>
            </div>
        </div>

        @if($maySchool)
        <fieldset class="space-y-2">
            <legend class="text-sm font-medium text-gray-700 mb-1">{{ __('Where does the money go?') }}</legend>
            <label class="flex items-start gap-2 text-sm text-gray-700">
                <input type="radio" name="into" value="pta" data-text="{{ __('The PTA keeps it') }}" x-model="into" class="mt-0.5" @checked($into === 'pta')>
                <span><strong>{{ __('The PTA keeps it') }}</strong><br><span class="text-xs text-gray-500">{{ __('It is listed here only. The school\'s cash book and accounts do not change.') }}</span></span>
            </label>
            <label class="flex items-start gap-2 text-sm text-gray-700">
                <input type="radio" name="into" value="school" data-text="{{ __('Into the school\'s accounts') }}" x-model="into" class="mt-0.5" @checked($into === 'school')>
                <span><strong>{{ __('Into the school\'s accounts') }}</strong><br><span class="text-xs text-gray-500">{{ __('It is also recorded as an income of the school, in the cash box or bank account you choose.') }}</span></span>
            </label>
            <div x-show="into === 'school'" @if($into !== 'school') x-cloak @endif class="grid grid-cols-1 gap-4 pt-2 md:grid-cols-2">
                <div>
                    <label for="payment_account_id" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Cash box or bank account') }} *</label>
                    <select id="payment_account_id" name="payment_account_id" :required="into === 'school'" :disabled="into !== 'school'" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <option value="">{{ __('Select') }}</option>
                        @foreach($accounts as $a)<option value="{{ $a->id }}" @selected((string) $box === (string) $a->id)>{{ $a->title }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label for="category_id" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Kind of income') }} *</label>
                    <select id="category_id" name="category_id" :required="into === 'school'" :disabled="into !== 'school'" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <option value="">{{ __('Select') }}</option>
                        @foreach($categories as $c)<option value="{{ $c->id }}" @selected((string) $kind === (string) $c->id)>{{ $c->title }}</option>@endforeach
                    </select>
                </div>
                @include('partials.money-place', ['class' => 'md:col-span-2'])
            </div>
        </fieldset>
        @else
            <input type="hidden" name="into" value="pta">
            <p class="text-sm text-gray-500">{{ __('The PTA keeps this money. To put it into the school\'s accounts, ask someone who may record an income.') }}</p>
        @endif

        <div class="flex items-center justify-end gap-3">
            <a href="{{ route('admin.pta.levies.show', $levy) }}" class="px-4 py-2 text-sm text-gray-600 hover:text-gray-800">{{ __('Cancel') }}</a>
            <button type="submit" class="bg-teal-600 text-white px-5 py-2 rounded-lg text-sm font-semibold hover:bg-teal-700">{{ __('Record the payment') }}</button>
        </div>
    </form>
    @endif
</div>
@endsection
