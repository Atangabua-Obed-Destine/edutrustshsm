@extends('layouts.admin')

@section('title', __('Months').' · '.$fiscalYear->name)
@section('breadcrumb', __('Accounting > Fiscal Years > Months'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Months of :year', ['year' => $fiscalYear->name]) }}</h3>
            <p class="text-sm text-gray-500 mt-1 max-w-3xl">{{ __('Close each month once its books are checked. Months close in order and reopen newest first; a reopen needs a reason, kept on the month. A receipt or expense recorded later with a date in a closed month is posted on the day it is recorded.') }}</p>
        </div>
        <a href="{{ route('admin.fiscal-years.index') }}" class="text-sm text-gray-600 hover:text-gray-900">{{ __('Back to fiscal years') }}</a>
    </div>

    @if($fiscalYear->is_closed)
        <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700">{{ __('This fiscal year is closed. Reopen the year to change its months.') }}</div>
    @endif

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 border-b border-gray-200">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Month') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('From') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('To') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Status') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('History') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Action') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($periods as $period)
                    <tr class="align-top">
                        <td class="px-4 py-3 font-medium text-gray-900">{{ $period->label }}</td>
                        <td class="px-4 py-3 text-gray-600">{{ format_date($period->start_date) }}</td>
                        <td class="px-4 py-3 text-gray-600">{{ format_date($period->end_date) }}</td>
                        <td class="px-4 py-3">
                            @if($period->is_closed)
                                <span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-slate-200 text-slate-700">{{ __('Closed') }}</span>
                                <div class="text-xs text-gray-500 mt-1">{{ format_date($period->closed_at, true) }}@if($period->closedBy) · {{ $period->closedBy->full_name ?? $period->closedBy->name }}@endif</div>
                            @else
                                <span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-green-100 text-green-800">{{ __('Open') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-xs text-gray-500 whitespace-pre-line max-w-md">{{ $period->closing_note }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @unless($fiscalYear->is_closed)
                                @if($nextToClose && $period->is($nextToClose))
                                    <form id="close-{{ $period->id }}" method="POST" action="{{ route('admin.accounting-periods.close', $period) }}" class="hidden">@csrf</form>
                                    <button type="button" class="rounded-lg bg-slate-800 hover:bg-slate-900 px-3 py-1.5 text-xs font-medium text-white"
                                        data-review-url="{{ route('admin.accounting-periods.preview-close', $period) }}"
                                        data-confirm-form="close-{{ $period->id }}"
                                        data-confirm-label="{{ __('Close :month', ['month' => $period->label]) }}"
                                        data-confirm-check="{{ __('I have checked this month and want to lock it.') }}">{{ __('Close month') }}</button>
                                @endif
                                @if($lastClosed && $period->is($lastClosed))
                                    <form id="reopen-{{ $period->id }}" method="POST" action="{{ route('admin.accounting-periods.reopen', $period) }}" class="hidden">@csrf</form>
                                    <button type="button" class="rounded-lg border border-gray-300 bg-white hover:bg-gray-50 px-3 py-1.5 text-xs font-medium text-gray-700"
                                        data-review-url="{{ route('admin.accounting-periods.preview-reopen', $period) }}"
                                        data-confirm-form="reopen-{{ $period->id }}"
                                        data-confirm-label="{{ __('Reopen :month', ['month' => $period->label]) }}"
                                        data-confirm-tone="danger"
                                        data-needs-reason="1"
                                        data-confirm-check="{{ __('I understand the figures of this month may change.') }}">{{ __('Reopen') }}</button>
                                @endif
                            @endunless
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-gray-500">{{ __('This fiscal year has no months.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@include('admin.accounting.partials.review-dialog')
@endsection
