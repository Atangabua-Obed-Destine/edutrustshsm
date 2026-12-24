<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Statement of account') }} - {{ $supplier->name }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 11px; color: #1f2937; margin: 0 auto; max-width: 900px; padding: 12px; }
        h1 { font-size: 16px; margin: 10px 0 2px; }
        .muted { color: #64748b; }
        table.statement { width: 100%; border-collapse: collapse; margin-top: 10px; }
        table.statement th, table.statement td { padding: 4px 6px; border-bottom: 1px solid #e2e8f0; text-align: left; }
        table.statement thead th { background: #f1f5f9; font-size: 9px; text-transform: uppercase; color: #475569; }
        table.statement tfoot td { font-weight: bold; border-top: 1px solid #94a3b8; }
        .text-right { text-align: right !important; }
        .party { width: 100%; margin-top: 8px; }
        .party td { vertical-align: top; padding: 2px 0; }
        .toolbar { margin-bottom: 10px; }
        .toolbar button { padding: 6px 14px; border: 1px solid #cbd5e1; background: #fff; border-radius: 6px; cursor: pointer; }
        .foot { margin-top: 16px; font-size: 8px; color: #94a3b8; text-align: center; }
        @media print { .toolbar { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
<div class="toolbar"><button type="button" onclick="window.print()">{{ __('Print') }}</button></div>

@include('admin.documents._letterhead', ['forPdf' => false])

<h1>{{ __('Statement of account') }}</h1>
<p class="muted">{{ __('From :from to :to', ['from' => $statement['from'] ? format_date($statement['from']) : '—', 'to' => format_date($statement['to'])]) }} · {{ __('Printed :when', ['when' => format_date(now())]) }}</p>

<table class="party">
    <tr>
        <td style="width: 55%;">
            <strong>{{ $supplier->name }}</strong><br>
            @if($supplier->address){{ $supplier->address }}<br>@endif
            @if($supplier->phone){{ __('Phone') }}: {{ $supplier->phone }}<br>@endif
            @if($supplier->tax_number){{ __('NIU') }}: {{ $supplier->tax_number }}@endif
        </td>
        <td style="text-align: right;">
            {{ __('Owed at the start') }}: <strong>{{ format_amount($statement['opening']) }}</strong><br>
            {{ __('Billed') }}: {{ format_amount($statement['billed']) }}<br>
            {{ __('Paid') }}: {{ format_amount($statement['paid']) }}<br>
            {{ __('Owed at the end') }}: <strong>{{ format_amount($statement['closing']) }}</strong>
        </td>
    </tr>
</table>

@include('admin.accounting.payables.suppliers._statement-table', ['links' => false])

<p class="foot">{{ __('Amounts in :currency.', ['currency' => \App\Models\SchoolSetting::current()?->money_name ?: 'FCFA']) }}</p>
</body>
</html>
