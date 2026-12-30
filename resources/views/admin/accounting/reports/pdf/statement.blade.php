<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; }
        .title { text-align: center; font-size: 13px; font-weight: bold; text-transform: uppercase; margin: 10px 0 2px; }
        .sub { text-align: center; font-size: 9px; color: #4b5563; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; page-break-inside: auto; }
        tr { page-break-inside: avoid; }
        th { background: #f3f4f6; font-size: 8.5px; text-transform: uppercase; padding: 5px; border-bottom: 1px solid #d1d5db; text-align: right; }
        th.l { text-align: left; }
        td { padding: 4px 5px; border-bottom: 1px solid #f3f4f6; }
        .num { text-align: right; font-family: DejaVu Sans Mono, monospace; white-space: nowrap; }
        .neg { color: #b91c1c; }
        .section td { font-weight: bold; background: #fafafa; padding-top: 8px; }
        .item td:first-child { padding-left: 16px; }
        .total td { font-weight: bold; border-top: 1px solid #d1d5db; }
        .grand td { font-weight: bold; border-top: 2px solid #374151; }
        .flag { font-size: 8px; color: #92400e; }
        .note { margin-top: 10px; font-size: 9px; }
        .ok { color: #166534; }
        .bad { color: #b91c1c; }
        .footer { position: fixed; bottom: -10mm; left: 0; right: 0; font-size: 8px; color: #6b7280; text-align: center; }
        .footer .pageno:after { content: counter(page); }
    </style>
</head>
<body>
@php
    $money = fn ($v) => format_amount((float) $v, true);
    $cls = fn ($v) => (float) $v < 0 ? 'num neg' : 'num';
    $flagText = fn ($f) => match ($f) { 'heading' => __('Heading'), 'inactive' => __('Inactive'), 'deleted' => __('Deleted'), default => '' };
@endphp

<div class="footer">{{ __('Generated on :date', ['date' => now()->format('d/m/Y H:i')]) }} · {{ __('Page') }} <span class="pageno"></span></div>

@include('admin.documents._letterhead')

<div class="title">{{ $title }}</div>
<div class="sub">{{ $period }} · {{ $currency }}</div>

@if($report === 'trial-balance')
@php $cell = fn ($v) => $v ? $money($v) : ''; @endphp
<table style="font-size: 8.5px;">
    <thead>
        <tr>
            <th class="l" rowspan="2">{{ __('Account') }}</th>
            <th colspan="2" style="text-align: center;">{{ __('Opening') }}</th>
            <th colspan="2" style="text-align: center;">{{ __('Period') }}</th>
            <th colspan="2" style="text-align: center;">{{ __('Closing') }}</th>
        </tr>
        <tr>
            <th>{{ __('Debit') }}</th><th>{{ __('Credit') }}</th>
            <th>{{ __('Debit') }}</th><th>{{ __('Credit') }}</th>
            <th>{{ __('Debit') }}</th><th>{{ __('Credit') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach($data['rows']->groupBy('class') as $class => $group)
        <tr class="section"><td colspan="7">{{ __('Class') }} {{ \App\Services\Accounting\FinancialStatements::className((int) $class) }}</td></tr>
        @foreach($group as $r)
        <tr class="item">
            <td>{{ $r->account->account_code }} {{ $r->account->account_name }} @if($r->flag)<span class="flag">({{ $flagText($r->flag) }})</span>@endif</td>
            <td class="num">{{ $cell($r->opening_debit) }}</td>
            <td class="num">{{ $cell($r->opening_credit) }}</td>
            <td class="num">{{ $money($r->period_debit) }}</td>
            <td class="num">{{ $money($r->period_credit) }}</td>
            <td class="num">{{ $cell($r->closing_debit) }}</td>
            <td class="num">{{ $cell($r->closing_credit) }}</td>
        </tr>
        @endforeach
        @php $c = $data['classes'][$class]; @endphp
        <tr class="total">
            <td>{{ __('Total class :n', ['n' => $class]) }}</td>
            <td class="num">{{ $cell($c['opening_debit']) }}</td><td class="num">{{ $cell($c['opening_credit']) }}</td>
            <td class="num">{{ $money($c['period_debit']) }}</td><td class="num">{{ $money($c['period_credit']) }}</td>
            <td class="num">{{ $cell($c['closing_debit']) }}</td><td class="num">{{ $cell($c['closing_credit']) }}</td>
        </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr class="grand">
            <td>{{ __('Total') }}</td>
            <td class="num">{{ $money($data['totals']['opening_debit']) }}</td>
            <td class="num">{{ $money($data['totals']['opening_credit']) }}</td>
            <td class="num">{{ $money($data['totals']['debit']) }}</td>
            <td class="num">{{ $money($data['totals']['credit']) }}</td>
            <td class="num">{{ $money($data['totals']['closing_debit']) }}</td>
            <td class="num">{{ $money($data['totals']['closing_credit']) }}</td>
        </tr>
    </tfoot>
</table>
@php $tbOk = abs($data['totals']['closing_debit'] - $data['totals']['closing_credit']) < 0.01; @endphp
<p class="note {{ $tbOk ? 'ok' : 'bad' }}">{{ $tbOk ? '✓' : '⚠' }} {{ $tbOk ? __('Trial Balance Verified: Debits equal credits') : __('Out of balance — investigate.') }}</p>

@elseif($report === 'balance-sheet')
<table>
    <thead><tr><th class="l">{{ __('Assets') }} (Actif)</th><th>{{ __('Amount') }}</th></tr></thead>
    <tbody>
        @foreach(['fixed_assets' => __('Fixed assets (class 2)'), 'stocks' => __('Stocks (class 3)'), 'receivables' => __('Receivables (class 4)'), 'cash' => __('Treasury - assets (class 5)')] as $key => $label)
            @if($data['sections'][$key]->isNotEmpty())
            <tr class="section"><td colspan="2">{{ $label }}</td></tr>
            @foreach($data['sections'][$key] as $row)
            <tr class="item"><td>{{ $row->account->account_code }} {{ $row->account->account_name }} @if($row->flag)<span class="flag">({{ $flagText($row->flag) }})</span>@endif</td><td class="{{ $cls($row->balance) }}">{{ $money($row->balance) }}</td></tr>
            @endforeach
            @endif
        @endforeach
        <tr class="grand"><td>{{ __('Total Assets') }}</td><td class="num">{{ $money($data['totalAssets']) }}</td></tr>
    </tbody>
</table>
<br>
<table>
    <thead><tr><th class="l">{{ __('Equity & Liabilities') }} (Passif)</th><th>{{ __('Amount') }}</th></tr></thead>
    <tbody>
        <tr class="section"><td colspan="2">{{ __('Equity (class 1)') }}</td></tr>
        @foreach($data['sections']['equity'] as $row)
        <tr class="item"><td>{{ $row->account->account_code }} {{ $row->account->account_name }} @if($row->flag)<span class="flag">({{ $flagText($row->flag) }})</span>@endif</td><td class="{{ $cls($row->balance) }}">{{ $money($row->balance) }}</td></tr>
        @endforeach
        @if(abs($data['earlierResult']) >= 0.01)
        <tr class="item"><td>{{ __('Earlier results not yet closed') }}</td><td class="{{ $cls($data['earlierResult']) }}">{{ $money($data['earlierResult']) }}</td></tr>
        @endif
        <tr class="item"><td>{{ __('Result of this fiscal year') }}</td><td class="{{ $cls($data['currentResult']) }}">{{ $money($data['currentResult']) }}</td></tr>
        <tr class="total"><td>{{ __('Total equity') }}</td><td class="num">{{ $money($data['totalEquity']) }}</td></tr>
        @foreach(['financial_debts' => __('Financial debts (16-19)'), 'payables' => __('Payables (class 4)'), 'bank_overdrafts' => __('Treasury - liabilities (overdrafts)')] as $key => $label)
            @if($data['sections'][$key]->isNotEmpty())
            <tr class="section"><td colspan="2">{{ $label }}</td></tr>
            @foreach($data['sections'][$key] as $row)
            <tr class="item"><td>{{ $row->account->account_code }} {{ $row->account->account_name }} @if($row->flag)<span class="flag">({{ $flagText($row->flag) }})</span>@endif</td><td class="{{ $cls($row->balance) }}">{{ $money($row->balance) }}</td></tr>
            @endforeach
            @endif
        @endforeach
        <tr class="grand"><td>{{ __('Total Equity & Liabilities') }}</td><td class="num">{{ $money($data['totalEquity'] + $data['totalLiab']) }}</td></tr>
    </tbody>
</table>
<p class="note {{ $data['balanced'] ? 'ok' : 'bad' }}">{{ $data['balanced'] ? '✓' : '⚠' }} {{ $data['balanced'] ? __('Balanced: Assets = Equity + Liabilities') : __('Out of balance — investigate.') }}</p>

@else
<table>
    <thead><tr><th class="l"></th><th>{{ __('Amount') }}</th></tr></thead>
    <tbody>
        <tr class="section"><td colspan="2">{{ __('Revenue') }} ({{ __('Class') }} 7)</td></tr>
        @foreach($data['revenue'] as $row)
        <tr class="item"><td>{{ $row->account->account_code }} {{ $row->account->account_name }}</td><td class="{{ $cls($row->balance) }}">{{ $money($row->balance) }}</td></tr>
        @endforeach
        <tr class="total"><td>{{ __('Total Revenue') }}</td><td class="num">{{ $money($data['totalRevenue']) }}</td></tr>
        <tr class="section"><td colspan="2">{{ __('Expenses') }} ({{ __('Class') }} 6)</td></tr>
        @foreach($data['expense'] as $row)
        <tr class="item"><td>{{ $row->account->account_code }} {{ $row->account->account_name }}</td><td class="{{ $cls($row->balance) }}">{{ $money($row->balance) }}</td></tr>
        @endforeach
        <tr class="total"><td>{{ __('Total Expenses') }}</td><td class="num">{{ $money($data['totalExpense']) }}</td></tr>
        @if($data['hao']->isNotEmpty())
        <tr class="total"><td>{{ __('Result of ordinary activities') }}</td><td class="{{ $cls($data['operatingResult']) }}">{{ $money($data['operatingResult']) }}</td></tr>
        <tr class="section"><td colspan="2">{{ __('Out of ordinary activities (HAO)') }} ({{ __('Class') }} 8)</td></tr>
        @foreach($data['hao'] as $row)
        <tr class="item"><td>{{ $row->account->account_code }} {{ $row->account->account_name }}</td><td class="{{ $cls($row->balance) }}">{{ $money($row->balance) }}</td></tr>
        @endforeach
        <tr class="total"><td>{{ __('HAO result') }}</td><td class="{{ $cls($data['totalHao']) }}">{{ $money($data['totalHao']) }}</td></tr>
        @endif
        <tr class="grand"><td>{{ __('Net Result') }}</td><td class="{{ $cls($data['netResult']) }}">{{ $money($data['netResult']) }}</td></tr>
    </tbody>
</table>
@endif
@include('admin.accounting.reports.pdf.partials.signatures')
</body>
</html>
