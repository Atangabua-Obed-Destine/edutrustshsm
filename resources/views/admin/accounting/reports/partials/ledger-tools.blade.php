{{-- The full financial report and one account's ledger: on Reports, and on General Ledger for whoever has no Reports page. Needs $accounts, $fiscalYears, $currentYear. --}}
    @can('general-ledger.export')
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
        <p class="text-sm font-semibold text-gray-600">{{ __('Full financial report') }}</p>
        <p class="text-xs text-gray-500 mb-3">{{ __('Income statement, balance sheet, cash flow, trial balance and the detail behind them, beside the year before, in one PDF to print and sign. For a bank, a board or an auditor.') }}</p>
        @if($fiscalYears->isEmpty())
            <p class="text-sm text-amber-700">{{ __('Create a fiscal year first: the report covers one.') }}</p>
        @else
        <form method="GET" action="{{ route('admin.accounting-reports.financial-report') }}" class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
            <div>
                <label class="block text-xs text-gray-500 mb-1">{{ __('Fiscal Year') }}</label>
                <select name="fiscal_year_id" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                    @foreach($fiscalYears as $fy)<option value="{{ $fy->id }}" @selected($currentYear?->id === $fy->id)>{{ $fy->name }}</option>@endforeach
                </select>
            </div>
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('Up to (empty: today, or the end of the year)') }}</label><input type="date" name="to" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
            <button type="submit" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Download PDF') }}</button>
        </form>
        @endif
    </div>
    @endcan

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
        <p class="text-sm font-semibold text-gray-600 mb-3">{{ __('Account Ledger') }}</p>
        @if(request()->boolean('choose'))
        <p class="mb-3 text-sm text-blue-800 bg-blue-50 border border-blue-200 rounded-lg px-3 py-2">{{ __('Choose an account to see its ledger.') }}</p>
        @endif
        <form method="GET" action="{{ route('admin.accounting-reports.account-ledger') }}" class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
            <div>
                <label class="block text-xs text-gray-500 mb-1">{{ __('Select Account') }}</label>
                <select name="account_id" data-find style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" required>
                    <option value="">{{ __('Select Account') }}</option>
                    @foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->account_code }} — {{ $a->account_name }}</option>@endforeach
                </select>
            </div>
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('Start Date') }}</label><input type="date" name="start_date" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('End Date') }}</label><input type="date" name="end_date" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
            <button type="submit" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('View') }}</button>
        </form>
    </div>
