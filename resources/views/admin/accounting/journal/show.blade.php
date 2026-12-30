@extends('layouts.admin')

@section('title', __('Journal Entry'))
@section('breadcrumb', __('Accounting > Journal Entries > :n', ['n' => $entry->entry_number]))

@section('content')
<div class="space-y-4 max-w-4xl">
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <div class="flex items-center gap-3">
                    <h3 class="text-lg font-semibold text-gray-800 font-mono">{{ $entry->entry_number }}</h3>
                    @if($entry->is_posted)<span class="inline-flex px-2.5 py-0.5 rounded-full text-xs bg-green-100 text-green-800">{{ __('Posted') }}</span>
                    @else<span class="inline-flex px-2.5 py-0.5 rounded-full text-xs bg-gray-100 text-gray-600">{{ __('Draft') }}</span>@endif
                    @if($entry->is_system_generated)<span class="inline-flex px-2.5 py-0.5 rounded-full text-xs bg-blue-50 text-blue-600">{{ __('Auto-generated') }}</span>@endif
                    @if($entry->is_reversed)<span class="inline-flex px-2.5 py-0.5 rounded-full text-xs bg-slate-200 text-slate-700">{{ __('Reversed') }}</span>@endif
                </div>
                <p class="text-sm text-gray-500 mt-1">{{ $entry->entry_date->format('d/m/Y') }} · {{ say_code($entry->journal_type) }} · {{ $entry->description }}</p>
                @if($entry->reversedEntry)<p class="text-xs text-gray-500 mt-1">{{ __('Reverses') }} <a href="{{ route('admin.journal-entries.show', $entry->reversedEntry) }}" class="font-mono text-slate-700 hover:underline">{{ $entry->reversedEntry->entry_number }}</a></p>@endif
            </div>
            <div class="flex flex-wrap gap-2">
                @can('journal-entry.create')
                @unless($entry->is_system_generated)
                <a href="{{ route('admin.journal-entries.create', ['copy' => $entry->id]) }}" class="border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 px-3 py-1.5 rounded-lg text-sm">{{ __('Duplicate') }}</a>
                @if(! $entry->is_posted)
                <a href="{{ route('admin.journal-entries.edit', $entry) }}" class="border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 px-3 py-1.5 rounded-lg text-sm">{{ __('Edit') }}</a>
                @endif
                @endunless
                @endcan
                @if($entry->is_posted && $entry->is_system_generated)
                    <span class="text-xs text-gray-500 max-w-xs text-right">{{ __('Written by the system. To correct it, change or reverse the record it came from.') }}</span>
                @elseif($entry->is_posted)
                    @can('journal-entry.unpost')
                    <form method="POST" action="{{ route('admin.journal-entries.unpost', $entry) }}"
                          data-review="{{ __('I want this entry taken out of the ledger.') }}"
                          data-review-label="{{ __('Yes, un-post it') }}" data-review-tone="danger">@csrf<button class="bg-amber-500 hover:bg-amber-600 text-white px-3 py-1.5 rounded-lg text-sm">{{ __('Un-post') }}</button></form>
                    @endcan
                    @if(! $entry->is_reversed && ! $entry->reversed_entry_id)
                        @can('journal-entry.reverse')
                        <button type="button" onclick="document.getElementById('reverse-panel').classList.toggle('hidden')" class="border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 px-3 py-1.5 rounded-lg text-sm">{{ __('Reverse') }}</button>
                        @endcan
                    @endif
                @else
                    @can('journal-entry.post')
                    <form method="POST" action="{{ route('admin.journal-entries.post', $entry) }}"
                          data-review="{{ __('I have checked every line of this entry.') }}"
                          data-review-label="{{ __('Yes, post it') }}">@csrf<button class="bg-green-600 hover:bg-green-700 text-white px-3 py-1.5 rounded-lg text-sm">{{ __('Post') }}</button></form>
                    @else
                    <span class="text-xs text-gray-500 max-w-xs text-right">{{ __('A draft: an administrator checks it and posts it.') }}</span>
                    @endcan
                    @can('journal-entry.delete')
                    @unless($entry->is_system_generated)
                    @php $__confirm3 = ['title' => __('Delete this entry?'), 'warning' => __('The draft entry and its lines are deleted.'), 'rows' => [[__('Entry'), $entry->entry_number]], 'tick' => __('I want this entry deleted.'), 'confirm' => __('Yes, delete it')]; @endphp
                    <form method="POST" action="{{ route('admin.journal-entries.destroy', $entry) }}" data-confirm='@json($__confirm3)'>@csrf @method('DELETE')<button class="bg-red-500 hover:bg-red-600 text-white px-3 py-1.5 rounded-lg text-sm">{{ __('Delete') }}</button></form>
                    @endunless
                    @endcan
                @endif
            </div>
        </div>
    </div>

    @if($entry->is_posted && ! $entry->is_system_generated && ! $entry->is_reversed && ! $entry->reversed_entry_id)
    @can('journal-entry.reverse')
    <div id="reverse-panel" class="hidden bg-white rounded-xl shadow-sm border border-gray-200 p-5">
        <h4 class="text-sm font-semibold text-gray-800">{{ __('Reverse this entry') }}</h4>
        <p class="text-sm text-gray-500 mt-1">{{ __('Posts the mirror image of this entry on the date you choose, for example the first day of next month for an accrual. The original stays in the books, marked as reversed.') }}</p>
        <form id="reverse-form" method="POST" action="{{ route('admin.journal-entries.reverse', $entry) }}" class="mt-3 grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
            @csrf
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Reversal date') }}</label>
                <input type="date" name="date" required min="{{ $entry->entry_date->toDateString() }}" value="{{ old('date', $entry->entry_date->copy()->addMonthNoOverflow()->startOfMonth()->toDateString()) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
            </div>
            <div class="md:col-span-2">
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Reason') }}</label>
                <input type="text" name="reason" maxlength="200" value="{{ old('reason') }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
            </div>
            <button type="button" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium"
                data-review-url="{{ route('admin.journal-entries.preview-reverse', $entry) }}"
                data-review-form="reverse-form"
                data-confirm-form="reverse-form"
                data-confirm-label="{{ __('Post the reversal') }}"
                data-confirm-tone="danger">{{ __('Review the reversal') }}</button>
        </form>
    </div>
    @include('admin.accounting.partials.review-dialog')
    @endcan
    @endif

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <table class="w-full">
            <thead class="bg-gray-50 border-b border-gray-200">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Account') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Description') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Debit') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Credit') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @foreach($entry->lines as $line)
                <tr>
                    <td class="px-4 py-2.5 text-sm text-gray-800"><span class="font-mono">{{ $line->account->account_code }}</span> {{ $line->account->account_name }}</td>
                    <td class="px-4 py-2.5 text-sm text-gray-600">{{ $line->description }}</td>
                    <td class="px-4 py-2.5 text-sm text-right">{{ $line->debit > 0 ? format_amount($line->debit) : '' }}</td>
                    <td class="px-4 py-2.5 text-sm text-right">{{ $line->credit > 0 ? format_amount($line->credit) : '' }}</td>
                </tr>
                @endforeach
            </tbody>
            <tfoot class="bg-gray-50 border-t border-gray-200">
                <tr>
                    <td colspan="2" class="px-4 py-3 text-sm font-semibold text-right">{{ __('Totals') }}</td>
                    <td class="px-4 py-3 text-sm text-right font-bold">{{ format_amount($entry->total_debit) }}</td>
                    <td class="px-4 py-3 text-sm text-right font-bold">{{ format_amount($entry->total_credit) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
@endsection
