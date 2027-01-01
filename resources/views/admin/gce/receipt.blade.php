<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $payment->kind === 'refund' ? __('GCE refund') : __('GCE receipt') }} {{ $payment->receipt_number }}</title>
    <style>
        @page { size: A5 landscape; margin: 10mm; }
        body { font-family: Arial, sans-serif; font-size: 13px; color: #1f2937; margin: 0 auto; max-width: 720px; padding: 12px; }
        h1 { font-size: 17px; margin: 10px 0; }
        table.facts { width: 100%; border-collapse: collapse; }
        table.facts td { padding: 6px 4px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        table.facts td:first-child { width: 34%; color: #475569; }
        .amount { font-size: 18px; font-weight: bold; }
        .void { border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; padding: 8px 10px; border-radius: 4px; margin: 8px 0; }
        .note { border: 1px solid #fde68a; background: #fffbeb; color: #92400e; padding: 8px 10px; border-radius: 4px; margin: 8px 0; }
        .sign { width: 100%; margin-top: 40px; }
        .sign td { width: 50%; border-top: 1px solid #475569; padding-top: 4px; font-size: 11px; color: #475569; }
        .sign td + td { border-left: 24px solid #fff; }
        .toolbar { margin-bottom: 10px; }
        .toolbar button { padding: 6px 14px; border: 1px solid #cbd5e1; background: #fff; border-radius: 6px; cursor: pointer; }
        @media print { .toolbar { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
<div class="toolbar"><button type="button" onclick="window.print()">{{ __('Print') }}</button></div>

@include('admin.documents._letterhead', ['forPdf' => false, 'compact' => true])

<h1>{{ $payment->kind === 'refund' ? __('GCE refund') : __('GCE receipt') }} {{ $payment->receipt_number }}</h1>
@if($payment->isReversed())
    <div class="void"><strong>{{ __('Reversed on :date', ['date' => format_date($payment->reversed_at)]) }}</strong> · {{ __('this receipt no longer counts.') }}<br>{{ __('Reason') }}: {{ $payment->reversal_reason }}</div>
@endif
@if($payment->carried_over)
    <div class="note">{{ __('Typed as paid before payments were recorded one by one.') }}</div>
@endif

<table class="facts">
    <tr><td>{{ $payment->kind === 'refund' ? __('Given back to') : __('Received from') }}</td><td><strong>{{ $candidate->person_name }}</strong>
        @if($candidate->isExternal()) ({{ __('outside candidate') }}) @else ({{ $candidate->student?->student_id }}) @endif</td></tr>
    <tr><td>{{ __('For') }}</td><td>{{ $candidate->registrationSession->name }} · {{ __('Candidate') }} {{ $candidate->candidate_number }}</td></tr>
    <tr><td>{{ __('Amount') }}</td><td class="amount">{{ format_amount($payment->amount) }} {{ $currency }}</td></tr>
    <tr><td>{{ __('Of which') }}</td><td>{{ __('GCE Board') }}: {{ format_amount($payment->board_part) }} · {{ __('School service charge') }}: {{ format_amount($payment->service_part) }}</td></tr>
    <tr><td>{{ __('Date') }}</td><td>{{ format_date($payment->payment_date) }}</td></tr>
    <tr><td>{{ __('Method') }}</td><td>{{ $payment->payment_method ? __($payment->payment_method) : '—' }}@if($payment->reference) · {{ $payment->reference }}@endif</td></tr>
    @if($payment->kind === 'refund')
    <tr><td>{{ __('Reason') }}</td><td>{{ $payment->note }}</td></tr>
    @else
    <tr><td>{{ __('Left to pay when printed') }}</td><td>{{ format_amount(max(0, $candidate->balance)) }} {{ $currency }}</td></tr>
    @endif
</table>

<table class="sign"><tr>
    <td>{{ $payment->kind === 'refund' ? __('Received by') : __('Paid by') }}</td>
    <td>{{ __('For the school') }}: {{ $payment->takenBy?->full_name }}</td>
</tr></table>
</body>
</html>
