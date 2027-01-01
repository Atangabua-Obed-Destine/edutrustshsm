@extends('layouts.admin')
@section('title', __('GCE amounts carried over'))

@section('content')
<div class="max-w-5xl mx-auto space-y-6">
    <div>
        <h1 class="text-2xl font-bold text-gray-800">{{ __('GCE amounts carried over') }}</h1>
        <p class="text-sm text-gray-500 mt-1">{{ __('Before payments were recorded one by one, "paid" was a figure typed on the entry. Those figures are kept here and were never posted: the money may already be in the books as other income. Check each one, correct the books by hand if needed, and mark it settled.') }}</p>
    </div>

    @include('admin.gce._flash')

    <div class="bg-white rounded-xl border border-gray-100 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Series') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Candidate') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Status') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-50">
                @forelse($payments as $payment)
                <tr>
                    <td class="px-4 py-2">{{ $payment->candidate?->registrationSession?->name }}</td>
                    <td class="px-4 py-2"><a href="{{ route('admin.gce.candidates.edit', $payment->candidate) }}" class="text-indigo-600 hover:underline">{{ $payment->candidate?->person_name }}</a> <span class="text-xs text-gray-400">{{ $payment->candidate?->candidate_number }}</span></td>
                    <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($payment->amount) }}</td>
                    <td class="px-4 py-2 text-xs">
                        @if($payment->isReversed()) {{ __('Reversed') }}
                        @elseif($payment->settled_at) <span class="text-emerald-600">{{ __('Settled on :date', ['date' => format_date($payment->settled_at)]) }}</span>
                        @else <span class="text-amber-600">{{ __('To check') }}</span> @endif
                    </td>
                    <td class="px-4 py-2 text-right">
                        @if(! $payment->settled_at && ! $payment->isReversed())
                        <form method="POST" action="{{ route('admin.gce.payments.settle', $payment) }}" data-ask="{{ __('Mark this amount as settled in the books?') }}">
                            @csrf
                            <button type="submit" class="text-xs font-medium text-indigo-600 hover:text-indigo-700">{{ __('Mark settled') }}</button>
                        </form>
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="5" class="px-4 py-6 text-center text-sm text-gray-400">{{ __('Nothing was carried over.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
