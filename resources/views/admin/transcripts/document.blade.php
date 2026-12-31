{{--
    Transcripts as App\Services\Academic\TranscriptPage has laid them out, one
    sheet each: the lines of the school's arrangement, in the report cards' own
    style and on their paper (admin.report-cards._style). data-part is for the
    arranging screen, where a click on a part opens it.
--}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $kind->name }}</title>
    @include('admin.report-cards._style')
    <style>
        @if($pdfMode)
        .page + .page { page-break-before: always; }
        @else
        .page + .page { margin-top: 12px; }
        @endif
        table.marks tfoot td { font-size: {{ $z(10) }}; border-top: 1px solid {{ $paper['line'] }}; border-bottom: 1px solid {{ $paper['line'] }}; }
        table.marks tfoot tr:first-child td { border-top: 2px solid {{ $paper['ink'] }}; }
        table.marks tfoot td.name { text-align: left; }
        table.marks th .yr { font-weight: normal; text-transform: none; }
        table.marks .coef { font-weight: normal; font-size: {{ $z(7.5) }}; color: {{ $paper['soft'] }}; text-decoration: none; }
        .none { text-align: center; font-style: italic; color: {{ $paper['soft'] }}; padding: 14px; }
    </style>
</head>
<body>
    @foreach($sheets as $sheet)
    <div class="page">
        @if($page['watermark'] === 'yes' && $school?->logo && file_exists(public_path('storage/'.$school->logo)))
        <img class="behind" src="{{ $pdfMode ? public_path('storage/'.$school->logo) : asset('storage/'.$school->logo) }}" alt="">
        @endif
        @foreach($sheet['rows'] as $row)
        @if(count($row) === 1 && $row[0]['width'] === 100)
        <div class="line {{ $row[0]['frame'] ? 'box' : '' }}" data-part="{{ $row[0]['part'] }}">@include('admin.transcripts._part', ['part' => $row[0]])</div>
        @else
        @php
            $left = 100 - array_sum(array_column($row, 'width'));
            $gaps = count($row) - 1;
        @endphp
        <table class="line beside">
            <tr>
                @foreach($row as $n => $part)
                @if($n)<td class="gap"></td>@endif
                <td class="{{ $part['frame'] ? 'box' : '' }}" style="width:{{ $part['width'] - ($left < 3 ? 1.5 * $gaps / count($row) : 0) }}%;" data-part="{{ $part['part'] }}">@include('admin.transcripts._part', ['part' => $part])</td>
                @endforeach
                @if($left >= 3)<td></td>@endif
            </tr>
        </table>
        @endif
        @endforeach
    </div>
    @endforeach
</body>
</html>
