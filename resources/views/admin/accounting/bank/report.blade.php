<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('Bank reconciliation') }} {{ $rec->account?->account_code }} {{ format_date($rec->statement_date) }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1f2937; }
        h1 { font-size: 14px; margin: 6px 0 2px; }
        h2 { font-size: 10.5px; margin: 14px 0 4px; color: #1f3a5f; }
        .muted { color: #64748b; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 3px 4px; text-align: left; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        thead th { background: #f1f5f9; font-size: 7.5px; text-transform: uppercase; color: #475569; }
        .num { text-align: right; white-space: nowrap; }
        .position td { border-bottom: 1px solid #e2e8f0; }
        .position .total td { font-weight: bold; border-top: 1px solid #94a3b8; }
        .sign { margin-top: 30px; width: 100%; }
        .sign td { width: 50%; text-align: center; font-size: 8.5px; color: #64748b; padding-top: 24px; border: 0; border-top: 1px solid #cbd5e1; }
        .foot { margin-top: 14px; font-size: 7px; color: #94a3b8; text-align: center; }
    </style>
</head>
<body>
@include('admin.documents._letterhead', ['school' => $school])

<h1>{{ __('Bank reconciliation') }}</h1>
<p class="muted">
    {{ $rec->account?->account_code }} {{ $rec->account?->account_name }}
    · {{ __('Statement of :date', ['date' => format_date($rec->statement_date)]) }}
    @if($rec->statement_reference) · {{ __('Reference') }}: {{ $rec->statement_reference }} @endif
</p>

<h2>{{ __('Position at the statement date') }}</h2>
<table class="position" style="width: 60%;">
    <tr><td>{{ __('Statement opening balance') }}</td><td class="num">{{ format_amount($rec->statement_opening_balance) }}</td></tr>
    <tr><td>{{ __('Statement closing balance') }}</td><td class="num">{{ format_amount($position['statement']) }}</td></tr>
    <tr><td>{{ __('Add deposits in transit') }}</td><td class="num">{{ format_amount($position['in_transit']) }}</td></tr>
    <tr><td>{{ __('Less outstanding payments') }}</td><td class="num">{{ format_amount($position['outstanding']) }}</td></tr>
    <tr class="total"><td>{{ __('Adjusted bank balance') }}</td><td class="num">{{ format_amount($position['adjusted']) }}</td></tr>
    <tr><td>{{ __('Balance in the books') }}</td><td class="num">{{ format_amount($position['book']) }}</td></tr>
    <tr class="total"><td>{{ __('Difference') }}</td><td class="num">{{ format_amount($position['difference']) }}</td></tr>
</table>

@foreach([
    ['title' => __('Deposits in transit'), 'rows' => $rec->items->filter(fn ($i) => ! $i->is_cleared && (float) $i->amount > 0)],
    ['title' => __('Outstanding payments'), 'rows' => $rec->items->filter(fn ($i) => ! $i->is_cleared && (float) $i->amount < 0)],
    ['title' => __('Posted from this reconciliation'), 'rows' => $rec->items->filter(fn ($i) => $i->is_adjustment)],
    ['title' => __('Lines on the statement'), 'rows' => $rec->items->filter(fn ($i) => $i->is_cleared && ! $i->is_adjustment)],
] as $section)
    <h2>{{ $section['title'] }} <span class="muted">({{ $section['rows']->count() }})</span></h2>
    <table>
        <thead>
            <tr>
                <th style="width: 60px;">{{ __('Date') }}</th>
                <th style="width: 80px;">{{ __('Entry') }}</th>
                <th>{{ __('Description') }}</th>
                <th class="num" style="width: 80px;">{{ __('Money in') }}</th>
                <th class="num" style="width: 80px;">{{ __('Money out') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($section['rows'] as $item)
                <tr>
                    <td>{{ format_date($item->entry_date) }}</td>
                    <td>{{ $item->line?->journalEntry?->entry_number ?? '—' }}</td>
                    <td>{{ $item->description }}</td>
                    <td class="num">{{ (float) $item->amount > 0 ? format_amount($item->amount) : '' }}</td>
                    <td class="num">{{ (float) $item->amount < 0 ? format_amount(-(float) $item->amount) : '' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">{{ __('None.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endforeach

@if($rec->notes)
    <h2>{{ __('Notes') }}</h2>
    <p>{{ $rec->notes }}</p>
@endif

<p class="muted" style="margin-top: 12px;">
    {{ __('Prepared by :name.', ['name' => $rec->createdBy?->full_name ?? '—']) }}
    {{ __('Completed by :name on :date.', ['name' => $rec->completedBy?->full_name ?? '—', 'date' => format_date($rec->completed_at, true)]) }}
</p>

<table class="sign"><tr><td>{{ __('Accountant') }}</td><td>{{ __('Principal') }}</td></tr></table>
<p class="foot">{{ __('Printed :when', ['when' => format_date(now(), true)]) }}</p>
</body>
</html>
