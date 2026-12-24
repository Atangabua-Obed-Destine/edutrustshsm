{{-- A bill's state as a small label: draft, unpaid, part paid, paid, void; overdue when past due. --}}
@php
    $labels = ['draft' => __('Draft'), 'unpaid' => __('Unpaid'), 'part_paid' => __('Part paid'), 'paid' => __('Paid'), 'void' => __('Void')];
    $styles = [
        'draft' => 'bg-gray-100 text-gray-700 border-gray-200',
        'unpaid' => 'bg-blue-50 text-blue-800 border-blue-200',
        'part_paid' => 'bg-amber-50 text-amber-800 border-amber-200',
        'paid' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
        'void' => 'bg-red-50 text-red-700 border-red-200',
    ];
@endphp
<span class="inline-block rounded border px-1.5 py-0.5 text-xs font-medium {{ $styles[$state] ?? $styles['draft'] }}">{{ $labels[$state] ?? $state }}</span>
@if(! empty($overdue))
    <span class="inline-block rounded border border-red-200 bg-red-50 px-1.5 py-0.5 text-xs font-medium text-red-700">{{ __('Overdue') }}</span>
@endif
