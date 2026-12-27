@extends('layouts.admin')

@section('title', __('Account Ledger'))
@section('breadcrumb', __('Accounting > Reports > Account Ledger'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h3 class="text-lg font-semibold text-gray-700">{{ $account->account_code }} — {{ $account->account_name }}</h3>
        <div class="flex flex-wrap items-center gap-3">
            @can('general-ledger.export')
            <?php $q = array_filter(['account_id' => $account->id, 'start_date' => $from, 'end_date' => $to]); ?>
            <a href="{{ route('admin.accounting-reports.account-ledger-export', $q + ['format' => 'pdf']) }}" class="px-3 py-1.5 border border-gray-300 bg-white hover:bg-gray-50 rounded-lg text-sm text-gray-700">PDF</a>
            <a href="{{ route('admin.accounting-reports.account-ledger-export', $q + ['format' => 'csv']) }}" class="px-3 py-1.5 border border-gray-300 bg-white hover:bg-gray-50 rounded-lg text-sm text-gray-700">CSV</a>
            @endcan
            <a href="{{ route('admin.accounting-reports.general-ledger') }}" class="text-sm text-blue-600 hover:underline">{{ __('← General Ledger') }}</a>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <table class="w-full">
            <thead class="bg-gray-50 border-b border-gray-200">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Date') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Entry #') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Description') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Debit') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Credit') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Balance') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                <tr class="bg-gray-50"><td colspan="5" class="px-4 py-2 text-sm font-medium text-right">{{ __('Opening Balance') }}</td><td class="px-4 py-2 text-sm text-right font-semibold">{{ format_amount($opening) }}</td></tr>
                @forelse($rows as $r)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-2.5 text-sm text-gray-600">{{ $r->date->format('d/m/Y') }}</td>
                    <td class="px-4 py-2.5 text-sm font-mono text-gray-700">{{ $r->entry_number }}</td>
                    <td class="px-4 py-2.5 text-sm text-gray-700">{{ $r->description }}</td>
                    <td class="px-4 py-2.5 text-sm text-right">{{ $r->debit > 0 ? format_amount($r->debit) : '' }}</td>
                    <td class="px-4 py-2.5 text-sm text-right">{{ $r->credit > 0 ? format_amount($r->credit) : '' }}</td>
                    <td class="px-4 py-2.5 text-sm text-right font-medium">{{ format_amount($r->balance) }}</td>
                </tr>
                @empty
                <tr><td colspan="6" class="px-4 py-8 text-center text-gray-500">{{ __('No posted movements in this period.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
