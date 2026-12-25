@extends('layouts.admin')

@section('title', __('Account Book'))
@section('breadcrumb', __('Payment Accounts > Account Book'))

@php $currency = \App\Models\SchoolSetting::current()->money_name ?? 'FCFA'; @endphp

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ $account->title }}</h3>
            <p class="text-sm text-gray-500">{{ $account->accountType?->title }} · {{ __('Balance') }}:
                <span class="font-bold text-blue-700">{{ format_amount($account->current_balance) }} {{ $currency }}</span>
            </p>
        </div>
        <div class="space-x-2">
            <a href="{{ route('admin.payment-account.deposit-form', $account) }}" class="bg-green-600 hover:bg-green-700 text-white px-3 py-2 rounded-lg text-sm">{{ __('Deposit') }}</a>
            <a href="{{ route('admin.payment-account.withdraw-form', $account) }}" class="bg-amber-600 hover:bg-amber-700 text-white px-3 py-2 rounded-lg text-sm">{{ __('Withdraw') }}</a>
            @php $__confirm1 = ['title' => __('Recompute the balance?'), 'warning' => __('The balance is worked out again from every transaction on this account. Use it when the balance looks wrong.'), 'tick' => __('I want the balance recomputed.'), 'confirm' => __('Yes, recompute')]; @endphp
            <form method="POST" action="{{ route('admin.payment-account.recompute', $account) }}" class="inline" data-confirm='@json($__confirm1)'>
                @csrf
                <button type="submit" class="bg-slate-200 hover:bg-slate-300 text-slate-700 px-3 py-2 rounded-lg text-sm">{{ __('Recompute') }}</button>
            </form>
            <a href="{{ route('admin.payment-account.index') }}" class="text-sm text-gray-600 hover:text-gray-800 px-2">{{ __('Back') }}</a>
        </div>
    </div>

    {{-- Paging redraws only this part (data-list-region). A running-balance
         ledger keeps its order, so its headings do not sort. --}}
    <div class="space-y-4" data-list-region="account-book">
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
        <x-list.toolbar :list="$list" :rows="$transactions" />
        <div class="overflow-x-auto">
        <table class="w-full">
            <thead class="bg-gray-50 border-b border-gray-200">
                <tr>
                    <x-list.th :list="$list" key="date" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase" />
                    <x-list.th :list="$list" key="description" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase" />
                    <x-list.th :list="$list" key="source" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase" />
                    <x-list.th :list="$list" key="method" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase" />
                    <x-list.th :list="$list" key="debit" class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase" />
                    <x-list.th :list="$list" key="credit" class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase" />
                    <x-list.th :list="$list" key="balance" class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase" />
                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Action') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @forelse($transactions as $txn)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-3 text-sm text-gray-600">{{ $txn->transaction_date->format('d/m/Y') }}</td>
                    <td class="px-4 py-3 text-sm text-gray-900">{{ $txn->shown_title ?? '—' }}
                        @if($txn->ledgerAccount)<span class="block text-xs text-gray-400">{{ $txn->ledgerAccount->account_code }} · {{ app()->getLocale() === 'fr' && $txn->ledgerAccount->account_name_fr ? $txn->ledgerAccount->account_name_fr : $txn->ledgerAccount->account_name }}</span>@endif
                        @if($txn->reason && $txn->description)<span class="block text-xs text-gray-500">{{ $txn->description }}</span>@endif</td>
                    <td class="px-4 py-3 text-sm">
                        <span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-slate-100 text-slate-600">{{ $txn->reference_type ? str_replace('_', ' ', $txn->reference_type) : 'manual' }}</span>
                    </td>
                    <td class="px-4 py-3 text-sm text-gray-600">{{ say_code($txn->payment_method) }}</td>
                    <td class="px-4 py-3 text-sm text-right text-red-700">{{ $txn->transaction_type === 'debit' ? format_amount($txn->amount) : '' }}</td>
                    <td class="px-4 py-3 text-sm text-right text-green-700">{{ $txn->transaction_type === 'credit' ? format_amount($txn->amount) : '' }}</td>
                    <td class="px-4 py-3 text-sm text-right font-medium text-gray-900">{{ format_amount($txn->balance_after) }}</td>
                    <td class="px-4 py-3 text-right">
                        @unless($txn->isLinked())
                        @php $__confirm2 = ['title' => __('Delete this transaction?'), 'warning' => $txn->chart_of_account_id ? __('The account balance moves back by this amount, and its entry in the ledger is reversed.') : __('The account balance moves back by this amount.'), 'amount' => (float) $txn->amount, 'rows' => [[__('Date'), $txn->transaction_date?->format('d/m/Y')], [__('Description'), $txn->shown_title]], 'tick' => __('I have checked this is the transaction to delete.'), 'confirm' => __('Yes, delete it')]; @endphp
                        <form method="POST" action="{{ route('admin.payment-account.transaction.destroy', $txn) }}" class="inline" data-confirm='@json($__confirm2)'>
                            @csrf @method('DELETE')
                            <button type="submit" class="text-red-600 hover:text-red-800 text-xs font-medium">{{ __('Delete') }}</button>
                        </form>
                        @else
                        <span class="text-xs text-gray-400">{{ __('linked') }}</span>
                        @endunless
                    </td>
                </tr>
                @empty
                <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">{{ __('No transactions yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
    </div>

    <div>{{ $transactions->links() }}</div>
    </div>
</div>
@endsection
