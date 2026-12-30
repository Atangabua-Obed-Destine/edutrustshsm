@extends('layouts.admin')

@section('title', __('Trial Balance'))
@section('breadcrumb', __('Accounting > Reports > Trial Balance'))

@php($currency = \App\Models\SchoolSetting::current()->money_name ?? 'FCFA')
@php($balanced = abs($totals['closing_debit'] - $totals['closing_credit']) < 0.01)

@section('content')
<div class="space-y-4">
    <div class="flex items-center justify-between">
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Trial Balance') }}</h3>
        @include('admin.accounting.reports.partials.export-links', ['report' => 'trial-balance'])
    </div>

    @include('admin.accounting.reports.partials.period', ['class' => 'bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex flex-wrap items-end gap-3'])

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <?php $cell = fn ($v) => $v ? format_amount($v) : ''; ?>
        <table class="w-full">
            <thead class="bg-gray-50 border-b border-gray-200">
                <tr>
                    <th rowspan="2" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Code') }}</th>
                    <th rowspan="2" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Account Name') }}</th>
                    <th colspan="2" class="px-4 pt-2 text-center text-xs font-semibold text-gray-500 uppercase border-l border-gray-200">{{ __('Opening') }}</th>
                    <th colspan="2" class="px-4 pt-2 text-center text-xs font-semibold text-gray-500 uppercase border-l border-gray-200">{{ __('Period') }}</th>
                    <th colspan="2" class="px-4 pt-2 text-center text-xs font-semibold text-gray-500 uppercase border-l border-gray-200">{{ __('Closing') }}</th>
                </tr>
                <tr>
                    @foreach(range(1, 3) as $i)
                    <th class="px-4 pb-2 text-right text-xs font-semibold text-gray-500 uppercase border-l border-gray-200">{{ __('Debit') }}</th>
                    <th class="px-4 pb-2 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Credit') }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @forelse($rows->groupBy('class') as $class => $group)
                <tr class="bg-gray-50"><td colspan="8" class="px-4 py-2 text-xs font-semibold text-gray-600 uppercase">{{ __('Class') }} {{ \App\Services\Accounting\FinancialStatements::className((int) $class) }}</td></tr>
                @foreach($group as $r)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-2.5 text-sm font-mono text-gray-700"><a href="{{ route('admin.accounting-reports.account-ledger', array_filter(['account_id' => $r->account->id, 'start_date' => $from, 'end_date' => $to])) }}" class="hover:text-blue-700 hover:underline" title="{{ __('Open its ledger') }}">{{ $r->account->account_code }}</a></td>
                    <td class="px-4 py-2.5 text-sm text-gray-800">{{ $r->account->account_name }}@include('admin.accounting.reports.partials.account-flag', ['flag' => $r->flag])</td>
                    <td class="px-4 py-2.5 text-sm text-right border-l border-gray-100">{{ $cell($r->opening_debit) }}</td>
                    <td class="px-4 py-2.5 text-sm text-right">{{ $cell($r->opening_credit) }}</td>
                    <td class="px-4 py-2.5 text-sm text-right border-l border-gray-100">{{ format_amount($r->period_debit) }}</td>
                    <td class="px-4 py-2.5 text-sm text-right">{{ format_amount($r->period_credit) }}</td>
                    <td class="px-4 py-2.5 text-sm text-right border-l border-gray-100">{{ $cell($r->closing_debit) }}</td>
                    <td class="px-4 py-2.5 text-sm text-right">{{ $cell($r->closing_credit) }}</td>
                </tr>
                @endforeach
                <?php $c = $classes[$class]; ?>
                <tr class="text-gray-600">
                    <td colspan="2" class="px-4 py-2 text-xs text-right font-semibold">{{ __('Total class :n', ['n' => $class]) }}</td>
                    <td class="px-4 py-2 text-xs text-right font-semibold border-l border-gray-100">{{ $cell($c['opening_debit']) }}</td>
                    <td class="px-4 py-2 text-xs text-right font-semibold">{{ $cell($c['opening_credit']) }}</td>
                    <td class="px-4 py-2 text-xs text-right font-semibold border-l border-gray-100">{{ format_amount($c['period_debit']) }}</td>
                    <td class="px-4 py-2 text-xs text-right font-semibold">{{ format_amount($c['period_credit']) }}</td>
                    <td class="px-4 py-2 text-xs text-right font-semibold border-l border-gray-100">{{ $cell($c['closing_debit']) }}</td>
                    <td class="px-4 py-2 text-xs text-right font-semibold">{{ $cell($c['closing_credit']) }}</td>
                </tr>
                @empty
                <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">{{ __('No posted entries.') }}</td></tr>
                @endforelse
            </tbody>
            <tfoot class="bg-gray-50 border-t border-gray-200 font-bold">
                <tr>
                    <td colspan="2" class="px-4 py-3 text-sm text-right">{{ __('Total') }}</td>
                    <td class="px-4 py-3 text-sm text-right border-l border-gray-200">{{ format_amount($totals['opening_debit']) }}</td>
                    <td class="px-4 py-3 text-sm text-right">{{ format_amount($totals['opening_credit']) }}</td>
                    <td class="px-4 py-3 text-sm text-right border-l border-gray-200">{{ format_amount($totals['debit']) }}</td>
                    <td class="px-4 py-3 text-sm text-right">{{ format_amount($totals['credit']) }}</td>
                    <td class="px-4 py-3 text-sm text-right border-l border-gray-200">{{ format_amount($totals['closing_debit']) }}</td>
                    <td class="px-4 py-3 text-sm text-right">{{ format_amount($totals['closing_credit']) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>

    <div class="px-4 py-3 rounded-lg text-sm {{ $balanced ? 'bg-green-50 text-green-800 border border-green-200' : 'bg-red-50 text-red-800 border border-red-200' }}">
        <span aria-hidden="true">{{ $balanced ? '✓' : '⚠' }}</span> {{ $balanced ? __('Trial Balance Verified: Debits equal credits') : __('Out of balance — investigate.') }}
    </div>
</div>
@endsection
