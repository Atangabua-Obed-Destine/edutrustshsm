@extends('layouts.admin')
@section('title', __('GCE follow-up'))

@section('content')
<div class="max-w-6xl mx-auto space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">{{ __('GCE follow-up') }}</h1>
            <p class="text-sm text-gray-500 mt-1">{{ __('What is still to do in each series: fees not paid, entries not sent, papers missing, certificates not collected, money still to pay to the Board.') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @can('gce-money.manage')
            <a href="{{ route('admin.gce.payments.carried-over') }}" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-4 py-2">{{ __('Amounts carried over') }}</a>
            @endcan
        </div>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        @forelse($series as $row)
        @php($s = $row['session'])
        <div class="bg-white rounded-xl border border-gray-100 p-5 space-y-3">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <a href="{{ route('admin.gce.candidates.index', $s) }}" class="text-base font-semibold text-gray-800 hover:text-indigo-600">{{ $s->name }}</a>
                    <p class="text-xs text-gray-500">{{ $s->level_label }} · {{ __(ucfirst($s->status)) }}
                        @if($s->closes_on) · {{ __('closes :date', ['date' => format_date($s->closes_on)]) }} @endif</p>
                </div>
                @if(($days = $s->closingSoon()) !== null)
                    <span class="text-xs font-semibold text-amber-700 bg-amber-50 rounded-full px-2 py-0.5">{{ trans_choice('{0} closes today|{1} closes tomorrow|[2,*] closes in :count days', $days, ['count' => $days]) }}</span>
                @endif
            </div>
            <ul class="text-sm space-y-1">
                <li><a class="hover:underline {{ $row['unpaid'] ? 'text-amber-700' : 'text-gray-400' }}" href="{{ route('admin.gce.candidates.index', [$s, 'show' => 'unpaid']) }}">{{ trans_choice('{0} Everyone has paid|{1} One entry not fully paid|[2,*] :count entries not fully paid', $row['unpaid'], ['count' => $row['unpaid']]) }}</a></li>
                <li><a class="hover:underline {{ $row['unsent'] ? 'text-amber-700' : 'text-gray-400' }}" href="{{ route('admin.gce.candidates.index', [$s, 'show' => 'unsent']) }}">{{ trans_choice('{0} Every entry sent to the Board|{1} One entry not sent to the Board|[2,*] :count entries not sent to the Board', $row['unsent'], ['count' => $row['unsent']]) }}</a></li>
                @if($row['documents'])
                <li><a class="hover:underline text-amber-700" href="{{ route('admin.gce.candidates.index', [$s, 'show' => 'documents']) }}">{{ trans_choice('{1} One outside candidate with papers missing|[2,*] :count outside candidates with papers missing', $row['documents'], ['count' => $row['documents']]) }}</a></li>
                @endif
                @if($row['owingConfirmed'])
                <li><a class="hover:underline text-red-700" href="{{ route('admin.gce.candidates.index', [$s, 'status' => 'confirmed', 'show' => 'unpaid']) }}">{{ trans_choice('{1} One confirmed entry still owes money|[2,*] :count confirmed entries still owe money', $row['owingConfirmed'], ['count' => $row['owingConfirmed']]) }}</a></li>
                @endif
                @if($row['uncollected'])
                <li class="text-amber-700">{{ trans_choice('{1} One certificate not collected|[2,*] :count certificates not collected', $row['uncollected'], ['count' => $row['uncollected']]) }}</li>
                @endif
                @canany(['gce-money.collect', 'gce-money.manage'])
                <li><a class="hover:underline {{ $row['held'] > 0 ? 'text-amber-700' : 'text-gray-400' }}" href="{{ route('admin.gce.board.index', $s) }}">{{ __('Board money still held: :amount', ['amount' => format_amount($row['held'])]) }}</a></li>
                @endcanany
            </ul>
        </div>
        @empty
        <div class="bg-white rounded-xl border border-gray-100 p-10 text-center text-sm text-gray-400 md:col-span-2">{{ __('No series is open.') }}</div>
        @endforelse
    </div>
</div>
@endsection
