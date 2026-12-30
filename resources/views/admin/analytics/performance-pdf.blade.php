<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('Performance') }} — {{ $of->scopeLine() }}</title>
    <style>
        @page { margin: 16mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1f2937; line-height: 1.45; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        h2 { font-size: 11px; margin: 14px 0 5px; text-transform: uppercase; letter-spacing: 0.5px; color: #475569; border-bottom: 1px solid #cbd5e1; padding-bottom: 3px; }
        h3 { font-size: 10px; margin: 8px 0 2px; }
        .muted { color: #64748b; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 3px 4px; text-align: left; vertical-align: top; }
        thead th { background: #f1f5f9; font-size: 8px; text-transform: uppercase; color: #475569; border-bottom: 1px solid #cbd5e1; }
        tbody td { border-bottom: 1px solid #e2e8f0; }
        .right { text-align: right; }
        .stats td { border: 1px solid #e2e8f0; text-align: center; }
        .stats .label { font-size: 8px; text-transform: uppercase; color: #64748b; }
        .stats .value { font-size: 13px; font-weight: bold; }
        .good { color: #047857; }
        .bad { color: #b91c1c; }
        .warn { color: #b45309; }
        .foot { margin-top: 20px; font-size: 8px; color: #94a3b8; text-align: center; }
    </style>
</head>
<body>
<?php
    $fmt = fn ($v, $d = 2) => $v === null ? '—' : number_format((float) $v, $d);
    $rate = fn ($v) => $v === null ? '—' : $v.'%';
    $signed = fn ($v) => $v === null ? '—' : ($v > 0 ? '+' : '').number_format((float) $v, 2);
    $h = $of->headline();
?>

@include('admin.documents._letterhead', ['school' => $school])

<h1>{{ __('Performance') }}</h1>
<div class="muted">{{ $of->scopeLine() }} · {{ __('Pass mark :mark', ['mark' => $fmt($of->passMark, 1)]) }} · {{ __('Printed on :date', ['date' => now()->format('d/m/Y H:i')]) }}</div>

<table class="stats" style="margin-top: 8px;">
    <tr>
        <td><div class="label">{{ __('Students') }}</div><div class="value">{{ $h['students'] }} / {{ $h['enrolled'] }}</div></td>
        <td><div class="label">{{ __('Average') }}</div><div class="value">{{ $fmt($h['avg']) }}</div></td>
        <td><div class="label">{{ __('Pass rate') }}</div><div class="value">{{ $rate($h['rate']) }}</div></td>
        <td><div class="label">{{ __('Marks entered') }}</div><div class="value">{{ $h['marks'] }} / {{ $h['expected'] }}</div></td>
        <td><div class="label">{{ __('Boys') }}</div><div class="value">{{ $fmt($h['m']['avg']) }}</div></td>
        <td><div class="label">{{ __('Girls') }}</div><div class="value">{{ $fmt($h['f']['avg']) }}</div></td>
    </tr>
</table>
@if($of->nurserySections()->isNotEmpty())
    <p class="muted">{{ __('Nursery classes are rated by competence, not marked, so they are not in these figures: :classes.', ['classes' => $of->nurserySections()->pluck('name')->implode(', ')]) }}</p>
@endif

<h2>{{ __('Findings') }}</h2>
@forelse($findings as $finding)
    <h3 class="{{ $finding['tone'] }}">{{ $finding['title'] }} ({{ $finding['lines']->count() }})</h3>
    <div class="muted">{{ $finding['about'] }}</div>
    <table>
        <tbody>
            @foreach($finding['lines']->take(25) as $line)
                <tr><td>{{ $line['text'] }}</td></tr>
            @endforeach
            @if($finding['lines']->count() > 25)
                <tr><td class="muted">{{ __('and :n more', ['n' => $finding['lines']->count() - 25]) }}</td></tr>
            @endif
        </tbody>
    </table>
@empty
    <p>{{ __('Nothing stands out in these marks.') }}</p>
@endforelse

<h2>{{ __('Classes') }}</h2>
<table>
    <thead><tr><th>{{ __('Class') }}</th><th class="right">{{ __('Students') }}</th><th class="right">{{ __('Average') }}</th><th class="right">{{ __('Pass rate') }}</th><th class="right">{{ __('Highest') }}</th><th class="right">{{ __('Lowest') }}</th><th class="right">{{ __('Boys') }}</th><th class="right">{{ __('Girls') }}</th><th>{{ __('Best') }}</th></tr></thead>
    <tbody>
        @foreach($of->classes() as $c)
            <tr><td>{{ $c->name }}</td><td class="right">{{ $c->students }}</td><td class="right">{{ $fmt($c->avg) }}</td><td class="right">{{ $rate($c->rate) }}</td><td class="right">{{ $fmt($c->high) }}</td><td class="right">{{ $fmt($c->low) }}</td><td class="right">{{ $fmt($c->m['avg']) }}</td><td class="right">{{ $fmt($c->f['avg']) }}</td><td>{{ $c->best }}</td></tr>
        @endforeach
    </tbody>
</table>

<h2>{{ __('Subjects') }}</h2>
<table>
    <thead><tr><th>{{ __('Class') }}</th><th>{{ __('Subject') }}</th><th>{{ __('Teacher') }}</th><th class="right">{{ __('Marks') }}</th><th class="right">{{ __('Average') }}</th><th class="right">{{ __('Pass rate') }}</th><th class="right">{{ __('Against') }}</th><th class="right">{{ __('Boys') }}</th><th class="right">{{ __('Girls') }}</th></tr></thead>
    <tbody>
        @foreach($of->subjects() as $c)
            <tr><td>{{ $c->section_name }}</td><td>{{ $c->subject_name }}</td><td>{{ $c->teacher['name'] ?? '—' }}</td><td class="right">{{ $c->n }} / {{ $c->expected }}</td><td class="right">{{ $fmt($c->avg) }}</td><td class="right">{{ $rate($c->rate) }}</td><td class="right">{{ $signed($c->against) }}</td><td class="right">{{ $fmt($c->m['avg']) }}</td><td class="right">{{ $fmt($c->f['avg']) }}</td></tr>
        @endforeach
    </tbody>
</table>

<h2>{{ __('Teachers') }}</h2>
<table>
    <thead><tr><th>{{ __('Teacher') }}</th><th>{{ __('Teaches') }}</th><th class="right">{{ __('Marks') }}</th><th class="right">{{ __('Average') }}</th><th class="right">{{ __('Pass rate') }}</th><th class="right">{{ __('Against') }}</th></tr></thead>
    <tbody>
        @forelse($of->teachers() as $t)
            <tr><td>{{ $t->name }}</td><td>{{ implode(', ', $t->taught) }}</td><td class="right">{{ $t->n }}</td><td class="right">{{ $fmt($t->avg) }}</td><td class="right">{{ $rate($t->rate) }}</td><td class="right">{{ $signed($t->against) }}</td></tr>
        @empty
            <tr><td colspan="6" class="muted">{{ __('Nobody is assigned to these subjects in Who Teaches What.') }}</td></tr>
        @endforelse
    </tbody>
</table>

<h2>{{ __('Students who need help') }}</h2>
<table>
    <thead><tr><th>{{ __('Student') }}</th><th>{{ __('Class') }}</th><th class="right">{{ __('Average') }}</th><th>{{ __('Why') }}</th></tr></thead>
    <tbody>
        @forelse($atRisk as $s)
            <tr><td>{{ $s->name }}</td><td>{{ $s->section_name }}</td><td class="right">{{ $fmt($s->avg) }}</td><td>{{ implode(', ', $s->reasons) }}</td></tr>
        @empty
            <tr><td colspan="4" class="muted">{{ __('Nobody in this list.') }}</td></tr>
        @endforelse
    </tbody>
</table>

@if($followUps->isNotEmpty())
    <h2>{{ __('Open follow-ups') }}</h2>
    <table>
        <thead><tr><th>{{ __('About') }}</th><th>{{ __('Action') }}</th><th>{{ __('Who') }}</th><th>{{ __('By') }}</th></tr></thead>
        <tbody>
            @foreach($followUps as $f)
                <tr><td>{{ $f->aboutLabel() }}<div class="muted">{{ $f->reason }}</div></td><td>{{ $f->actionLabel() }}</td><td>{{ $f->assignee?->full_name ?? '—' }}</td><td>{{ $f->due_on?->format('d/m/Y') ?? '—' }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endif

<div class="foot">{{ __('Read from the marks at every stage, published or not. Figures may differ from the report cards until every sheet is published.') }}</div>
</body>
</html>
