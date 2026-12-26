{{--
    A report card, of whichever kind, as App\Services\ReportCardPage has laid
    it out: $rows are its lines, each of one or more parts side by side.
    data-part is for the arranging screen, where a click on a part opens it.
--}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $card === 'nursery' ? __('Nursery Progress Report') : __('Report Card') }} — {{ $student->full_name }}</title>
    @include('admin.report-cards._style')
</head>
<body>
    {!! $bar !!}
    <div class="page">
        @if($page['watermark'] === 'yes' && $school?->logo && file_exists(public_path('storage/'.$school->logo)))
        <img class="behind" src="{{ $pdfMode ? public_path('storage/'.$school->logo) : asset('storage/'.$school->logo) }}" alt="">
        @endif
        @foreach($rows as $row)
        @if(count($row) === 1 && $row[0]['width'] === 100)
        <div class="line {{ $row[0]['frame'] ? 'box' : '' }}" data-part="{{ $row[0]['part'] }}">@include('admin.report-cards._part', ['part' => $row[0]])</div>
        @else
        @php
            // A line of hundredths, with a gap between two parts, or after the last when there is room.
            $left = 100 - array_sum(array_column($row, 'width'));
            $gaps = count($row) - 1;
        @endphp
        <table class="line beside">
            <tr>
                @foreach($row as $n => $part)
                @if($n)<td class="gap"></td>@endif
                <td class="{{ $part['frame'] ? 'box' : '' }}" style="width:{{ $part['width'] - ($left < 3 ? 1.5 * $gaps / count($row) : 0) }}%;" data-part="{{ $part['part'] }}">@include('admin.report-cards._part', ['part' => $part])</td>
                @endforeach
                @if($left >= 3)<td></td>@endif
            </tr>
        </table>
        @endif
        @endforeach
    </div>
</body>
</html>
