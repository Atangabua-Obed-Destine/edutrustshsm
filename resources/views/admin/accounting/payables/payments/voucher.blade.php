<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Payment voucher') }} {{ $payment->number }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 11px; color: #1f2937; margin: 0 auto; max-width: 900px; padding: 12px; }
        h1 { font-size: 16px; margin: 10px 0 2px; }
        .muted { color: #64748b; }
        .void { display: inline-block; margin-left: 6px; padding: 1px 6px; border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; font-size: 10px; border-radius: 3px; }
        table { width: 100%; border-collapse: collapse; }
        .party { margin-top: 8px; }
        .party td { vertical-align: top; padding: 2px 0; }
        table.lines { margin-top: 12px; }
        table.lines th, table.lines td { padding: 4px 6px; border-bottom: 1px solid #e2e8f0; text-align: left; }
        table.lines thead th { background: #f1f5f9; font-size: 9px; text-transform: uppercase; color: #475569; }
        table.lines tfoot td { font-weight: bold; border-top: 1px solid #94a3b8; }
        .text-right { text-align: right !important; }
        .entry { margin-top: 12px; }
        .entry td, .entry th { padding: 3px 6px; border-bottom: 1px solid #e2e8f0; text-align: left; }
        .entry thead th { background: #f1f5f9; font-size: 9px; text-transform: uppercase; color: #475569; }
        .sign { margin-top: 44px; }
        .sign td { width: 33%; padding: 4px 8px 0; border-top: 1px solid #475569; font-size: 10px; color: #475569; vertical-align: top; }
        .sign td + td { border-left: 16px solid #fff; }
        .toolbar { margin-bottom: 10px; }
        .toolbar button { padding: 6px 14px; border: 1px solid #cbd5e1; background: #fff; border-radius: 6px; cursor: pointer; }
        .foot { margin-top: 16px; font-size: 8px; color: #94a3b8; text-align: center; }
        @media print { .toolbar { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
<div class="toolbar"><button type="button" onclick="window.print()">{{ __('Print') }}</button></div>

@include('admin.documents._letterhead', ['forPdf' => false])

<h1>{{ __('Payment voucher') }} {{ $payment->number }}@if($payment->isVoid())<span class="void">{{ __('Void') }}</span>@endif</h1>
<p class="muted">{{ format_date($payment->payment_date) }} · {{ __('Printed :when', ['when' => format_date(now())]) }}</p>

<table class="party">
    <tr>
        <td style="width: 55%;">
            {{ __('Paid to') }}:<br>
            <strong>{{ $payment->supplier->name ?? '—' }}</strong><br>
            @if($payment->supplier?->address){{ $payment->supplier->address }}<br>@endif
            @if($payment->supplier?->tax_number){{ __('NIU') }}: {{ $payment->supplier->tax_number }}@endif
        </td>
        <td style="text-align: right;">
            {{ __('Amount') }}: <strong>{{ format_amount($payment->amount) }}</strong><br>
            {{ __('Paid from') }}: {{ $payment->paymentAccount->title ?? ($payment->cashAccount ? $payment->cashAccount->account_code.' '.$payment->cashAccount->account_name : '—') }}<br>
            {{ __('Method') }}: {{ $payment->payment_method ? __($payment->payment_method) : '—' }}<br>
            {{ __('Cheque or transfer number') }}: {{ $payment->reference ?: '—' }}
        </td>
    </tr>
</table>

<table class="lines">
    <thead>
        <tr>
            <th>{{ __('Bill') }}</th>
            <th>{{ __('Their invoice') }}</th>
            <th>{{ __('Bill date') }}</th>
            <th class="text-right">{{ __('Bill total') }}</th>
            <th class="text-right">{{ __('Paid now') }}</th>
            <th class="text-right">{{ __('Still owed now') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach($payment->allocations as $a)
            <tr>
                <td>{{ $a->bill->number ?? '#' }}</td>
                <td>{{ $a->bill->supplier_reference ?? '—' }}</td>
                <td>{{ $a->bill ? format_date($a->bill->bill_date) : '—' }}</td>
                <td class="text-right">{{ format_amount($a->bill->total ?? 0) }}</td>
                <td class="text-right">{{ format_amount($a->amount) }}</td>
                <td class="text-right">{{ format_amount($owed[$a->supplier_bill_id] ?? 0) }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr><td colspan="4">{{ __('Total') }}</td><td class="text-right">{{ format_amount($payment->allocations->sum('amount')) }}</td><td></td></tr>
    </tfoot>
</table>

@if($payment->journalEntry)
    <table class="entry">
        <thead>
            <tr>
                <th colspan="2">{{ __('Ledger entry') }} {{ $payment->journalEntry->entry_number }} · {{ format_date($payment->journalEntry->entry_date) }}</th>
                <th class="text-right">{{ __('Debit') }}</th>
                <th class="text-right">{{ __('Credit') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($payment->journalEntry->lines as $line)
                <tr>
                    <td>{{ $line->account->account_code ?? '' }}</td>
                    <td>{{ $line->account->account_name ?? '' }}</td>
                    <td class="text-right">{{ (float) $line->debit ? format_amount($line->debit) : '' }}</td>
                    <td class="text-right">{{ (float) $line->credit ? format_amount($line->credit) : '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

@if($payment->note)<p style="margin-top: 10px;">{{ __('Note') }}: {{ $payment->note }}</p>@endif

<table class="sign">
    <tr>
        <td>{{ __('Prepared by') }}<br>{{ $payment->creator->full_name ?? '' }}</td>
        <td>{{ __('Approved by') }}</td>
        <td>{{ __('Received by (supplier)') }}</td>
    </tr>
</table>

<p class="foot">{{ __('Amounts in :currency.', ['currency' => \App\Models\SchoolSetting::current()?->money_name ?: 'FCFA']) }}</p>
</body>
</html>
