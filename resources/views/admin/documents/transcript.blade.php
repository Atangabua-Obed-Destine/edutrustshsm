<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $kind->name }}</title>
    {{-- A transcript (App\Services\Academic\Transcript), one per page, in its own language.
         DomPDF: tables only. --}}
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #111827; }
        .page { page-break-after: always; }
        .page:last-child { page-break-after: auto; }
        .title { text-align: center; font-size: 13px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; margin: 10px 0 2px; }
        .exam { text-align: center; font-size: 10px; color: #374151; margin-bottom: 8px; }
        table { width: 100%; border-collapse: collapse; }
        table.bio td { padding: 2px 6px; border-bottom: 1px solid #f3f4f6; }
        .label { color: #6b7280; width: 17%; }
        table.marks { margin-top: 8px; }
        table.marks th { background: #f3f4f6; font-size: 8px; padding: 4px 3px; border: 1px solid #d1d5db; color: #374151; text-align: center; }
        table.marks th.subject { text-align: left; }
        table.marks td { padding: 3px; border: 1px solid #e5e7eb; text-align: center; }
        table.marks td.subject { text-align: left; }
        .coef { color: #9ca3af; font-size: 7.5px; }
        .low { text-decoration: underline; }
        tr.sum td { background: #fafafa; font-weight: bold; }
        tr.sum td.subject { font-weight: bold; }
        .note { font-size: 8px; color: #6b7280; margin-top: 6px; line-height: 1.5; }
        .empty { text-align: center; color: #9ca3af; padding: 20px; font-style: italic; }
        .sign { margin-top: 26px; }
    </style>
</head>
<body>
@foreach($pages as $page)
@php
    $student = $page['student'];
    $years = $page['years'];
    $mark = fn ($v) => $v === null ? '—' : number_format((float) $v, 2);
@endphp
<div class="page">
    @include('admin.documents._letterhead', ['school' => $school])

    <div class="title">{{ $kind->name }}</div>
    @if($kind->exam_name)
        <div class="exam">{{ __('Prepared for: :exam', ['exam' => $kind->exam_name]) }}</div>
    @endif

    <table class="bio">
        <tr>
            <td class="label">{{ __('Name') }}</td>
            <td style="width:33%;"><strong>{{ $student->full_name }}</strong></td>
            <td class="label">{{ __('Student ID') }}</td>
            <td>{{ $student->student_id }}</td>
        </tr>
        <tr>
            <td class="label">{{ __('Date of Birth') }}</td>
            <td>{{ $student->date_of_birth?->translatedFormat('j F Y') ?? '—' }}@if($student->place_of_birth), {{ $student->place_of_birth }}@endif</td>
            <td class="label">{{ __('Gender') }}</td>
            <td>{{ $student->gender ? __(ucfirst($student->gender)) : '—' }}</td>
        </tr>
        <tr>
            <td class="label">{{ __('Admitted') }}</td>
            <td>{{ $student->admission_date?->translatedFormat('j F Y') ?? '—' }}</td>
            <td class="label">{{ $kind->series_label ?: __('Stream') }}</td>
            <td>{{ $page['series'] ?? '—' }}</td>
        </tr>
    </table>

    @if($years === [])
        <div class="empty">{{ __('This student has no year in the classes this transcript covers.') }}</div>
    @else
        <table class="marks">
            <thead>
                <tr>
                    <th class="subject" style="width:24%;">{{ __('Subject') }}</th>
                    @foreach($years as $year)
                        <th>{{ $year['form'] ?? $year['class'] }}<br><span style="font-weight:normal;">{{ $year['session'] }}</span></th>
                    @endforeach
                    <th>{{ __('Overall') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($page['subjects'] as $subject)
                    <tr>
                        <td class="subject">{{ $subject['name'] }}</td>
                        @foreach($years as $i => $year)
                            @php $m = $subject['marks'][$i] ?? null; $c = $subject['coefficients'][$i] ?? null; @endphp
                            <td>
                                <span class="{{ $m !== null && $m < $page['pass_mark'] ? 'low' : '' }}">{{ $mark($m) }}</span>
                                @if($m !== null && $c)<span class="coef"> ×{{ rtrim(rtrim(number_format($c, 1, '.', ''), '0'), '.') }}</span>@endif
                            </td>
                        @endforeach
                        <td><strong>{{ $mark($subject['overall']) }}</strong></td>
                    </tr>
                @empty
                    <tr><td class="subject" colspan="{{ count($years) + 2 }}" style="text-align:center; color:#9ca3af; font-style:italic;">{{ __('No subject marks are on record for these years.') }}</td></tr>
                @endforelse

                <tr class="sum">
                    <td class="subject">{{ __('Year average') }}</td>
                    @foreach($years as $year)
                        <td>{{ $mark($year['average']) }}@if($year['so_far'])*@endif</td>
                    @endforeach
                    <td></td>
                </tr>
                <tr class="sum">
                    <td class="subject">{{ __('Rank') }}</td>
                    @foreach($years as $year)
                        <td>{{ $year['rank'] ? $year['rank'].($year['of'] ? ' / '.$year['of'] : '') : '—' }}</td>
                    @endforeach
                    <td></td>
                </tr>
                <tr class="sum">
                    <td class="subject">{{ __('Days absent') }}</td>
                    @foreach($years as $year)
                        <td>{{ $year['absent'] ?? '—' }}</td>
                    @endforeach
                    <td></td>
                </tr>
                <tr class="sum">
                    <td class="subject">{{ __('Decision') }}</td>
                    @foreach($years as $year)
                        <td>{{ $year['decision'] ?? '—' }}</td>
                    @endforeach
                    <td></td>
                </tr>
            </tbody>
        </table>

        <div class="note">
            {{ __('Marks are out of :max. A subject\'s mark for a year is the mean of its term marks; underlined marks are below the pass mark of :pass. ×2 is the subject\'s coefficient that year.', ['max' => $page['out_of'], 'pass' => rtrim(rtrim(number_format($page['pass_mark'], 2, '.', ''), '0'), '.')]) }}
            @if($page['unfinished'])
                <br>* {{ __('The year is not over: the average of the terms so far.') }}
            @endif
            @if($kind->footer_note)
                <br>{{ $kind->footer_note }}
            @endif
        </div>
    @endif

    <table class="sign">
        <tr>
            <td style="width:60%; font-size:8.5px; color:#6b7280; vertical-align:bottom;">
                {{ __('Issued on :date. Certified true record of the results held in the school register.', ['date' => now()->translatedFormat('j F Y')]) }}
            </td>
            <td style="text-align:center;">
                <div style="border-top:1px solid #374151; padding-top:4px; font-size:10px;">{{ __('The Principal') }}</div>
            </td>
        </tr>
    </table>

    @include('admin.documents._issued', ['issued' => $page['issued']])
</div>
@endforeach
</body>
</html>
