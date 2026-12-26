@php
    $student = $termResult->enrollment->student;
    $classSection = $termResult->enrollment->classSection;
    $term = $termResult->term;
    $labels = \App\Models\NurseryAssessment::labels();
    $counts = $card['counts'];
    $total = $card['total'];
    $rated = $total - $counts['unrated'];
    $paper = \App\Support\ReportPaper::look(\App\Support\ReportPaper::of($classSection->form));
    $inks = ['acquired' => $paper['pass'], 'developing' => $paper['progress'], 'not_yet' => $paper['soft']];
    $backUrl = request()->routeIs('parent.*')
        ? route('parent.report-cards.index', $student->id)
        : route('admin.report-cards.index', ['class_section_id' => $classSection->id, 'term_id' => $termResult->term_id]);
    $pct = fn ($n) => $rated > 0 ? (int) round($n / $rated * 100) : 0;
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('Nursery Progress Report') }} — {{ $student->full_name }}</title>
    @include('admin.report-cards._style', ['rowSpace' => $total <= 36 ? 4 : 3])
    <style>
        .legend { font-size: 9px; margin: 7px 0 2px; }
        .legend .item { margin-right: 14px; }
        table.areas { width: 100%; }
        table.areas > tbody > tr > td { width: 50%; vertical-align: top; padding-top: 6px; }
        table.areas .left { text-align: left; }
        table.areas .was { font-size: 8px; font-weight: normal; text-decoration: none; }
        .c { width: 74px; }
        .acquired { color: {{ $inks['acquired'] }}; font-weight: bold; }
        .developing { color: {{ $inks['developing'] }}; font-weight: bold; }
        .not_yet { color: {{ $inks['not_yet'] }}; font-weight: bold; }
        .big { font-size: 20px; font-weight: bold; line-height: 1; color: {{ $inks['acquired'] }}; }
        .bar { height: 8px; margin: 4px 0 5px; font-size: 0; border: 1px solid {{ $paper['line'] }}; }
        .bar span { display: inline-block; height: 7px; }
    </style>
</head>
<body>
    @unless(isset($pdfMode) && $pdfMode)
    @include('admin.report-cards._print-bar', ['title' => __('Nursery Progress Report').' — '.$student->full_name, 'print' => __('Print')])
    @endunless

    <div class="page">
        <div class="header">
            @include('admin.documents._letterhead', ['forPdf' => (bool) ($pdfMode ?? false)])
            <div class="report-title">{{ __('Nursery Progress Report') }}</div>
        </div>

        <table class="info">
            <tr>
                <td><div class="label">{{ __('Full Name') }}</div><div class="value">{{ $student->full_name }} {{ $student->other_names ?? '' }}</div></td>
                <td><div class="label">{{ __('Matricule') }}</div><div class="value">{{ $student->student_id }}</div></td>
                <td><div class="label">{{ __('Class') }}</div><div class="value">{{ $classSection->name }}</div></td>
                <td><div class="label">{{ __('Academic Year') }}</div><div class="value">{{ $termResult->enrollment->academicSession->name ?? $currentSession->name ?? '' }}</div></td>
                <td><div class="label">{{ __('Term') }}</div><div class="value">{{ $term->name }}</div></td>
                @if($student->date_of_birth)
                <td><div class="label">{{ __('Age') }}</div><div class="value">{{ (int) floor(\Carbon\Carbon::parse($student->date_of_birth)->diffInYears(\Carbon\Carbon::parse($term->end_date))) }} {{ __('yrs') }}</div></td>
                @endif
            </tr>
        </table>

        <div class="legend">
            <span class="item"><b class="acquired">{{ __('A') }}</b> {{ __('Acquired') }} — {{ __('does it alone, reliably') }}</span>
            <span class="item"><b class="developing">{{ __('IP') }}</b> {{ __('In progress') }} — {{ __('does it with help or sometimes') }}</span>
            <span class="item"><b class="not_yet">{{ __('NY') }}</b> {{ __('Not yet') }} — {{ __('not seen yet this term') }}</span>
        </div>

        {{-- Two side by side, so that the whole report fits on one sheet --}}
        <table class="areas">
            @foreach(collect($card['areas'])->values()->chunk(2) as $two)
            <tr>
                @foreach($two->values() as $side => $area)
                <td style="{{ $side ? 'padding-left:4px;' : 'padding-right:4px;' }}">
                    <table class="marks">
                        <thead>
                            <tr><th class="left">{{ $area->name }}</th><th class="c">{{ $term->name }}</th></tr>
                        </thead>
                        <tbody>
                            @foreach($area->competences as $competence)
                            @php
                                $rating = $competence->rating;
                                $was = $card['previous'][$competence->id] ?? null;
                            @endphp
                            <tr>
                                <td class="left">{{ $competence->description }}</td>
                                <td class="c {{ $rating ?? '' }}">
                                    {{ $rating ? $labels[$rating] : '—' }}
                                    @if($was && $was !== $rating && $rating)
                                        <div class="was">{{ __('was :label', ['label' => $labels[$was]]) }}</div>
                                    @endif
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </td>
                @endforeach
                @if($two->count() === 1)<td></td>@endif
            </tr>
            @endforeach
        </table>

        <table class="pair">
            <tr>
                <td style="width:38%; padding-right:4px;">
                    <div class="box">
                        <h4>{{ __('This term at a glance') }}</h4>
                        <div class="big">{{ $counts['acquired'] }}<span class="soft" style="font-size:11px;"> / {{ $rated }} {{ __('acquired') }}</span></div>
                        <div class="bar">@foreach($inks as $rating => $ink)<span style="width:{{ $pct($counts[$rating]) }}%; background:{{ $rating === 'not_yet' ? 'none' : ($rating === 'developing' ? '#f59e0b' : $ink) }}"></span>@endforeach</div>
                        <table class="stats">
                            <tr><td class="acquired">{{ __('Acquired') }}</td><td class="n">{{ $counts['acquired'] }}</td></tr>
                            <tr><td class="developing">{{ __('In progress') }}</td><td class="n">{{ $counts['developing'] }}</td></tr>
                            <tr><td class="not_yet">{{ __('Not yet') }}</td><td class="n">{{ $counts['not_yet'] }}</td></tr>
                            @if($counts['unrated'] > 0)
                            <tr><td>{{ __('Not rated') }}</td><td class="n">{{ $counts['unrated'] }}</td></tr>
                            @endif
                        </table>
                    </div>
                </td>
                <td style="width:26%; padding:0 4px;">
                    <div class="box">
                        <h4>{{ __('Attendance') }}</h4>
                        <table class="stats">
                            <tr><td>{{ __('Days present') }}</td><td class="n">{{ $termResult->days_present ?? '—' }}</td></tr>
                            <tr><td>{{ __('Days absent') }}</td><td class="n">{{ $termResult->days_absent ?? '—' }}</td></tr>
                            <tr><td>{{ __('School days') }}</td><td class="n">{{ $termResult->total_school_days ?? '—' }}</td></tr>
                        </table>
                    </div>
                </td>
                <td style="width:36%; padding-left:4px;">
                    <div class="box">
                        <h4>{{ __('How to read this report') }}</h4>
                        <p style="font-size:9px;">{{ __('Children grow at their own pace. A competence still in progress is a competence being learned, and the class teacher will keep working on it. There is no mark and no position in class at this age.') }}</p>
                    </div>
                </td>
            </tr>
        </table>

        <table class="pair">
            <tr>
                <td style="width:50%; padding-right:4px;">
                    <div class="box">
                        <h4>{{ __("Class Teacher's Remark") }}</h4>
                        <div class="remark">{{ $termResult->class_teacher_remark ?: '' }}</div>
                        @if($classSection->classTeacher)
                            <div class="soft" style="font-size:8px;">{{ $classSection->classTeacher->first_name }} {{ $classSection->classTeacher->last_name }}</div>
                        @endif
                    </div>
                </td>
                <td style="width:50%; padding-left:4px;">
                    <div class="box">
                        <h4>{{ __("Head Teacher's Remark") }}</h4>
                        <div class="remark">{{ $termResult->principal_remark ?: '' }}</div>
                    </div>
                </td>
            </tr>
        </table>

        <table class="signatures">
            <tr>
                <td style="width:33%;"><div class="sig-line">{{ __('Class Teacher') }}</div></td>
                <td style="width:34%;"><div class="sig-line">{{ __('Head Teacher') }}</div></td>
                <td style="width:33%;"><div class="sig-line">{{ __('Parent / Guardian') }}</div></td>
            </tr>
        </table>
    </div>
</body>
</html>
