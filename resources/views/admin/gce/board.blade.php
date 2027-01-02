@extends('layouts.admin')
@section('title', __('Board money'))

@section('content')
<div class="max-w-5xl mx-auto space-y-6">

    <div>
        <a href="{{ route('admin.gce.candidates.index', $session) }}" class="text-xs text-gray-400 hover:text-gray-600">&larr; {{ $session->name }}</a>
        <h1 class="text-2xl font-bold text-gray-800 mt-1">{{ __('Board money') }}</h1>
        <p class="text-sm text-gray-500 mt-1">{{ __('The Board\'s part of each payment is held for the Board, not the school\'s income, until it is paid over.') }}</p>
    </div>

    @include('admin.gce._flash')

    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        @foreach([[__('Taken'), $taken, 'text-gray-900'], [__('Given back'), $givenBack, 'text-gray-900'], [__('Paid over'), $paidOver->whereNull('reversed_at')->sum('amount'), 'text-gray-900'], [__('Still held'), $held, $held > 0 ? 'text-amber-600' : 'text-emerald-600']] as [$label, $value, $tone])
        <div class="bg-white rounded-xl border border-gray-100 p-5">
            <p class="text-xs font-medium text-gray-400 uppercase tracking-wide">{{ $label }}</p>
            <p class="text-2xl font-bold {{ $tone }} mt-1 tabular-nums">{{ format_amount($value) }}</p>
        </div>
        @endforeach
    </div>
    @if($toMove->isNotEmpty())
    <div class="bg-indigo-50 border border-indigo-200 rounded-xl p-4 text-sm text-indigo-800 space-y-1" data-gce-to-move>
        <p class="font-medium">{{ __('Board money no longer owed to the Board, to move to the service charge') }}</p>
        <ul class="list-disc list-inside text-xs">
            @foreach($toMove as $row)
            <li><a href="{{ route('admin.gce.candidates.edit', $row['candidate']) }}" class="underline">{{ $row['candidate']->candidate_number }} {{ $row['candidate']->person_name }}</a>: {{ format_amount($row['amount']) }}</li>
            @endforeach
        </ul>
    </div>
    @endif
    @if($carried > 0)
    <p class="text-xs text-amber-700">{{ __(':amount typed as paid before payments were recorded one by one is not counted: it was never posted.', ['amount' => format_amount($carried)]) }}
        @can('gce-money.manage') <a href="{{ route('admin.gce.payments.carried-over') }}" class="underline">{{ __('See the list') }}</a>@endcan</p>
    @endif

    @can('gce-money.manage')
    @if($held > 0)
    <form method="POST" action="{{ route('admin.gce.board.store', $session) }}" class="bg-white rounded-xl border border-gray-100 p-6 space-y-3 max-w-xl"
          data-review="{{ __('I have checked the payment to the Board.') }}">
        @csrf
        <h2 class="text-sm font-semibold text-gray-700">{{ __('Pay the Board\'s money over') }}</h2>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Paid to') }}</label>
            <input type="text" name="payee" required maxlength="150" value="{{ old('payee', $payee) }}" class="border w-full rounded-lg border-gray-200 text-sm">
        </div>
        @include('admin.gce._money-fields', ['amount' => $held])
        <input type="text" name="note" maxlength="500" value="{{ old('note') }}" placeholder="{{ __('Note (optional)') }}" class="border w-full rounded-lg border-gray-200 text-sm">
        <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg px-5 py-2">{{ __('Pay over') }}</button>
    </form>
    @endif
    @endcan

    <div class="bg-white rounded-xl border border-gray-100 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Number') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Date') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Paid to') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-50">
                @forelse($paidOver as $row)
                <tr class="{{ $row->isReversed() ? 'text-gray-400' : '' }}">
                    <td class="px-4 py-2 font-mono text-xs {{ $row->isReversed() ? 'line-through' : '' }}">{{ $row->number }}</td>
                    <td class="px-4 py-2">{{ format_date($row->payment_date) }}</td>
                    <td class="px-4 py-2">{{ $row->payee }}@if($row->reference) <span class="text-xs text-gray-400">· {{ $row->reference }}</span>@endif</td>
                    <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($row->amount) }}</td>
                    <td class="px-4 py-2 text-right">
                        @if($row->isReversed())
                            <span class="text-xs">{{ __('Reversed') }}: {{ $row->reversal_reason }}</span>
                        @else
                            @can('gce-money.manage')
                            <form method="POST" action="{{ route('admin.gce.board.reverse', $row) }}" class="flex gap-1 justify-end"
                                  data-review="{{ __('I have checked the entry that reverses this.') }}">
                                @csrf
                                <input type="text" name="reason" required maxlength="500" placeholder="{{ __('Reason') }}" class="border w-32 rounded-lg border-gray-200 text-xs">
                                <button type="submit" class="text-xs text-red-600 hover:text-red-700">{{ __('Reverse') }}</button>
                            </form>
                            @endcan
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="5" class="px-4 py-6 text-center text-sm text-gray-400">{{ __('Nothing paid over yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
