<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Financial report') }} {{ $year->name }}</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #111827; }
        .title { text-align: center; font-size: 13px; font-weight: bold; text-transform: uppercase; margin: 10px 0 2px; }
        .sub { text-align: center; font-size: 9px; color: #4b5563; margin-bottom: 10px; }
        h2 { font-size: 11.5px; margin: 0 0 6px; padding-bottom: 3px; border-bottom: 1px solid #374151; }
        h3 { font-size: 10.5px; margin: 12px 0 5px; }
        table { width: 100%; border-collapse: collapse; page-break-inside: auto; margin-bottom: 8px; }
        tr { page-break-inside: avoid; }
        th { background: #f3f4f6; font-size: 8px; text-transform: uppercase; padding: 4px 5px; border-bottom: 1px solid #d1d5db; text-align: right; }
        th.l { text-align: left; }
        td { padding: 3px 5px; border-bottom: 1px solid #f3f4f6; }
        .num { text-align: right; font-family: DejaVu Sans Mono, monospace; white-space: nowrap; width: 100px; }
        .section td { font-weight: bold; background: #fafafa; padding-top: 6px; }
        .item td:first-child { padding-left: 14px; }
        .total td { font-weight: bold; border-top: 1px solid #d1d5db; }
        .grand td { font-weight: bold; border-top: 2px solid #374151; }
        .part { page-break-before: always; }
        .notes td { font-size: 8.5px; line-height: 1.3; vertical-align: top; }
        .sign td { border: none; height: 60px; vertical-align: top; width: 33%; }
        .muted { color: #6b7280; font-size: 8px; }
        .bad { color: #b91c1c; }
        .footer { position: fixed; bottom: -10mm; left: 0; right: 0; font-size: 8px; color: #6b7280; text-align: center; }
        .footer .pageno:after { content: counter(page); }
    </style>
</head>
<body>
<?php
    $money = fn ($v) => format_amount((float) $v, true);
    $day = fn ($v) => \Illuminate\Support\Carbon::parse($v)->format('d/m/Y');
    $two = (bool) $previous;
    $nowHead = $day($from).' – '.$day($to);
    $beforeHead = $two ? $day($prevFrom).' – '.$day($prevTo) : '';
    $cols = $two ? 3 : 2;
    $cashItems = function ($section) use ($cash, $cashBefore) {
        $now = collect($cash['sections'][$section]['items'])->keyBy('key');
        $before = collect($cashBefore['sections'][$section]['items'] ?? [])->keyBy('key');

        return $now->keys()->merge($before->keys())->unique()->map(fn ($k) => (object) [
            'label' => ($now[$k] ?? $before[$k])['label'],
            'now' => $now[$k]['amount'] ?? 0,
            'before' => $before[$k]['amount'] ?? 0,
        ]);
    };
    $debts = fn ($s) => $s['totalLiab'];
    $also = fn (string $words) => app()->getLocale() === 'fr' ? '' : ' ('.$words.')';
?>

<div class="footer">{{ __('Financial report') }} {{ $year->name }} · {{ __('Generated on :date', ['date' => now()->format('d/m/Y H:i')]) }} · {{ __('Page') }} <span class="pageno"></span></div>

@include('admin.documents._letterhead')

<div class="title">{{ __('Financial report') }} {{ $year->name }}</div>
<div class="sub">{{ $nowHead }} · {{ $currency }}@if($interim) · <strong>{{ __('Interim, the year is not finished') }}</strong>@endif</div>

{{-- 1. The figures on one page, and what to know before reading them. --}}
<h2>1. {{ __('Summary') }}</h2>
<table>
    <thead><tr><th class="l"></th><th>{{ $nowHead }}</th>@if($two)<th>{{ $beforeHead }}</th>@endif</tr></thead>
    <tbody>
        <tr><td>{{ __('Income') }}</td><td class="num">{{ $money($income['totalRevenue']) }}</td>@if($two)<td class="num">{{ $money($incomeBefore['totalRevenue']) }}</td>@endif</tr>
        <tr><td>{{ __('Expenditure') }}</td><td class="num">{{ $money($income['totalExpense']) }}</td>@if($two)<td class="num">{{ $money($incomeBefore['totalExpense']) }}</td>@endif</tr>
        @if($income['hao']->isNotEmpty() || ($two && $incomeBefore['hao']->isNotEmpty()))
        <tr><td>{{ __('Out of ordinary activities (HAO)') }}</td><td class="num">{{ $money($income['totalHao']) }}</td>@if($two)<td class="num">{{ $money($incomeBefore['totalHao']) }}</td>@endif</tr>
        @endif
        <tr class="total"><td>{{ __('Surplus or (deficit)') }}</td><td class="num">{{ $money($income['netResult']) }}</td>@if($two)<td class="num">{{ $money($incomeBefore['netResult']) }}</td>@endif</tr>
        <tr><td>{{ __('Total assets at the end') }}</td><td class="num">{{ $money($sheet['totalAssets']) }}</td>@if($two)<td class="num">{{ $money($sheetBefore['totalAssets']) }}</td>@endif</tr>
        <tr><td>{{ __('Of which cash and banks') }}</td><td class="num">{{ $money($sheet['sections']['cash']->sum('balance')) }}</td>@if($two)<td class="num">{{ $money($sheetBefore['sections']['cash']->sum('balance')) }}</td>@endif</tr>
        <tr><td>{{ __('Debts at the end') }}</td><td class="num">{{ $money($debts($sheet)) }}</td>@if($two)<td class="num">{{ $money($debts($sheetBefore)) }}</td>@endif</tr>
    </tbody>
</table>

<h3>{{ __('Notes to read with these figures') }}</h3>
<table class="notes">
    <tbody>
        @foreach($notes as $i => $note)
        <tr><td style="width: 120px;"><strong>{{ $i + 1 }}. {{ $note['title'] }}</strong></td><td>{{ $note['text'] }}</td></tr>
        @endforeach
    </tbody>
</table>

<table class="sign">
    <tr>
        <td><strong>{{ __('Prepared by') }}</strong><br>{{ __('Name, signature and date') }}</td>
        <td><strong>{{ __('Bursar or accountant') }}</strong><br>{{ __('Name, signature and date') }}</td>
        <td><strong>{{ __('Head of the institution') }}</strong><br>{{ __('Name, signature and stamp') }}</td>
    </tr>
</table>

{{-- 2. Income statement --}}
<div class="part"></div>
<h2>2. {{ __('Income Statement') }}{{ $also('Compte de résultat') }}</h2>
<table>
    <thead><tr><th class="l"></th><th>{{ $nowHead }}</th>@if($two)<th>{{ $beforeHead }}</th>@endif</tr></thead>
    <tbody>
        @foreach([['revenue', __('Revenue').' ('.__('Class').' 7)', 'totalRevenue', __('Total Revenue')], ['expense', __('Expenses').' ('.__('Class').' 6)', 'totalExpense', __('Total Expenses')], ['hao', __('Out of ordinary activities (HAO)').' ('.__('Class').' 8)', 'totalHao', __('HAO result')]] as [$part, $head, $sum, $sumLabel])
            @continue($part === 'hao' && $incomeLines['hao']->isEmpty())
            <tr class="section"><td colspan="{{ $cols }}">{{ $head }}</td></tr>
            @forelse($incomeLines[$part] as $l)
            <tr class="item"><td>{{ $l->account->account_code }} {{ $l->account->shownName() }}</td><td class="num">{{ $money($l->now) }}</td>@if($two)<td class="num">{{ $money($l->before) }}</td>@endif</tr>
            @empty
            <tr class="item"><td colspan="{{ $cols }}" class="muted">{{ __('Nothing recorded') }}</td></tr>
            @endforelse
            <tr class="total"><td>{{ $sumLabel }}</td><td class="num">{{ $money($income[$sum]) }}</td>@if($two)<td class="num">{{ $money($incomeBefore[$sum]) }}</td>@endif</tr>
        @endforeach
        <tr class="grand"><td>{{ __('Net Result') }}{{ $also('Résultat net') }}</td><td class="num">{{ $money($income['netResult']) }}</td>@if($two)<td class="num">{{ $money($incomeBefore['netResult']) }}</td>@endif</tr>
    </tbody>
</table>

{{-- 3. Balance sheet --}}
<div class="part"></div>
<h2>3. {{ __('Balance Sheet') }}{{ $also('Bilan') }}</h2>
<table>
    <thead><tr><th class="l">{{ __('Assets') }}{{ $also('Actif') }}</th><th>{{ $day($to) }}</th>@if($two)<th>{{ $day($prevTo) }}</th>@endif</tr></thead>
    <tbody>
        @foreach(['fixed_assets' => __('Fixed assets (class 2)'), 'stocks' => __('Stocks (class 3)'), 'receivables' => __('Receivables (class 4)'), 'cash' => __('Treasury - assets (class 5)')] as $key => $label)
            @continue($sheetLines[$key]->isEmpty())
            <tr class="section"><td>{{ $label }}</td><td class="num">{{ $money($sheet['sections'][$key]->sum('balance')) }}</td>@if($two)<td class="num">{{ $money($sheetBefore['sections'][$key]->sum('balance')) }}</td>@endif</tr>
            @foreach($sheetLines[$key] as $l)
            <tr class="item"><td>{{ $l->account->account_code }} {{ $l->account->shownName() }}</td><td class="num">{{ $money($l->now) }}</td>@if($two)<td class="num">{{ $money($l->before) }}</td>@endif</tr>
            @endforeach
        @endforeach
        <tr class="grand"><td>{{ __('Total Assets') }}</td><td class="num">{{ $money($sheet['totalAssets']) }}</td>@if($two)<td class="num">{{ $money($sheetBefore['totalAssets']) }}</td>@endif</tr>
    </tbody>
</table>
<table>
    <thead><tr><th class="l">{{ __('Equity & Liabilities') }}{{ $also('Passif') }}</th><th>{{ $day($to) }}</th>@if($two)<th>{{ $day($prevTo) }}</th>@endif</tr></thead>
    <tbody>
        <tr class="section"><td>{{ __('Equity (class 1)') }}</td><td class="num">{{ $money($sheet['totalEquity']) }}</td>@if($two)<td class="num">{{ $money($sheetBefore['totalEquity']) }}</td>@endif</tr>
        @foreach($sheetLines['equity'] as $l)
        <tr class="item"><td>{{ $l->account->account_code }} {{ $l->account->shownName() }}</td><td class="num">{{ $money($l->now) }}</td>@if($two)<td class="num">{{ $money($l->before) }}</td>@endif</tr>
        @endforeach
        <tr class="item"><td>{{ __('Earlier results not yet closed') }}</td><td class="num">{{ $money($sheet['earlierResult']) }}</td>@if($two)<td class="num">{{ $money($sheetBefore['earlierResult']) }}</td>@endif</tr>
        <tr class="item"><td>{{ __('Result of this fiscal year') }}</td><td class="num">{{ $money($sheet['currentResult']) }}</td>@if($two)<td class="num">{{ $money($sheetBefore['currentResult']) }}</td>@endif</tr>
        @foreach(['financial_debts' => __('Financial debts (16-19)'), 'payables' => __('Payables (class 4)'), 'bank_overdrafts' => __('Treasury - liabilities (overdrafts)')] as $key => $label)
            @continue($sheetLines[$key]->isEmpty())
            <tr class="section"><td>{{ $label }}</td><td class="num">{{ $money($sheet['sections'][$key]->sum('balance')) }}</td>@if($two)<td class="num">{{ $money($sheetBefore['sections'][$key]->sum('balance')) }}</td>@endif</tr>
            @foreach($sheetLines[$key] as $l)
            <tr class="item"><td>{{ $l->account->account_code }} {{ $l->account->shownName() }}</td><td class="num">{{ $money($l->now) }}</td>@if($two)<td class="num">{{ $money($l->before) }}</td>@endif</tr>
            @endforeach
        @endforeach
        <tr class="grand"><td>{{ __('Total Equity & Liabilities') }}</td><td class="num">{{ $money($sheet['totalEquity'] + $sheet['totalLiab']) }}</td>@if($two)<td class="num">{{ $money($sheetBefore['totalEquity'] + $sheetBefore['totalLiab']) }}</td>@endif</tr>
    </tbody>
</table>
@unless($sheet['balanced'])
<p class="bad">{{ __('Out of balance — investigate.') }}</p>
@endunless

{{-- 4. Cash flow --}}
<div class="part"></div>
<h2>4. {{ __('Cash Flow Statement') }}{{ $also('Flux de trésorerie') }}</h2>
<table>
    <thead><tr><th class="l"></th><th>{{ $nowHead }}</th>@if($two)<th>{{ $beforeHead }}</th>@endif</tr></thead>
    <tbody>
        <tr class="section"><td>{{ __('Cash at the start') }}</td><td class="num">{{ $money($cash['opening_cash']) }}</td>@if($two)<td class="num">{{ $money($cashBefore['opening_cash']) }}</td>@endif</tr>
        @foreach(['operating', 'investing', 'financing'] as $section)
            <tr class="section"><td colspan="{{ $cols }}">{{ $cash['sections'][$section]['title'] }}</td></tr>
            @forelse($cashItems($section) as $item)
            <tr class="item"><td>{{ $item->label }}</td><td class="num">{{ $money($item->now) }}</td>@if($two)<td class="num">{{ $money($item->before) }}</td>@endif</tr>
            @empty
            <tr class="item"><td colspan="{{ $cols }}" class="muted">{{ __('Nothing recorded') }}</td></tr>
            @endforelse
            <tr class="total"><td>{{ __('Subtotal') }}</td><td class="num">{{ $money($cash['sections'][$section]['total']) }}</td>@if($two)<td class="num">{{ $money($cashBefore['sections'][$section]['total']) }}</td>@endif</tr>
        @endforeach
        <tr class="grand"><td>{{ __('Cash at the end') }}</td><td class="num">{{ $money($cash['closing_cash']) }}</td>@if($two)<td class="num">{{ $money($cashBefore['closing_cash']) }}</td>@endif</tr>
    </tbody>
</table>
@if(abs($cash['opening_entries_cash']) >= 0.01)
<p class="muted">{{ __('Cash at the start includes :amount the school already held, entered as opening balances during this period.', ['amount' => $money($cash['opening_entries_cash'])]) }}</p>
@endif
@unless($cash['balanced'])
<p class="bad">{{ __('The movements and the cash at the end differ by :amount.', ['amount' => $money($cash['difference'])]) }}</p>
@endunless

<h3>{{ __('Income and expenditure month by month') }}</h3>
<table>
    <thead><tr><th class="l">{{ __('Month') }}</th><th>{{ __('Income') }}</th><th>{{ __('Expenditure') }}</th><th>{{ __('Difference') }}</th></tr></thead>
    <tbody>
        @foreach($months as $m)
        <tr><td>{{ $m->label }}</td><td class="num">{{ $money($m->income) }}</td><td class="num">{{ $money($m->expenses) }}</td><td class="num">{{ $money($m->income - $m->expenses) }}</td></tr>
        @endforeach
        <tr class="total"><td>{{ __('Total') }}</td><td class="num">{{ $money(collect($months)->sum('income')) }}</td><td class="num">{{ $money(collect($months)->sum('expenses')) }}</td><td class="num">{{ $money(collect($months)->sum('income') - collect($months)->sum('expenses')) }}</td></tr>
    </tbody>
</table>

{{-- 5. Detail --}}
<div class="part"></div>
<h2>5. {{ __('Where the money came from and what it was spent on') }}</h2>
@foreach([['7', __('Income'), $income['totalRevenue']], ['6', __('Expenditure'), $income['totalExpense']]] as [$class, $head, $sum])
<h3>{{ $head }}, {{ $nowHead }}</h3>
<table>
    <thead><tr><th class="l">{{ __('Recorded as') }}</th><th class="l">{{ __('Account') }}</th><th>{{ $currency }}</th><th style="width: 40px;">%</th></tr></thead>
    <tbody>
        @forelse($sources->filter(fn ($s) => $s->code[0] === $class) as $s)
        <tr><td>{{ $s->label }}</td><td>{{ $s->code }} {{ $s->name }}</td><td class="num">{{ $money($s->amount) }}</td><td class="num" style="width: 40px;">{{-- share in percent --}}{{ $sum > 0 ? number_format($s->amount / $sum * 100, 1) : '' }}</td></tr>
        @empty
        <tr><td colspan="4" class="muted">{{ __('Nothing recorded') }}</td></tr>
        @endforelse
        <tr class="total"><td colspan="2">{{ __('Total') }}</td><td class="num">{{ $money($sum) }}</td><td></td></tr>
    </tbody>
</table>
@endforeach

{{-- 6. Assets --}}
<div class="part"></div>
<h2>6. {{ __('Equipment and other assets held on :date', ['date' => $day($to)]) }}</h2>
<table>
    <thead><tr><th class="l" style="width: 62px;">{{ __('Acquired') }}</th><th class="l">{{ __('Asset') }}</th><th class="l">{{ __('Category') }}</th><th>{{ __('Cost') }}</th><th>{{ __('Depreciation') }}</th><th>{{ __('Book value') }}</th></tr></thead>
    <tbody>
        @forelse($assets as $a)
        <tr><td>{{ $day($a->date) }}</td><td>{{ $a->name }}@unless($a->entered) <span class="muted">({{ __('entry not posted') }})</span>@endunless</td><td>{{ $a->category }}</td><td class="num">{{ $money($a->cost) }}</td><td class="num">{{ $money($a->charged) }}</td><td class="num">{{ $money($a->left) }}</td></tr>
        @empty
        <tr><td colspan="6" class="muted">{{ __('Nothing recorded') }}</td></tr>
        @endforelse
        <tr class="total"><td colspan="3">{{ __('Total') }}</td><td class="num">{{ $money($assets->sum('cost')) }}</td><td class="num">{{ $money($assets->sum('charged')) }}</td><td class="num">{{ $money($assets->sum('left')) }}</td></tr>
    </tbody>
</table>
<p class="muted">{{ __('"Entry not posted": the asset is in the register but the entry that puts its cost in the books has not been posted here. It may have been entered another way, such as a supplier bill or an expense.') }}</p>

{{-- 7. Trial balance --}}
<div class="part"></div>
<h2>7. {{ __('Trial Balance') }}{{ $also('Balance de vérification') }}</h2>
<?php $cell = fn ($v) => $v ? $money($v) : ''; ?>
<table style="font-size: 8px;">
    <thead>
        <tr>
            <th class="l" rowspan="2">{{ __('Account') }}</th>
            <th colspan="2" style="text-align: center;">{{ __('Opening') }}</th>
            <th colspan="2" style="text-align: center;">{{ __('Period') }}</th>
            <th colspan="2" style="text-align: center;">{{ __('Closing') }}</th>
        </tr>
        <tr><th>{{ __('Debit') }}</th><th>{{ __('Credit') }}</th><th>{{ __('Debit') }}</th><th>{{ __('Credit') }}</th><th>{{ __('Debit') }}</th><th>{{ __('Credit') }}</th></tr>
    </thead>
    <tbody>
        @foreach($trial['rows']->groupBy('class') as $class => $group)
        <tr class="section"><td colspan="7">{{ __('Class') }} {{ \App\Services\Accounting\FinancialStatements::className((int) $class) }}</td></tr>
        @foreach($group as $r)
        <tr class="item"><td>{{ $r->account->account_code }} {{ $r->account->shownName() }}</td><td class="num" style="width: 70px;">{{ $cell($r->opening_debit) }}</td><td class="num" style="width: 70px;">{{ $cell($r->opening_credit) }}</td><td class="num" style="width: 70px;">{{ $money($r->period_debit) }}</td><td class="num" style="width: 70px;">{{ $money($r->period_credit) }}</td><td class="num" style="width: 70px;">{{ $cell($r->closing_debit) }}</td><td class="num" style="width: 70px;">{{ $cell($r->closing_credit) }}</td></tr>
        @endforeach
        @endforeach
        <?php $t = $trial['totals']; ?>
        <tr class="grand"><td>{{ __('Total') }}</td><td class="num">{{ $money($t['opening_debit']) }}</td><td class="num">{{ $money($t['opening_credit']) }}</td><td class="num">{{ $money($t['debit']) }}</td><td class="num">{{ $money($t['credit']) }}</td><td class="num">{{ $money($t['closing_debit']) }}</td><td class="num">{{ $money($t['closing_credit']) }}</td></tr>
    </tbody>
</table>
</body>
</html>
