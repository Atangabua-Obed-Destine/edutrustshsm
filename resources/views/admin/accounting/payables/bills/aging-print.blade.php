<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Supplier aging') }} - {{ format_date($aging['as_of']) }}</title>
    <style>
        @page { size: A4 landscape; margin: 12mm 10mm; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 10px; color: #1f2937; margin: 0 auto; max-width: 1100px; padding: 12px; }
        h1 { font-size: 16px; margin: 10px 0 2px; }
        .muted { color: #64748b; }
        table.aging { width: 100%; border-collapse: collapse; margin-top: 10px; }
        table.aging th, table.aging td { padding: 4px 6px; border-bottom: 1px solid #e2e8f0; text-align: left; }
        table.aging thead th { background: #f1f5f9; font-size: 8px; text-transform: uppercase; color: #475569; }
        table.aging tfoot td { font-weight: bold; border-top: 1px solid #94a3b8; }
        table.aging .bill-row td { font-size: 9px; color: #475569; border-bottom: 0; }
        .text-right { text-align: right !important; }
        .pl-8 { padding-left: 18px !important; }
        .check { margin-top: 10px; width: 50%; border-collapse: collapse; }
        .check td { padding: 3px 6px; border-bottom: 1px solid #e2e8f0; }
        .toolbar { margin-bottom: 10px; }
        .toolbar button { padding: 6px 14px; border: 1px solid #cbd5e1; background: #fff; border-radius: 6px; cursor: pointer; }
        @media print { .toolbar { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
<div class="toolbar"><button type="button" onclick="window.print()">{{ __('Print') }}</button></div>

@include('admin.documents._letterhead', ['forPdf' => false])

<h1>{{ __('Supplier aging') }}</h1>
<p class="muted">{{ __('As of :date', ['date' => format_date($aging['as_of'])]) }} · {{ __('Printed :when', ['when' => format_date(now())]) }} · {{ __('Amounts in :currency.', ['currency' => \App\Models\SchoolSetting::current()?->money_name ?: 'FCFA']) }}</p>

@include('admin.accounting.payables.bills._aging-table', ['links' => false, 'detail' => true])

<table class="check">
    <tr><td>{{ __('Owed on the bills') }}</td><td class="text-right">{{ format_amount($aging['totals']['total']) }}</td></tr>
    <tr><td>{{ __('Balance of account 401') }}</td><td class="text-right">{{ format_amount($aging['ledger_balance']) }}</td></tr>
    <tr><td><strong>{{ __('Difference') }}</strong></td><td class="text-right"><strong>{{ format_amount($aging['difference']) }}</strong></td></tr>
</table>
</body>
</html>
