@extends('layouts.admin')

@section('title', __('New bank reconciliation'))
@section('breadcrumb', __('Accounting > Bank Reconciliation > New'))

@section('content')
<div class="max-w-2xl space-y-4"
     x-data="{
        defaults: @js($defaults),
        account: @js((string) old('chart_of_account_id', $selected ?: '')),
        opening: @js(old('statement_opening_balance')),
        pick() {
            const d = this.defaults[this.account];
            this.opening = d ? d.opening : '';
        },
        get last() { return (this.defaults[this.account] || {}).last_date || null; },
     }"
     x-init="if (opening === null || opening === '') pick()">
    <div>
        <h3 class="text-lg font-semibold text-gray-700">{{ __('New bank reconciliation') }}</h3>
        <p class="text-sm text-gray-500 mt-1">{{ __('Enter the figures printed on the statement. Every posted line on the account up to the statement date that is not yet reconciled is then listed for you to tick.') }}</p>
    </div>

    @if($errors->any())
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('admin.bank-reconciliations.store') }}" class="bg-white rounded-lg border border-gray-200 p-5 space-y-4">
        @csrf
        <div>
            <label for="chart_of_account_id" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Account') }} <span class="text-red-600">*</span></label>
            <select id="chart_of_account_id" name="chart_of_account_id" required data-find x-model="account" @change="pick()" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                <option value="">{{ __('Choose an account') }}</option>
                @foreach($accounts as $account)
                    <option value="{{ $account->id }}">{{ $account->account_code }} {{ $account->account_name }}</option>
                @endforeach
            </select>
            <p class="mt-1 text-xs text-gray-500" x-show="account">
                <span x-show="last">{{ __('Last reconciled to') }} <span x-text="last"></span>. {{ __('The new statement must be dated after it.') }}</span>
                <span x-show="!last">{{ __('This account has never been reconciled.') }}</span>
            </p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label for="statement_date" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Statement date') }} <span class="text-red-600">*</span></label>
                <input type="date" id="statement_date" name="statement_date" required max="{{ now()->toDateString() }}" value="{{ old('statement_date') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
            </div>
            <div>
                <label for="statement_reference" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Statement reference') }}</label>
                <input type="text" id="statement_reference" name="statement_reference" maxlength="100" value="{{ old('statement_reference') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
            </div>
            <div>
                <label for="statement_opening_balance" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Statement opening balance') }}</label>
                <input type="number" step="0.01" id="statement_opening_balance" name="statement_opening_balance" x-model="opening" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm text-right">
                <p class="mt-1 text-xs text-gray-500">{{ __('Carried from the last completed reconciliation. For reference only.') }}</p>
            </div>
            <div>
                <label for="statement_closing_balance" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Statement closing balance') }} <span class="text-red-600">*</span></label>
                <input type="number" step="0.01" id="statement_closing_balance" name="statement_closing_balance" required value="{{ old('statement_closing_balance') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm text-right">
                <p class="mt-1 text-xs text-gray-500">{{ __('Money held at the bank: an overdraft is entered as a negative figure.') }}</p>
            </div>
        </div>

        <div>
            <label for="notes" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Notes') }}</label>
            <textarea id="notes" name="notes" rows="2" maxlength="2000" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">{{ old('notes') }}</textarea>
        </div>

        <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
            <a href="{{ route('admin.bank-reconciliations.index') }}" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">{{ __('Cancel') }}</a>
            <button type="submit" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Start reconciliation') }}</button>
        </div>
    </form>
</div>
@endsection
