<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Account Ledger') }} {{ $account->account_code }}</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #111827; }
        .title { text-align: center; font-size: 13px; font-weight: bold; text-transform: uppercase; margin: 10px 0 2px; }
        .sub { text-align: center; font-size: 9px; color: #4b5563; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; page-break-inside: auto; }
        tr { page-break-inside: avoid; }
        th { background: #f3f4f6; font-size: 8px; text-transform: uppercase; padding: 4px 5px; border-bottom: 1px solid #d1d5db; text-align: right; }
        th.l { text-align: left; }
        td { padding: 3px 5px; border-bottom: 1px solid #f3f4f6; }
        .num { text-align: right; font-family: DejaVu Sans Mono, monospace; white-space: nowrap; width: 85px; }
        .open td { font-weight: bold; background: #fafafa; }
        .grand td { font-weight: bold; border-top: 2px solid #374151; }
        .footer { position: fixed; bottom: -10mm; left: 0; right: 0; font-size: 8px; color: #6b7280; text-align: center; }
        .footer .pageno:after { content: counter(page); }
    </style>
</head>
<body>
<?php $money = fn ($v) => format_amount((float) $v, true); ?>

<div class="footer">{{ __('Generated on :date', ['date' => now()->format('d/m/Y H:i')]) }} · {{ __('Page') }} <span class="pageno"></span></div>

@include('admin.documents._letterhead')

<div class="title">{{ __('Account Ledger') }}</div>
<div class="sub">{{ $account->account_code }} {{ $account->account_name }} · {{ $period }} · {{ $currency }}</div>

<table>
    <thead>
        <tr>
            <th class="l" style="width: 60px;">{{ __('Date') }}</th>
            <th class="l" style="width: 90px;">{{ __('Entry #') }}</th>
            <th class="l">{{ __('Description') }}</th>
            <th>{{ __('Debit') }}</th>
            <th>{{ __('Credit') }}</th>
            <th>{{ __('Balance') }}</th>
        </tr>
    </thead>
    <tbody>
        <tr class="open"><td colspan="5">{{ __('Opening Balance') }}</td><td class="num">{{ $money($opening) }}</td></tr>
        @foreach($rows as $r)
        <tr>
            <td>{{ $r->date->format('d/m/Y') }}</td>
            <td>{{ $r->entry_number }}</td>
            <td>{{ $r->description }}</td>
            <td class="num">{{ $r->debit > 0 ? $money($r->debit) : '' }}</td>
            <td class="num">{{ $r->credit > 0 ? $money($r->credit) : '' }}</td>
            <td class="num">{{ $money($r->balance) }}</td>
        </tr>
        @endforeach
        <tr class="grand">
            <td colspan="3">{{ __('Closing balance') }}</td>
            <td class="num">{{ $money($rows->sum('debit')) }}</td>
            <td class="num">{{ $money($rows->sum('credit')) }}</td>
            <td class="num">{{ $money($rows->isEmpty() ? $opening : $rows->last()->balance) }}</td>
        </tr>
    </tbody>
</table>
<p style="font-size: 8px; color: #6b7280;">{{ $account->normal_balance === 'debit' ? __('Balances are debit less credit.') : __('Balances are credit less debit.') }}</p>
</body>
</html>
