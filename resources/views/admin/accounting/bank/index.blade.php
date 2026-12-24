@extends('layouts.admin')

@section('title', __('Bank Reconciliation'))
@section('breadcrumb', __('Accounting > Bank Reconciliation'))

@section('content')
<div class="space-y-4 max-w-6xl">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Bank Reconciliation') }}</h3>
            <p class="text-sm text-gray-500 mt-1">{{ __('Check each bank, cash and mobile money statement against the ledger: tick the lines on the statement, post any charges or interest, and complete when the difference is nil.') }}</p>
        </div>
        @can('bank-reconciliation.create')
            <a href="{{ route('admin.bank-reconciliations.create') }}" class="shrink-0 bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('New reconciliation') }}</a>
        @endcan
    </div>

    <div class="bg-white rounded-lg border border-gray-200 overflow-hidden">
        <div class="px-4 py-3 border-b border-gray-200">
            <h4 class="text-sm font-semibold text-gray-700">{{ __('Accounts') }}</h4>
        </div>
        <table class="w-full text-sm">
            <thead class="bg-gray-50 border-b border-gray-200 text-xs uppercase text-gray-500">
                <tr>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Account') }}</th>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Payment account') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Balance in the books today') }}</th>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Last reconciled to') }}</th>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('In progress') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Action') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($accounts as $account)
                    <tr>
                        <td class="px-4 py-2 text-gray-800"><span class="font-mono">{{ $account->account_code }}</span> {{ $account->account_name }}</td>
                        <td class="px-4 py-2 text-gray-600">{{ $status[$account->id]['cash_book']?->title ?? __('None linked') }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($status[$account->id]['book']) }}</td>
                        <td class="px-4 py-2 text-gray-600">
                            @if($status[$account->id]['last'])
                                <a href="{{ route('admin.bank-reconciliations.show', $status[$account->id]['last']) }}" class="text-blue-600 hover:underline">{{ format_date($status[$account->id]['last']->statement_date) }}</a>
                            @else
                                <span class="text-gray-400">{{ __('Never') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-gray-600">
                            @if($status[$account->id]['open'])
                                <a href="{{ route('admin.bank-reconciliations.show', $status[$account->id]['open']) }}" class="text-blue-600 hover:underline">{{ __('Statement of :date', ['date' => format_date($status[$account->id]['open']->statement_date)]) }}</a>
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right">
                            @if($status[$account->id]['open'])
                                <a href="{{ route('admin.bank-reconciliations.show', $status[$account->id]['open']) }}" class="text-blue-600 hover:underline font-medium">{{ __('Continue') }}</a>
                            @else
                                @can('bank-reconciliation.create')
                                    <a href="{{ route('admin.bank-reconciliations.create', ['account_id' => $account->id]) }}" class="text-blue-600 hover:underline font-medium">{{ __('Start') }}</a>
                                @endcan
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-6 text-center text-gray-500">{{ __('No bank, cash or mobile money account (class 5) is active in the chart of accounts.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="bg-white rounded-lg border border-gray-200 overflow-hidden">
        <form method="GET" class="px-4 py-3 border-b border-gray-200 flex flex-wrap items-end gap-3">
            <h4 class="text-sm font-semibold text-gray-700 mr-auto self-center">{{ __('Reconciliations') }}</h4>
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Account') }}</label>
                <select name="account_id" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
                    <option value="">{{ __('All') }}</option>
                    @foreach($accounts as $account)
                        <option value="{{ $account->id }}" @selected((string) request('account_id') === (string) $account->id)>{{ $account->account_code }} {{ $account->account_name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Status') }}</label>
                <select name="status" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
                    <option value="">{{ __('All') }}</option>
                    <option value="in_progress" @selected(request('status') === 'in_progress')>{{ __('In progress') }}</option>
                    <option value="completed" @selected(request('status') === 'completed')>{{ __('Completed') }}</option>
                </select>
            </div>
            <button type="submit" class="rounded-lg border border-gray-300 bg-white px-4 py-1.5 text-sm text-gray-700 hover:bg-gray-100">{{ __('Filter') }}</button>
        </form>
        <table class="w-full text-sm">
            <thead class="bg-gray-50 border-b border-gray-200 text-xs uppercase text-gray-500">
                <tr>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Statement date') }}</th>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Account') }}</th>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Reference') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Statement closing balance') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Balance in the books') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Difference') }}</th>
                    <th class="px-4 py-2 text-left font-semibold">{{ __('Status') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Action') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($reconciliations as $rec)
                    <tr class="hover:bg-gray-50">
                        <td class="px-4 py-2 text-gray-800">{{ format_date($rec->statement_date) }}</td>
                        <td class="px-4 py-2 text-gray-700"><span class="font-mono">{{ $rec->account?->account_code }}</span> {{ $rec->account?->account_name }}</td>
                        <td class="px-4 py-2 text-gray-600">{{ $rec->statement_reference ?: '—' }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($rec->statement_closing_balance) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($rec->book_balance) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums {{ abs((float) $rec->difference) < 0.005 ? 'text-gray-700' : 'text-red-700 font-medium' }}">{{ format_amount($rec->difference) }}</td>
                        <td class="px-4 py-2">
                            @if($rec->isCompleted())
                                <span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-green-100 text-green-800">{{ __('Completed') }}</span>
                            @else
                                <span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-amber-100 text-amber-800">{{ __('In progress') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right whitespace-nowrap">
                            <a href="{{ route('admin.bank-reconciliations.show', $rec) }}" class="text-blue-600 hover:underline font-medium">{{ __('Open') }}</a>
                            @if($rec->isCompleted())
                                <a href="{{ route('admin.bank-reconciliations.report', $rec) }}" class="ml-3 text-blue-600 hover:underline" target="_blank" rel="noopener">{{ __('Print') }}</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-4 py-6 text-center text-gray-500">{{ __('No reconciliation yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div>{{ $reconciliations->links() }}</div>
</div>
@endsection
