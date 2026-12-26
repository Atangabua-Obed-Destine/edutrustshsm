@php
    $student = $termResult->enrollment->student;
    $classSection = $termResult->enrollment->classSection;
    $term = $termResult->term;
    $paper = \App\Support\ReportPaper::look(\App\Support\ReportPaper::of($classSection->form));
    $ofPrimary = $classSection->form->school_level === 'nursery_primary';
    $conductLabels = ['excellent' => __('Excellent'), 'very_good' => __('Very good'), 'good' => __('Good'), 'fair' => __('Fair'), 'poor' => __('Poor')];
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('Report Card') }} — {{ $termResult->enrollment->student->full_name }}</title>
    {{-- A child with few subjects has room to spare; one with many still gets a single sheet. --}}
    @include('admin.report-cards._style', ['rowSpace' => match (true) { $termResult->subjectResults->count() <= 12 => 5, $termResult->subjectResults->count() <= 15 => 4, default => 3 }])
</head>
<body>
    @unless(isset($pdfMode) && $pdfMode)
    @include('admin.report-cards._print-bar', [
        'title' => __('Report Card Preview').' — '.$student->full_name,
        'print' => __('Print Report Card'),
        'backUrl' => request()->routeIs('parent.*') ? route('parent.report-cards.index', $student->id)
            : route('admin.report-cards.index', ['class_section_id' => $classSection->id, 'term_id' => $termResult->term_id]),
    ])
    @endunless

    <div class="page">
        {{-- Header --}}
        <div class="header">
            @include('admin.documents._letterhead', ['forPdf' => (bool) ($pdfMode ?? false)])
            <div class="report-title">{{ __('Term Report Card') }}</div>
        </div>

        <table class="info">
            <tr>
                <td><div class="label">{{ __('Full Name') }}</div><div class="value">{{ $student->full_name }} {{ $student->other_names ?? '' }}</div></td>
                <td><div class="label">{{ __('Matricule') }}</div><div class="value">{{ $student->student_id }}</div></td>
                <td><div class="label">{{ __('Class') }}</div><div class="value">{{ $classSection->name }}</div></td>
                <td><div class="label">{{ __('Academic Year') }}</div><div class="value">{{ $termResult->enrollment->academicSession->name ?? $currentSession->name ?? '' }}</div></td>
                <td><div class="label">{{ __('Term') }}</div><div class="value">{{ $term->name }}</div></td>
            </tr>
        </table>

        {{-- Marks Table --}}
        @php
            $subjectResults = $termResult->subjectResults->sortBy(fn ($r) => $r->subject->name);
            $seqCount = $sequences->count();
            if ($seqCount === 0) $seqCount = 2; // fallback

            // Every subject weighted the same means the coefficient says
            // nothing, so the column, its total and the weighted score come
            // off the card. True of a primary class, where all coefficients
            // are 1, and of any secondary class that chooses not to weight.
            // Read from what is being printed rather than from the school
            // level, so it is right either way.
            $weighted = $subjectResults->contains(fn ($sr) => (float) $sr->coefficient !== 1.0);

            $outOf = $termResult->outOf();
            $passMark = $termResult->passMark();
            // A pupil with no marks has no average: not 0, and not a failure.
            $hasAverage = $termResult->term_average !== null;
        @endphp
        <table class="marks">
            <thead>
                <tr>
                    <th style="width:28px;">{{ __('S/N') }}</th>
                    <th class="left">{{ __('Subject') }}</th>
                    @foreach($sequences as $seq)
                    <th>{{ $seq->name }}</th>
                    @endforeach
                    @if($sequences->isEmpty())
                    <th>{{ __('Seq 1') }}</th>
                    <th>{{ __('Seq 2') }}</th>
                    @endif
                    @if($weighted)
                    <th>{{ __('Coeff') }}</th>
                    <th>{{ __('Total') }}</th>
                    @endif
                    <th>{{ __('Average') }}</th>
                    <th>{{ __('Rank') }}</th>
                    <th class="left">{{ __("Teacher's Name") }}</th>
                    <th class="left">{{ __('Remark') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($subjectResults->values() as $i => $sr)
                @php
                    $avg = $sr->term_average;
                    $absentSeqs = $sr->resolved_weights['absent'] ?? [];
                    $absentThroughout = $sr->grade === 'ABS';
                    $isFail = $avg !== null && $avg < $passMark;
                    // Get remark from GradeScale description
                    $remark = '-';
                    if ($absentThroughout) {
                        $remark = __('Absent');
                    } elseif ($avg !== null) {
                        $remark = \App\Support\StockName::show($sr->remark ?? \App\Models\GradeScale::getGrade((float) $avg)?->description) ?? '-';
                    }
                @endphp
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td class="left" style="font-weight:bold;">{{ $sr->subject->name }}</td>
                    @foreach($sequences as $sIdx => $seq)
                    @php
                        // By sequence, not by position: a term may have more than three.
                        $kept = (array) $sr->sequence_scores;
                        $seqVal = array_key_exists($seq->id, $kept) ? $kept[$seq->id] : ($kept === [] ? $sr->{'sequence_' . ($sIdx + 1) . '_score'} : null);
                    @endphp
                    @if($absentThroughout || in_array($seq->id, $absentSeqs))
                    <td class="fail" title="{{ __('Absent') }}">{{ __('ABS') }}</td>
                    @else
                    <td class="{{ $seqVal !== null && $seqVal < $passMark ? 'fail' : '' }}">
                        {{ $seqVal !== null ? \App\Models\SchoolSetting::writeMark($seqVal) : '-' }}
                    </td>
                    @endif
                    @endforeach
                    @if($sequences->isEmpty())
                    <td>{{ $sr->sequence_1_score !== null ? rtrim(rtrim(number_format($sr->sequence_1_score, 2, '.', ''), '0'), '.') : '-' }}</td>
                    <td>{{ $sr->sequence_2_score !== null ? rtrim(rtrim(number_format($sr->sequence_2_score, 2, '.', ''), '0'), '.') : '-' }}</td>
                    @endif
                    @if($weighted)
                    <td>{{ number_format($sr->coefficient, 1) }}</td>
                    <td>{{ $sr->weighted_score !== null ? number_format($sr->weighted_score, 2) : '-' }}</td>
                    @endif
                    <td class="{{ $isFail || $absentThroughout ? 'fail' : ($avg === null ? '' : 'pass') }}">
                        {{ $absentThroughout ? __('ABS') : ($avg !== null ? number_format($avg, 2) : '-') }}
                    </td>
                    <td style="font-weight:bold;">
                        @if($sr->subject_rank)
                            {{ $sr->subject_rank }}<span class="soft">/{{ $sr->subject_total_students }}</span>
                        @else - @endif
                    </td>
                    <td class="left small">{{ $sr->teacher_name ?? '-' }}</td>
                    <td class="left small {{ $isFail || $absentThroughout ? 'failed' : '' }}">{{ $remark }}</td>
                </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="2" style="text-align:right;">{{ __('TOTAL') }}</td>
                    <td colspan="{{ $sequences->count() ?: 2 }}"></td>
                    @if($weighted)
                    <td>{{ number_format($termResult->total_coefficient, 1) }}</td>
                    <td>{{ number_format($termResult->total_weighted_score, 2) }}</td>
                    @endif
                    <td class="{{ ! $hasAverage ? '' : ($termResult->term_average < $passMark ? 'fail' : 'pass') }}">
                        {{ $hasAverage ? number_format($termResult->term_average, 2).'/'.$outOf : '-' }}
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
            </tfoot>
        </table>

        {{-- How the child did, beside how the class did --}}
        <table class="pair">
            <tr>
                <td style="width:50%; padding-right:5px;">
                    <div class="box">
                        <h4>{{ __('Student Performance') }}</h4>
                        <table class="stats">
                            <tr><td>{{ __('Term Average') }}</td><td class="n"><span class="{{ ! $hasAverage ? '' : ($termResult->term_average < $passMark ? 'fail' : 'pass') }}">{{ $hasAverage ? number_format($termResult->term_average, 2).' / '.$outOf : '-' }}</span></td></tr>
                            <tr><td>{{ __('Overall Grade') }}</td><td class="n">{{ $termResult->overall_grade }}</td></tr>
                            <tr><td>{{ __('Class Rank') }}</td><td class="n">{{ $termResult->class_rank ?? '-' }}<span class="soft"> / {{ $termResult->total_students }}</span></td></tr>
                            @if($weighted)
                            <tr><td>{{ __('Total Weighted Score') }}</td><td class="n">{{ number_format($termResult->total_weighted_score, 2) }}</td></tr>
                            <tr><td>{{ __('Total Coefficient') }}</td><td class="n">{{ number_format($termResult->total_coefficient, 1) }}</td></tr>
                            @else
                            <tr><td>{{ __('Subjects') }}</td><td class="n">{{ $subjectResults->count() }}</td></tr>
                            @endif
                        </table>
                    </div>
                </td>
                <td style="width:50%; padding-left:5px;">
                    <div class="box">
                        <h4>{{ __('Class Statistics') }}</h4>
                        <table class="stats">
                            <tr><td>{{ __('Class Average') }}</td><td class="n">{{ $termResult->class_average === null ? '—' : number_format($termResult->class_average, 2) }} / {{ $outOf }}</td></tr>
                            <tr><td>{{ __('Highest Average') }}</td><td class="n">{{ $termResult->highest_average === null ? '—' : number_format($termResult->highest_average, 2) }}</td></tr>
                            <tr><td>{{ __('Lowest Average') }}</td><td class="n">{{ $termResult->lowest_average === null ? '—' : number_format($termResult->lowest_average, 2) }}</td></tr>
                            <tr><td>{{ __('Days Present / Total') }}</td><td class="n">{{ $termResult->days_present ?? 0 }} / {{ $termResult->total_school_days ?? 0 }}</td></tr>
                            <tr><td>{{ __('Days Absent') }}</td><td class="n"><span class="{{ ($termResult->days_absent ?? 0) > 5 ? 'failed' : '' }}">{{ $termResult->days_absent ?? 0 }}</span></td></tr>
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        {{-- Decision --}}
        @php
            $passed = (float) $termResult->term_average >= $passMark;
            $markLabel = \App\Models\SchoolSetting::writeMark($passMark).'/'.$outOf;
        @endphp
        @if($hasAverage)
        <div class="decision {{ $passed ? 'yes' : 'no' }}">
            {{ $passed ? __('PASS — Average at or above :mark', ['mark' => $markLabel]) : __('BELOW PASS MARK — Average below :mark', ['mark' => $markLabel]) }}
        </div>
        @else
        <div class="decision">{{ __('No marks this term, so no average and no rank.') }}</div>
        @endif

        {{-- The class council's decision, once the council has concluded. --}}
        @php
            $council = $termResult->councilEntry;
            $conduct = $termResult->conduct ?: $council?->conduct;
        @endphp
        @if($council && $council->award !== \App\Models\ClassCouncilEntry::NONE)
        <div class="decision {{ in_array($council->award, [\App\Models\ClassCouncilEntry::WORK_WARNING, \App\Models\ClassCouncilEntry::CONDUCT_WARNING], true) ? 'no' : 'yes' }}" style="margin-top:5px;">
            {{ __('Class council: :decision', ['decision' => $council->awardLabel()]) }}
        </div>
        @endif

        {{-- Remarks: room to write by hand where nothing was typed --}}
        <table class="pair">
            <tr>
                <td style="width:50%; padding-right:5px;">
                    <div class="box">
                        <h4>{{ __("Class Teacher's Remark") }}</h4>
                        <div class="remark">{{ $termResult->class_teacher_remark }}</div>
                        @if($classSection->classTeacher)
                        <div class="soft" style="font-size:8px;">{{ $classSection->classTeacher->full_name }}</div>
                        @endif
                    </div>
                </td>
                <td style="width:50%; padding-left:5px;">
                    <div class="box">
                        <h4>{{ __('Conduct & Discipline') }}</h4>
                        <div class="remark">{{ $conduct ? ($conductLabels[$conduct] ?? $conduct) : '' }}</div>
                    </div>
                </td>
            </tr>
        </table>
        <div class="box" style="margin-top:8px;">
            <h4>{{ $ofPrimary ? __("Head Teacher's Remark") : __("Principal's Remark") }}</h4>
            <div class="remark">{{ $termResult->principal_remark }}</div>
        </div>

        <table class="signatures">
            <tr>
                <td style="width:50%;"><div class="sig-line">{{ __("Class Teacher's Signature & Date") }}</div></td>
                <td style="width:50%;"><div class="sig-line">{{ $ofPrimary ? __("Head Teacher's Signature & Stamp") : __("Principal's Signature & Stamp") }}</div></td>
            </tr>
        </table>
    </div>
</body>
</html>
