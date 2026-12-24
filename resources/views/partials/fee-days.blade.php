{{-- What is left to pay on a fee and by when; $first shows the next part only. --}}
@foreach(array_slice($fee->unpaidParts(), 0, ($first ?? false) ? 1 : null) as $part)
@if($part['due'])
<span style="display: block; font-size: 0.72rem; font-weight: 500; color: {{ $part['due']->lt(today()) ? '#dc2626' : '#64748b' }};">{{ __(':amount by :day', ['amount' => format_amount($part['amount']), 'day' => $part['due']->format('d/m/Y')]) }}@if($part['due']->lt(today())) · {{ __('late') }}@endif</span>
@endif
@endforeach
