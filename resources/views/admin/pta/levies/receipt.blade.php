<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('PTA receipt') }} {{ $payment->receipt_ref }}</title>
    <style>
        @page { size: A5 landscape; margin: 10mm; }
        body { font-family: Arial, sans-serif; font-size: 13px; color: #1f2937; margin: 0 auto; max-width: 720px; padding: 12px; }
        h1 { font-size: 17px; margin: 10px 0; }
        table.facts { width: 100%; border-collapse: collapse; }
        table.facts td { padding: 6px 4px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        table.facts td:first-child { width: 34%; color: #475569; }
        .amount { font-size: 18px; font-weight: bold; }
        .void { border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; padding: 8px 10px; border-radius: 4px; margin: 8px 0; }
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

<h1>{{ __('PTA receipt') }} {{ $payment->receipt_ref }}</h1>
@if($payment->trashed())
    <div class="void"><strong>{{ __('Taken back on :date', ['date' => format_date($payment->deleted_at)]) }}</strong> · {{ __('this receipt no longer counts as payment.') }}<br>{{ __('Reason') }}: {{ $payment->taken_back_reason ?: '—' }}</div>
@endif

<table class="facts">
    <tr><td>{{ __('Received from the parents of') }}</td><td><strong>{{ $payment->student?->full_name }}</strong> ({{ $payment->student?->student_id }})@if($class) · {{ $class->name }}@endif</td></tr>
    <tr><td>{{ __('Amount') }}</td><td class="amount">{{ format_amount($payment->amount_paid) }} {{ $currency }}</td></tr>
    <tr><td>{{ __('For') }}</td><td>{{ $payment->levy->title() }}</td></tr>
    <tr><td>{{ __('Date') }}</td><td>{{ format_date($payment->payment_date) }}</td></tr>
    <tr><td>{{ __('Method') }}</td><td>{{ $payment->payment_method ? __($payment->payment_method) : '—' }}@if($payment->reference) · {{ $payment->reference }}@endif</td></tr>
    <tr><td>{{ __('Left to pay today') }}</td><td>{{ format_amount($left) }} {{ $currency }}</td></tr>
</table>

<table class="sign"><tr>
    <td>{{ __('Received by') }}<br>{{ $payment->verifiedBy?->full_name }}</td>
    <td>{{ __('Signature and stamp') }}</td>
</tr></table>
</body>
</html>
