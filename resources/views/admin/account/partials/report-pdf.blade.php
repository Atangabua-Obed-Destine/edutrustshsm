<!DOCTYPE html>
<html>
{{-- The filtered income or expense list as a document (TransactionReport). DomPDF: tables, no flex. --}}
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 14mm 12mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1f2937; line-height: 1.4; }
        h1 { font-size: 14px; margin: 0 0 4px; }
        h2 { font-size: 11px; margin: 14px 0 4px; color: {{ $kind === 'expense' ? '#9a3b12' : '#1f3a5f' }}; border-bottom: 1px solid #cbd5e1; padding-bottom: 2px; }
        .muted { color: #64748b; }
        table { width: 100%; border-collapse: collapse; margin-top: 4px; }
        th, td { padding: 3px 4px; text-align: left; vertical-align: top; }
        thead th { background: #f1f5f9; font-size: 8px; text-transform: uppercase; color: #475569; border-bottom: 1px solid #cbd5e1; }
        .grid tbody td { border-bottom: 1px solid #e2e8f0; }
        .grid tbody tr.total td { border-top: 1px solid #94a3b8; font-weight: bold; }
        th.right, td.right { text-align: right; white-space: nowrap; }
        .cover td.k { width: 90px; color: #64748b; }
        .warn { margin: 6px 0; border: 1px solid #fcd34d; background: #fffbeb; padding: 5px 7px; }
        .tiles td { width: 25%; border: 1px solid #e2e8f0; padding: 5px; }
        .tiles .label { font-size: 7px; text-transform: uppercase; color: #64748b; }
        .tiles .value { font-size: 12px; font-weight: bold; }
        .bar { height: 6px; background: {{ $kind === 'expense' ? '#eb6834' : '#2a78d6' }}; }
        .sign { page-break-inside: avoid; }
        .sign td { width: 33%; padding-top: 34px; text-align: center; }
        .sign div { border-top: 1px solid #94a3b8; padding-top: 3px; margin: 0 10px; }
        .foot { margin-top: 14px; font-size: 7.5px; color: #64748b; }
        .pageno { position: fixed; bottom: -10mm; left: 0; right: 0; text-align: center; font-size: 7.5px; color: #64748b; }
        .pageno:after { content: counter(page); }
    </style>
</head>
<body>
<div class="pageno">{{ __('Page') }} </div>
@include('admin.documents._letterhead')

<h1>{{ $title }}</h1>
<table class="cover">
    @foreach($cover as $k => $v)
        <tr><td class="k">{{ $k }}</td><td>{{ $v }}</td></tr>
    @endforeach
    @if($rows->isNotEmpty())
        <tr><td class="k">{{ __('Entries dated') }}</td><td>{{ format_date($rows->min('date')) }} – {{ format_date($rows->max('date')) }}</td></tr>
    @endif
</table>

@if($filtered)
    <div class="warn"><b>{{ __('This is a filtered report.') }}</b> {{ __('The figures cover only the records described above, not all the money of this period.') }}</div>
@endif

@if($rows->isEmpty())
    <p class="muted">{{ __('Nothing was recorded under these terms in this period, so there is nothing to report.') }}</p>
@else
<table class="tiles" style="margin-top: 8px;">
    <tr>
        <td><div class="label">{{ __('Total') }}</div><div class="value">{{ format_amount($total) }}</div><div class="muted">{{ $currency }}</div></td>
        <td><div class="label">{{ __('Records') }}</div><div class="value">{{ format_amount($rows->count()) }}</div></td>
        <td><div class="label">{{ __('Average entry') }}</div><div class="value">{{ format_amount($average) }}</div></td>
        <td><div class="label">{{ __('Largest single entry') }}</div><div class="value">{{ format_amount($largest->amount) }}</div><div class="muted">{{ \Illuminate\Support\Str::limit($largest->title, 30) }}</div></td>
    </tr>
</table>

@foreach([[__('By category'), __('Category'), $byCategory], [__('By payment method'), __('Payment Method'), $byMethod]] as [$heading, $what, $groups])
    <h2>{{ $heading }}</h2>
    <table class="grid">
        <thead><tr><th>{{ $what }}</th><th class="right" style="width: 55px">{{ __('Records') }}</th><th class="right" style="width: 90px">{{ __('Amount') }}</th><th class="right" style="width: 45px">{{ __('Share') }}</th><th style="width: 110px"></th></tr></thead>
        <tbody>
            @foreach($groups as $g)
                <tr><td>{{ $g['label'] }}</td><td class="right">{{ $g['count'] }}</td><td class="right">{{ format_amount($g['total']) }}</td><td class="right">{{ number_format($g['share'], 1) }}%</td><td><div class="bar" style="width: {{ max(1, $g['share']) }}%"></div></td></tr>
            @endforeach
            <tr class="total"><td>{{ __('Total') }}</td><td class="right">{{ $rows->count() }}</td><td class="right">{{ format_amount($total) }}</td><td class="right">100%</td><td></td></tr>
        </tbody>
    </table>
@endforeach

@if(count($byMonth) > 1)
    <?php $peak = max(array_column($byMonth, 'total')) ?: 1; ?>
    <h2>{{ __('Month by month') }}</h2>
    <table class="grid">
        <thead><tr><th>{{ __('Month') }}</th><th class="right" style="width: 55px">{{ __('Records') }}</th><th class="right" style="width: 90px">{{ __('Amount') }}</th><th style="width: 160px"></th></tr></thead>
        <tbody>
            @foreach($byMonth as $m)
                <tr><td>{{ $m['label'] }}</td><td class="right">{{ $m['count'] ?: '—' }}</td><td class="right">{{ $m['count'] ? format_amount($m['total']) : '—' }}</td><td>@if($m['total'] > 0)<div class="bar" style="width: {{ max(1, round($m['total'] / $peak * 100)) }}%"></div>@endif</td></tr>
            @endforeach
            <tr class="total"><td>{{ __('Total') }}</td><td class="right">{{ $rows->count() }}</td><td class="right">{{ format_amount($total) }}</td><td></td></tr>
        </tbody>
    </table>
@endif

<h2>{{ __('All records') }}</h2>
@if($shown->count() < $rows->count())
    <div class="warn">{{ __('The first :shown of :all records are listed. The totals above are for all of them; the Excel file lists every one.', ['shown' => format_amount($shown->count()), 'all' => format_amount($rows->count())]) }}</div>
@endif
<table class="grid">
    <thead><tr><th style="width: 22px">#</th><th style="width: 52px">{{ __('Date') }}</th><th>{{ __('Title') }}</th><th style="width: 95px">{{ __('Category') }}</th><th style="width: 70px">{{ __('Method') }}</th><th style="width: 60px">{{ __('Invoice ID') }}</th><th class="right" style="width: 75px">{{ __('Amount') }}</th></tr></thead>
    <tbody>
        @foreach($shown->values() as $i => $r)
            <tr><td>{{ $i + 1 }}</td><td>{{ format_date($r->date) }}</td><td>{{ $r->title }}</td><td>{{ $r->category?->title ?? '—' }}</td><td>{{ say_code($r->payment_method) }}</td><td>{{ $r->invoice_id }}</td><td class="right">{{ format_amount($r->amount) }}</td></tr>
        @endforeach
        <tr class="total"><td colspan="6">{{ __('Total') }}</td><td class="right">{{ format_amount($total) }}</td></tr>
    </tbody>
</table>
@endif

<p class="foot">{{ __('Prepared :when', ['when' => now()->format('d/m/Y H:i')]) }}@if($by) · {{ $by }}@endif · {{ __('Amounts in :currency', ['currency' => $currency]) }}. {{ __('A record corrected after this will not match this copy.') }}</p>

<table class="sign"><tr><td><div>{{ __('Prepared by') }}</div></td><td><div>{{ __('Checked by') }}</div></td><td><div>{{ __('Approved by') }}</div></td></tr></table>
</body>
</html>
