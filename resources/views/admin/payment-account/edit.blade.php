@extends('layouts.admin')

@section('title', __('Edit Payment Account'))
@section('breadcrumb', __('Payment Accounts > Edit'))

@section('content')
<div class="max-w-3xl bg-white rounded-xl shadow-sm border border-gray-200 p-6">
    <h3 class="text-lg font-semibold text-gray-700 mb-6">{{ __('Edit Payment Account') }}</h3>
    <?php $openings = app(\App\Services\Accounting\OpeningEntries::class); $openingEntry = $openings->forPaymentAccount($account); ?>
    @if((float) $account->opening_balance > 0 && (! $openingEntry || ! $openingEntry->is_posted))
    <div class="mb-6 bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <span>
            {{ __('Opened with :amount. Unless an entry typed by hand already put it in the ledger, the ledger needs an opening entry for it.',['amount' => format_amount($account->opening_balance)]) }}
            @if($openingEntry) {{ __('A draft is ready: :n. Check it and post it.', ['n' => $openingEntry->entry_number]) }} @endif
        </span>
        @can('journal-entry.create')
        @if($openingEntry)
        <a href="{{ route('admin.journal-entries.show', $openingEntry) }}" class="shrink-0 text-center bg-amber-600 hover:bg-amber-500 text-white px-3 py-1.5 rounded-lg">{{ __('Open the draft') }}</a>
        @else
        <form method="POST" action="{{ route('admin.payment-account.prepare-opening', $account) }}" class="shrink-0">
            @csrf
            <button type="submit" class="bg-amber-600 hover:bg-amber-500 text-white px-3 py-1.5 rounded-lg">{{ __('Prepare the opening entry') }}</button>
        </form>
        @endif
        @endcan
    </div>
    @endif
    @include('admin.payment-account._form', ['action' => route('admin.payment-account.update', $account), 'method' => 'PUT'])
</div>
@endsection
