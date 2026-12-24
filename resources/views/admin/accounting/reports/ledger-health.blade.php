@extends('layouts.admin')

@section('title', __('Ledger Health'))
@section('breadcrumb', __('Accounting > Reports > Ledger Health'))

@section('content')
<div class="space-y-4 max-w-5xl">
    <div>
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Ledger Health') }}</h3>
        <p class="text-sm text-gray-500 mt-1">{{ __('Checks that every record that moved money is posted once, for the right amount, in the right year, and that every entry is sound. This page only reads; it changes nothing.') }}</p>
    </div>

    @foreach($checks as $check)
        <div class="bg-white rounded-xl shadow-sm border {{ $check['count'] === 0 ? 'border-gray-200' : ($check['severity'] === 'stop' ? 'border-red-300' : ($check['severity'] === 'warn' ? 'border-amber-300' : 'border-blue-200')) }}">
            <div class="flex items-center justify-between px-5 py-3">
                <p class="text-sm font-medium text-gray-800">
                    @if($check['count'] === 0)
                        <span class="text-green-600">✓</span>
                    @elseif($check['severity'] === 'stop')
                        <span class="text-red-600">✗</span>
                    @else
                        <span class="text-amber-600">!</span>
                    @endif
                    {{ $check['label'] }}
                </p>
                <span class="text-xs {{ $check['count'] === 0 ? 'text-gray-400' : 'font-semibold text-gray-700' }}">
                    {{ $check['count'] === 0 ? __('OK') : trans_choice(':count found|:count found', $check['count'], ['count' => $check['count']]) }}
                </span>
            </div>

            @if($check['count'] > 0)
                <div class="border-t border-gray-100 px-5 py-3 space-y-2">
                    <p class="text-sm text-gray-600">{{ $check['advice'] }}</p>
                    @if($check['key'] === 'unposted_sources')
                        <a href="{{ route('admin.account-mappings.unmapped') }}" class="text-sm text-blue-600 hover:underline">{{ __('Open the Unmapped screen →') }}</a>
                    @endif
                    <table class="w-full text-sm">
                        @foreach($check['rows'] as $row)
                            <tr class="border-t border-gray-50">
                                <td class="py-1 pr-3 font-mono text-gray-700 whitespace-nowrap">
                                    @if($row->id)
                                        <a href="{{ route('admin.journal-entries.show', $row->id) }}" class="text-blue-600 hover:underline">{{ $row->entry_number }}</a>
                                    @else
                                        {{ $row->entry_number }}
                                    @endif
                                </td>
                                <td class="py-1 pr-3 text-gray-500 whitespace-nowrap">{{ $row->entry_date ? \Illuminate\Support\Carbon::parse($row->entry_date)->format('d/m/Y') : '' }}</td>
                                <td class="py-1 text-gray-700">{{ $row->detail }}</td>
                            </tr>
                        @endforeach
                    </table>
                    @if($check['count'] > $check['rows']->count())
                        <p class="text-xs text-gray-400">{{ __('Showing the first :n.', ['n' => $check['rows']->count()]) }}</p>
                    @endif
                </div>
            @endif
        </div>
    @endforeach
</div>
@endsection
