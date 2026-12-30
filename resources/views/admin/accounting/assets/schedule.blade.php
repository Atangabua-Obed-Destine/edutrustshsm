@extends('layouts.admin')

@section('title', __('Depreciation Schedule'))
@section('breadcrumb', __('Accounting > Fixed Assets > Schedule'))

@section('content')
@php
    $currency = \App\Models\SchoolSetting::current()?->money_name ?? 'FCFA';
@endphp

<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ $asset->name }}</h3>
            <p class="mt-1 text-sm text-gray-500">
                {{ $asset->code }} · {{ $asset->category?->name }} ·
                {{ $asset->method === 'declining' ? __('Declining balance') : __('Straight line') }}
            </p>
        </div>
        <div class="flex items-center gap-3">
            @if(! $asset->isDisposed())
            @can('fixed-asset.edit')
            <a href="{{ route('admin.fixed-assets.edit', $asset) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Edit') }}</a>
            @endcan
            @endif
            @can('fixed-asset.delete')
            @if(! $asset->isDisposed() && ! $asset->schedules->contains('is_posted', true))
            <form method="POST" action="{{ route('admin.fixed-assets.destroy', $asset) }}" data-ask="{{ __('Delete this asset? It has nothing in the ledger yet.') }}">
                @csrf @method('DELETE')
                <button type="submit" class="border border-red-200 text-red-600 hover:bg-red-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Delete') }}</button>
            </form>
            @endif
            @endcan
            <a href="{{ route('admin.fixed-assets.index') }}" class="text-sm text-blue-600 hover:underline">
                {{ __('Back to Fixed Assets') }}
            </a>
        </div>
    </div>

    @if($errors->any())
    <div class="bg-red-50 border border-red-200 rounded-lg p-4">
        <ul class="text-sm text-red-800 space-y-1">
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    </div>
    @endif

    <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <p class="text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('Cost') }}</p>
            <p class="text-xl font-bold text-gray-900 mt-1">{{ format_amount((float) $asset->cost) }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <p class="text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('Salvage Value') }}</p>
            <p class="text-xl font-bold text-gray-900 mt-1">{{ format_amount((float) $asset->salvage_value) }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <p class="text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('Depreciated') }}</p>
            <p class="text-xl font-bold text-gray-900 mt-1">{{ format_amount($asset->accumulatedDepreciation()) }}</p>
            <p class="text-xs text-gray-400 mt-1">{{ $asset->schedules->contains('before_books', true) ? __('posted, and charged before these books') : __('posted only') }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <p class="text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('Book Value') }}</p>
            <p class="text-xl font-bold text-gray-900 mt-1">{{ format_amount($asset->bookValue()) }}</p>
            <p class="text-xs text-gray-400 mt-1">{{ $currency }}</p>
        </div>
    </div>

    @if(! $assetEntry || ! $assetEntry->is_posted)
    <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 text-sm text-amber-800 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            {{ __('Registering an asset does not put its cost in the books.') }}
            {{ $asset->boughtBeforeBooks()
                ? __('It was bought before these books began, so it needs an opening entry: the asset at cost, what was charged before, and the rest to opening capital.')
                : __('It needs an entry: the asset at cost, against what is owed for it or the money paid.') }}
            @unless($asset->boughtBeforeBooks())
            <span class="block mt-1">{{ __('The draft credits suppliers of fixed assets (481, else 401). If the asset was already entered as a supplier bill or an expense, its cost is in the books already: delete the draft instead of posting it.') }}</span>
            @endunless
            @if($assetEntry)
            <span class="block mt-1">{{ __('A draft is ready: :n. Check it and post it.', ['n' => $assetEntry->entry_number]) }}</span>
            @endif
        </div>
        @can('fixed-asset.depreciate')
        @if($assetEntry)
        <a href="{{ route('admin.journal-entries.show', $assetEntry) }}" class="shrink-0 text-center px-3 py-1.5 bg-amber-600 text-white rounded-lg text-sm font-medium hover:bg-amber-500">{{ __('Open the draft') }}</a>
        @else
        <form method="POST" action="{{ route('admin.fixed-assets.prepare-entry', $asset) }}" class="shrink-0">
            @csrf
            <button type="submit" class="px-3 py-1.5 bg-amber-600 text-white rounded-lg text-sm font-medium hover:bg-amber-500">{{ __('Prepare the entry') }}</button>
        </form>
        @endif
        @endcan
    </div>
    @endif

    @if(! $asset->isDisposed() && $asset->schedules->where('is_posted', true)->count() > 1)
    @can('fixed-asset.depreciate')
    <form method="POST" action="{{ route('admin.fixed-assets.reverse-all', $asset) }}" class="flex flex-wrap items-center justify-end gap-2"
          data-review="{{ __('I have checked the depreciation to be reversed.') }}">
        @csrf
        <input type="text" name="reason" required minlength="5" maxlength="200" placeholder="{{ __('Why reverse it?') }}"
               class="w-64 px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
        <button type="submit" class="border border-red-200 text-red-600 hover:bg-red-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Reverse all posted periods') }}</button>
    </form>
    @endcan
    @endif

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wider">
                <tr>
                    <th class="px-6 py-3 text-left">{{ __('Period') }}</th>
                    <th class="px-6 py-3 text-left">{{ __('Date') }}</th>
                    <th class="px-6 py-3 text-right">{{ __('Charge') }}</th>
                    <th class="px-6 py-3 text-right">{{ __('Accumulated') }}</th>
                    <th class="px-6 py-3 text-right">{{ __('Book Value') }}</th>
                    <th class="px-6 py-3 text-center">{{ __('Status') }}</th>
                    <th class="px-6 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($asset->schedules as $row)
                <tr class="hover:bg-gray-50 {{ $row->is_posted || $row->before_books ? '' : 'bg-amber-50/40' }}">
                    <td class="px-6 py-3 text-gray-600">{{ $row->period_number }}</td>
                    <td class="px-6 py-3 text-gray-600">{{ $row->before_books && $asset->depreciation_before !== null ? __('Up to :date', ['date' => $row->period_date?->format('d/m/Y')]) : $row->period_date?->format('m/Y') }}</td>
                    <td class="px-6 py-3 text-right text-gray-900">{{ format_amount((float) $row->amount) }}</td>
                    <td class="px-6 py-3 text-right text-gray-600">{{ format_amount((float) $row->accumulated) }}</td>
                    <td class="px-6 py-3 text-right text-gray-600">{{ format_amount((float) $row->book_value) }}</td>
                    <td class="px-6 py-3 text-center">
                        @if($row->before_books)
                        <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-semibold bg-blue-100 text-blue-700">
                            {{ __('Before these books') }}
                        </span>
                        @elseif($row->is_posted)
                        <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-semibold bg-emerald-100 text-emerald-700">
                            {{ __('Posted') }}
                        </span>
                        @if($row->journalEntry)
                        <span class="text-gray-400 text-xs block">{{ $row->journalEntry->entry_number }}</span>
                        @endif
                        @else
                        <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-semibold bg-slate-100 text-slate-600">
                            {{ __('Pending') }}
                        </span>
                        @endif
                    </td>
                    <td class="px-6 py-3 text-right">
                        @if($row->before_books)
                        @elseif(! $row->is_posted && ! $asset->isDisposed())
                        @can('fixed-asset.depreciate')
                        <form method="POST" action="{{ route('admin.depreciation.post', $row) }}" class="inline"
                              data-review="{{ __('I have checked the depreciation to be posted.') }}">
                            @csrf
                            <button type="submit" class="text-blue-600 hover:underline">{{ __('Post') }}</button>
                        </form>
                        @endcan
                        @elseif($row->is_posted && ! $asset->isDisposed() && \Illuminate\Support\Facades\Route::has('admin.depreciation.reverse'))
                        @can('fixed-asset.depreciate')
                        <form method="POST" action="{{ route('admin.depreciation.reverse', $row) }}" class="inline-flex items-center gap-1"
                              data-review="{{ __('I have checked the depreciation to be reversed.') }}">
                            @csrf
                            <input type="text" name="reason" required minlength="5" maxlength="200" placeholder="{{ __('Why reverse it?') }}"
                                   class="w-36 px-2 py-1 border border-gray-300 rounded text-xs">
                            <button type="submit" class="text-red-600 hover:underline text-xs">{{ __('Reverse') }}</button>
                        </form>
                        @endcan
                        @endif
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="7" class="px-6 py-12 text-center text-gray-500">{{ __('No schedule generated yet.') }}</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if(! $asset->isDisposed())
    @can('fixed-asset.dispose')
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <h3 class="text-sm font-semibold text-gray-700 mb-2">{{ __('Dispose of this asset') }}</h3>
        <p class="text-sm text-gray-500 mb-4">
            {{ __('Proceeds above book value are a gain, below it a loss. Unposted periods are voided.') }}
            {{ __('Money received goes into the cash box or bank chosen, in its book and in the ledger.') }}
        </p>
        @if((! $assetEntry || ! $assetEntry->is_posted) && $asset->depreciationBeforeBooks() > 0)
        <p class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mb-4">
            {{ __('This asset\'s entry was not posted from this page. The disposal takes :amount of depreciation charged before these books out of :account: check that the ledger holds it (an opening entry typed by hand may carry the cost only).', [
                'amount' => format_amount($asset->depreciationBeforeBooks(), true),
                'account' => trim(($asset->category?->accumulatedAccount?->account_code ?? '').' '.($asset->category?->accumulatedAccount?->account_name ?? '')),
            ]) }}
        </p>
        @endif
        <form method="POST" action="{{ route('admin.fixed-assets.dispose', $asset) }}"
              data-review="{{ __('I have checked the disposal entry to be posted.') }}">
            @csrf
            <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Disposal Date') }}</label>
                    <input type="date" name="disposal_date" required value="{{ old('disposal_date', today()->toDateString()) }}" class="w-full rounded-lg border border-gray-300 text-sm px-3 py-2">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Proceeds') }}</label>
                    <input type="number" step="0.01" name="disposal_amount" min="0" required value="{{ old('disposal_amount') }}"
                           class="w-full rounded-lg border border-gray-300 text-sm px-3 py-2">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Paid Into') }}</label>
                    <select name="payment_account_id" style="appearance:auto;-webkit-appearance:menulist;" class="w-full rounded-lg border border-gray-300 text-sm px-3 py-2">
                        <option value="">{{ __('Nothing received') }}</option>
                        @foreach($accounts as $account)
                        <option value="{{ $account->id }}" @selected((string) old('payment_account_id') === (string) $account->id)>{{ $account->title }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Note') }}</label>
                    <input type="text" name="disposal_note" maxlength="255" value="{{ old('disposal_note') }}" class="w-full rounded-lg border border-gray-300 text-sm px-3 py-2">
                </div>
            </div>
            <button type="submit" class="mt-4 px-4 py-2.5 bg-red-600 text-white rounded-lg text-sm font-medium hover:bg-red-500">
                {{ __('Dispose') }}
            </button>
        </form>
    </div>
    @endcan
    @else
    <div class="bg-slate-50 border border-slate-200 rounded-xl p-6 text-sm text-slate-700">
        {{ __('Disposed on :date for :amount.', [
            'date' => $asset->disposal_date?->format('d/m/Y'),
            'amount' => format_amount((float) $asset->disposal_amount).' '.$currency,
        ]) }}
        @if($asset->disposal_note)<span class="block mt-1 text-slate-500">{{ $asset->disposal_note }}</span>@endif
    </div>
    @endif
</div>
@endsection
