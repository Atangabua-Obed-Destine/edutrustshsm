@extends('layouts.admin')

@section('title', $title)
@section('breadcrumb', __('Accounting > Reports') . ' > ' . $title)

@section('content')
@php
    $currency = \App\Models\SchoolSetting::current()?->money_name ?? 'FCFA';
@endphp

<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ $title }}</h3>
            <p class="mt-1 text-sm text-gray-500">
                {{ __('Outstanding balances grouped by how long they have been due.') }}
            </p>
        </div>
        <div class="flex items-center gap-2">
            @can('accounting-report.export')
            <a href="{{ route('admin.accounting-reports.aging-export', ['report' => $exportKey] + request()->query() + ['format' => 'pdf']) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">PDF</a>
            <a href="{{ route('admin.accounting-reports.aging-export', ['report' => $exportKey] + request()->query() + ['format' => 'csv']) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">CSV</a>
            @endcan
            <a href="{{ route('admin.accounting-reports.index') }}" class="text-sm text-blue-600 hover:underline ml-2">
                {{ __('Back to Reports') }}
            </a>
        </div>
    </div>

    <form method="GET" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4">
        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('As of') }}</label>
                <input type="date" name="as_of" value="{{ $asOf }}" class="rounded-lg border border-gray-300 text-sm px-3 py-2">
            </div>
            @if(($kind ?? null) === 'student' && isset($forms))
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Class') }}</label>
                <select name="form_id" class="rounded-lg border border-gray-300 text-sm px-3 py-2">
                    <option value="">{{ __('All forms') }}</option>
                    @foreach($forms as $form)
                    <option value="{{ $form->id }}" @selected(request('form_id') == $form->id)>{{ $form->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <button type="submit" class="px-4 py-2 bg-slate-800 text-white rounded-lg text-sm font-medium hover:bg-slate-700">
                {{ __('Filter') }}
            </button>
        </div>
    </form>

    @if(in_array(\App\Services\AgingReportService::NO_DUE, $buckets, true))
    <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl px-4 py-3 text-sm">
        {{ __('Some fees have no due date, so they cannot be aged. Set when each fee is due on the fee structure.') }}
        @if(\Illuminate\Support\Facades\Route::has('admin.fee-structures.index'))
        <a href="{{ route('admin.fee-structures.index') }}" class="underline font-medium">{{ __('Open the fee structure') }}</a>
        @endif
    </div>
    @endif

    {{-- Bucket summary --}}
    <div class="grid grid-cols-2 {{ count($buckets) > 4 ? 'md:grid-cols-6' : 'md:grid-cols-5' }} gap-4">
        @foreach($buckets as $bucket)
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 text-center">
            <p class="text-xs font-medium text-gray-500 uppercase tracking-wider">
                {{ $bucket === \App\Services\AgingReportService::NO_DUE ? __('No due date') : $bucket.' '.__('days') }}
            </p>
            <p class="text-lg font-bold mt-1 {{ str_ends_with($bucket, '+') && ($totals[$bucket] ?? 0) > 0 ? 'text-red-600' : 'text-gray-900' }}">
                {{ format_amount($totals[$bucket] ?? 0) }}
            </p>
        </div>
        @endforeach
        <div class="bg-slate-800 rounded-xl shadow-sm p-4 text-center">
            <p class="text-xs font-medium text-slate-300 uppercase tracking-wider">{{ __('Total') }}</p>
            <p class="text-lg font-bold text-white mt-1">{{ format_amount($totals['total'] ?? 0) }}</p>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wider">
                <tr>
                    <th class="px-6 py-3 text-left">{{ $subject }}</th>
                    @if(($kind ?? null) === 'student')
                    <th class="px-6 py-3 text-left">{{ __('Class') }}</th>
                    <th class="px-6 py-3 text-left">{{ __('Fee') }}</th>
                    @endif
                    <th class="px-6 py-3 text-left">{{ ($kind ?? null) === 'student' ? __('Due') : __('Oldest entry') }}</th>
                    <th class="px-6 py-3 text-center">{{ __('Days') }}</th>
                    <th class="px-6 py-3 text-center">{{ __('Bucket') }}</th>
                    <th class="px-6 py-3 text-right">{{ __('Balance') }} ({{ $currency }})</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($rows as $row)
                <tr class="hover:bg-gray-50">
                    <td class="px-6 py-3 font-medium text-gray-900">
                        @if(($kind ?? null) === 'student')
                            {{ $row->student?->first_name }} {{ $row->student?->last_name }}
                            <span class="text-gray-400 text-xs">{{ $row->student?->student_id }}</span>
                        @else
                            <span class="text-gray-400">{{ $row->account->account_code }}</span>
                            {{ $row->account->account_name }}
                        @endif
                    </td>
                    @if(($kind ?? null) === 'student')
                    <td class="px-6 py-3 text-gray-600">{{ $row->class ?? '—' }}</td>
                    <td class="px-6 py-3 text-gray-600">{{ $row->category ?? '—' }}</td>
                    @endif
                    <td class="px-6 py-3 text-gray-600">
                        @php $d = ($kind ?? null) === 'student' ? $row->due_date : $row->oldest_entry; @endphp
                        {{ $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : '—' }}
                    </td>
                    <td class="px-6 py-3 text-center {{ $row->days_overdue > 90 ? 'text-red-600 font-semibold' : 'text-gray-600' }}">
                        {{ $row->days_overdue ?? '—' }}
                    </td>
                    <td class="px-6 py-3 text-center">
                        <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-semibold
                            {{ str_ends_with($row->bucket, '+') ? 'bg-red-100 text-red-700' : 'bg-slate-100 text-slate-700' }}">
                            {{ $row->bucket === \App\Services\AgingReportService::NO_DUE ? __('No due date') : $row->bucket }}
                        </span>
                    </td>
                    <td class="px-6 py-3 text-right font-medium text-gray-900">{{ format_amount($row->balance) }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="{{ ($kind ?? null) === 'student' ? 7 : 5 }}" class="px-6 py-12 text-center text-gray-500">
                        {{ __('Nothing outstanding.') }}
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
