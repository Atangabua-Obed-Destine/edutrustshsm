@extends('layouts.admin')

@section('title', __('Accounting Reports'))
@section('breadcrumb', __('Accounting > Reports'))

@section('content')
@php
    $currency = \App\Models\SchoolSetting::current()?->money_name ?? 'FCFA';

    $reports = [
        [
            'route' => 'admin.accounting-reports.student-fee-aging',
            'title' => __('Student Fee Aging'),
            'blurb' => __('Who owes school fees, and for how long.'),
        ],
        [
            'route' => 'admin.accounting-reports.receivables-aging',
            'title' => __('Receivables Aging'),
            'blurb' => __('Money owed to the school, by age.'),
        ],
        [
            'route' => 'admin.accounting-reports.payables-aging',
            'title' => __('Payables Aging'),
            'blurb' => __('Money the school owes, by age.'),
        ],
        [
            'route' => 'admin.accounting-reports.budget-vs-actual',
            'title' => __('Budget vs Actual'),
            'blurb' => __('Planned spend against what was actually spent.'),
        ],
        [
            'route' => 'admin.accounting-reports.trial-balance',
            'title' => __('Trial Balance'),
            'blurb' => __('Debits and credits across every account.'),
        ],
        [
            'route' => 'admin.accounting-reports.balance-sheet',
            'title' => __('Balance Sheet'),
            'blurb' => __('Assets against liabilities and equity.'),
        ],
        [
            'route' => 'admin.accounting-reports.income-statement',
            'title' => __('Income Statement'),
            'blurb' => __('Revenue against expenses for the period.'),
        ],
        [
            'route' => 'admin.accounting-reports.ledger-health',
            'title' => __('Ledger Health'),
            'blurb' => __('Checks that every record is posted once, correctly, in the right year.'),
        ],
        [
            'route' => 'admin.accounting-reports.cash-flow-statement',
            'title' => __('Cash Flow Statement'),
            'blurb' => __('Where the cash came from and where it went.'),
        ],
        [
            'route' => 'admin.accounting-reports.comparative-cash-flow',
            'title' => __('Comparative Cash Flow'),
            'blurb' => __('This period beside the one before, line by line.'),
        ],
    ];
@endphp

<div class="space-y-6">
    <div>
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Accounting Reports') }}</h3>
        <p class="mt-1 text-sm text-gray-500">{{ __('As of') }} {{ $asOf->format('d/m/Y') }}</p>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <p class="text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('Outstanding Fees') }}</p>
            <p class="text-2xl font-bold text-gray-900 mt-1">{{ format_amount($outstandingFees) }}</p>
            <p class="text-xs text-gray-400 mt-1">{{ $currency }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <p class="text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('Students Owing') }}</p>
            <p class="text-2xl font-bold text-gray-900 mt-1">{{ number_format($studentsOwing) }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <p class="text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('Receivables') }}</p>
            <p class="text-2xl font-bold text-gray-900 mt-1">{{ format_amount($receivables) }}</p>
            <p class="text-xs text-gray-400 mt-1">{{ __('posted ledger') }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <p class="text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('Payables') }}</p>
            <p class="text-2xl font-bold text-gray-900 mt-1">{{ format_amount($payables) }}</p>
            <p class="text-xs text-gray-400 mt-1">{{ __('posted ledger') }}</p>
        </div>
    </div>

    @can('general-ledger.view')
    @include('admin.accounting.reports.partials.ledger-tools')
    @endcan

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        @foreach($reports as $report)
        <a href="{{ route($report['route']) }}"
           class="block bg-white rounded-xl shadow-sm border border-gray-200 p-5 hover:border-slate-400 hover:shadow transition">
            <h3 class="font-semibold text-gray-900">{{ $report['title'] }}</h3>
            <p class="mt-1 text-sm text-gray-500">{{ $report['blurb'] }}</p>
        </a>
        @endforeach
    </div>
</div>
@endsection
