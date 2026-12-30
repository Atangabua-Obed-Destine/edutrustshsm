@extends('layouts.admin')

@section('title', __('Balance Sheet'))
@section('breadcrumb', __('Accounting > Reports > Balance Sheet'))

@php($currency = \App\Models\SchoolSetting::current()->money_name ?? 'FCFA')

@section('content')
<div class="space-y-4">
    <div class="flex items-center justify-between">
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Balance Sheet') }} <span class="text-sm text-gray-400">(Bilan)</span></h3>
        <form method="GET" class="flex items-end gap-2">
            <div><label class="block text-xs text-gray-500 mb-1">{{ __('As of') }}</label><input type="date" name="end_date" value="{{ $to }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
            <button class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('View') }}</button>
        </form>
        @include('admin.accounting.reports.partials.export-links', ['report' => 'balance-sheet'])
    </div>


    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <h4 class="font-semibold text-gray-700 mb-3 border-b pb-2">{{ __('Assets') }} (Actif)</h4>
            @foreach(['fixed_assets' => __('Fixed assets (class 2)'), 'stocks' => __('Stocks (class 3)'), 'receivables' => __('Receivables (class 4)'), 'cash' => __('Treasury - assets (class 5)')] as $key => $label)
                @if($sections[$key]->isNotEmpty())
                    <p class="text-xs font-semibold uppercase text-gray-400 mt-3 mb-1">{{ $label }}</p>
                    @foreach($sections[$key] as $row)
                        @include('admin.accounting.reports.partials.balance-row', ['row' => $row])
                    @endforeach
                @endif
            @endforeach
            <div class="flex justify-between text-sm font-bold border-t mt-2 pt-2"><span>{{ __('Total Assets') }}</span><span>{{ format_amount($totalAssets, true) }} {{ $currency }}</span></div>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <h4 class="font-semibold text-gray-700 mb-3 border-b pb-2">{{ __('Equity & Liabilities') }} (Passif)</h4>
            <p class="text-xs font-semibold uppercase text-gray-400 mt-3 mb-1">{{ __('Equity (class 1)') }}</p>
            @foreach($sections['equity'] as $row)
                @include('admin.accounting.reports.partials.balance-row', ['row' => $row])
            @endforeach
            @if(abs($earlierResult) >= 0.01)
                <div class="flex justify-between text-sm py-1 text-indigo-700"><span>{{ __('Earlier results not yet closed') }}</span><span>{{ format_amount($earlierResult, true) }}</span></div>
            @endif
            <div class="flex justify-between text-sm py-1 text-indigo-700"><span>{{ __('Result of this fiscal year') }}</span><span>{{ format_amount($currentResult, true) }}</span></div>
            <div class="flex justify-between text-sm font-semibold border-t mt-1 pt-1"><span>{{ __('Total equity') }}</span><span>{{ format_amount($totalEquity, true) }}</span></div>

            @foreach(['financial_debts' => __('Financial debts (16-19)'), 'payables' => __('Payables (class 4)'), 'bank_overdrafts' => __('Treasury - liabilities (overdrafts)')] as $key => $label)
                @if($sections[$key]->isNotEmpty())
                    <p class="text-xs font-semibold uppercase text-gray-400 mt-3 mb-1">{{ $label }}</p>
                    @foreach($sections[$key] as $row)
                        @include('admin.accounting.reports.partials.balance-row', ['row' => $row])
                    @endforeach
                @endif
            @endforeach
            <div class="flex justify-between text-sm font-bold border-t mt-2 pt-2"><span>{{ __('Total Equity & Liabilities') }}</span><span>{{ format_amount($totalEquity + $totalLiab, true) }} {{ $currency }}</span></div>
        </div>
    </div>

    <div class="px-4 py-3 rounded-lg text-sm {{ $balanced ? 'bg-green-50 text-green-800 border border-green-200' : 'bg-red-50 text-red-800 border border-red-200' }}">
        <span aria-hidden="true">{{ $balanced ? '✓' : '⚠' }}</span> {{ $balanced ? __('Balanced: Assets = Equity + Liabilities') : __('Out of balance — investigate.') }}
    </div>

    @if($unclassified->isNotEmpty())
        <div class="bg-white rounded-xl shadow-sm border border-amber-200 p-5">
            <h4 class="font-semibold text-gray-700 mb-1">{{ __('Outside the balance sheet (class 9 and others)') }}</h4>
            <p class="text-xs text-gray-500 mb-2">{{ __('Commitments and analytical accounts are a separate set of books. They are listed here and left out of the totals.') }}</p>
            @foreach($unclassified as $row)
                @include('admin.accounting.reports.partials.balance-row', ['row' => $row])
            @endforeach
        </div>
    @endif

    @if($flagged->isNotEmpty())
        <div class="px-4 py-3 rounded-lg text-sm bg-amber-50 text-amber-800 border border-amber-200">
            {{ __('Some money sits on heading, inactive or deleted accounts. It is shown so the sheet balances; move it to a detail account with a journal entry.') }}
        </div>
    @endif
</div>
@endsection
