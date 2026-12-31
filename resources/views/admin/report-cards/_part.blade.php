{{-- One part of a report card ($part, with what it `says`). Tables only: DomPDF lays out neither flex nor grid. --}}
@php
    $says = $part['says'];
    $choice = $part['choices'];
    $heading = $part['heading'] && $part['title'] !== null && ! in_array($part['part'], ['title', 'next_term', 'printed_on'], true);
    $align = ['left' => 'left', 'middle' => 'center', 'right' => 'right'][$choice['side'] ?? 'left'] ?? 'left';
    $room = 'min-height:'.$z((int) ($choice['room'] ?? 0)).';';
@endphp
@if($heading)<h4>{{ $part['title'] }}</h4>@endif
@switch($part['part'])
    @case('letterhead')
        @if($choice['head'] === 'space')
        <div style="height:{{ $choice['room'] }}mm;"></div>
        @else
        <div class="header">@include('admin.documents._letterhead', ['forPdf' => $pdfMode])</div>
        @endif
        @break

    @case('title')
        <div style="text-align:{{ $align }};">
            <div class="report-title">{{ $part['title'] }}@if($says['under'])<div class="under">{{ implode('  ·  ', $says['under']) }}</div>@endif</div>
        </div>
        @break

    @case('student')
        @php
            $photo = $says['photo'] || $says['photo_place'];
            $right = $choice['photo_side'] === 'right';
        @endphp
        <table class="student">
            <tr>
                @if($photo && ! $right)<td class="photo">@if($says['photo'])<img src="{{ $says['photo'] }}" alt="">@else<div class="place">{{ __('Photo') }}</div>@endif</td>@endif
                <td>
                    @if($choice['look'] === 'above')
                    <table class="info">
                        @foreach($says['cells'] as $line)
                        <tr>
                            @foreach($line as [$label, $answer])
                            <td @if(count($says['cells']) > 1) style="width:{{ round(100 / (int) $choice['columns'], 2) }}%;" @endif><div class="label">{{ $label }}</div><div class="value">{{ $answer }}</div></td>
                            @endforeach
                            @for($i = count($line); count($says['cells']) > 1 && $i < (int) $choice['columns']; $i++)<td></td>@endfor
                        </tr>
                        @endforeach
                    </table>
                    @else
                    <table class="answers">
                        <tr>
                            @foreach($says['cells'] as $column)
                            <td style="width:{{ round(100 / count($says['cells']), 2) }}%;">
                                @foreach($column as [$label, $answer])
                                <div>{{ $label }} : <b>{{ $answer }}</b></div>
                                @endforeach
                            </td>
                            @endforeach
                        </tr>
                    </table>
                    @endif
                </td>
                @if($photo && $right)<td class="photo">@if($says['photo'])<img src="{{ $says['photo'] }}" alt="">@else<div class="place">{{ __('Photo') }}</div>@endif</td>@endif
            </tr>
        </table>
        @break

    @case('subjects')
        @php
            $wide = collect($says['columns'])->pluck('width', 'item');
            $lined = $wide->has('competences');
        @endphp
        <table class="marks {{ $lined ? 'lined' : '' }}">
            <thead>
                <tr>
                    @foreach($says['columns'] as $c)
                    <th class="{{ $c['left'] ? 'left' : '' }}" style="width:{{ $c['width'] }}%;">{{ $c['say'] }}@if(! empty($c['out']))<br>/{{ $c['out'] }}@endif</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($says['rows'] as $row)
                <tr>
                    @foreach($row as $k => $cell)
                    @if($says['columns'][$k]['item'] === 'mark')
                    @elseif(isset($cell['lines']) && count($cell['lines']) === 1)
                    <td class="left">{{ $cell['lines'][0][0] }}</td>
                    <td class="{{ $cell['lines'][0][2] }}">{{ $cell['lines'][0][1] }}</td>
                    @elseif(isset($cell['lines']))
                    {{-- What was assessed and its mark, a line for each sequence, in one cell: a subject is never cut between two sides. --}}
                    <td class="holds" colspan="2">
                        <table class="lines">
                            @foreach($cell['lines'] as $i => [$what, $mark, $how])
                            <tr class="{{ $i ? '' : 'first' }}">
                                <td class="left">{{ $what }}&nbsp;</td>
                                <td class="n" style="width:{{ round($wide['mark'] * 100 / ($wide['competences'] + $wide['mark']), 2) }}%;"><span class="{{ $how }}">{{ $mark }}</span></td>
                            </tr>
                            @endforeach
                        </table>
                    </td>
                    @elseif($cell[1] === 'name')
                    <td class="left name">{{ $cell[0] }}@if($cell[2])<div class="by">{{ $cell[2] }}</div>@endif</td>
                    @else
                    <td class="{{ $says['columns'][$k]['left'] ? 'left' : '' }} {{ $cell[1] }}" @if($cell[0] === __('ABS')) title="{{ __('Absent') }}" @endif>{{ $cell[0] }}@if(! empty($cell[2]))<span class="soft">{{ $cell[2] }}</span>@endif</td>
                    @endif
                    @endforeach
                </tr>
                @endforeach
            </tbody>
            @if($says['total'])
            <tfoot>
                <tr>
                    @if($says['before'])<td colspan="{{ $says['before'] }}" style="text-align:right;">{{ __('TOTAL') }}</td>@endif
                    @foreach($says['total'] as [$sum, $how])
                    <td class="{{ $how }}">{{ $sum }}</td>
                    @endforeach
                </tr>
            </tfoot>
            @endif
        </table>
        @break

    @case('performance')
    @case('class')
    @case('discipline')
    @case('attendance')
        <table class="stats">
            @for($i = 0; $i < count($says['pairs'][0]); $i++)
            <tr>
                @foreach($says['pairs'] as $n => $column)
                @if($n)<td class="between"></td>@endif
                @isset($column[$i])
                <td>{{ $column[$i][0] }}</td><td class="n"><span class="{{ $column[$i][2] }}">{{ $column[$i][1] }}</span></td>
                @else
                <td></td><td></td>
                @endisset
                @endforeach
            </tr>
            @endfor
        </table>
        @break

    @case('scale')
        <table class="scale">
            <tr>
                @foreach($says['levels'] as $level => [$short, $long])
                <td class="{{ $says['reached'] === $level ? 'is' : '' }}"><b>{{ $short }}</b><div>{{ $long }}</div></td>
                @endforeach
            </tr>
        </table>
        @break

    @case('letters')
        <p class="tiny">@foreach($says['levels'] as [$short, $long])<b>{{ $short }}</b> : {{ $long }}@if(! $loop->last) &nbsp;·&nbsp; @endif @endforeach</p>
        @break

    @case('decision')
    @case('council')
        <div class="decision {{ $says['class'] }}">{{ $says['text'] }}</div>
        @break

    @case('teacher_remark')
    @case('conduct')
    @case('head_remark')
        {{-- Room to write by hand where nothing was typed --}}
        <div class="remark" style="{{ $room }}">@foreach($says['lines'] as [$label, $text, $how])<div class="{{ $how === 'by' ? 'soft tiny' : '' }}">@if($label !== '')<b>{{ $label }} :</b> @endif<span class="{{ $how === 'failed' ? 'failed' : '' }}">{{ $text }}</span></div>@endforeach</div>
        @break

    @case('signatures')
        <table class="signatures">
            <tr>
                @foreach($says['places'] as [$label, $name])
                <td style="width:{{ round(100 / count($says['places']), 2) }}%;"><div class="sig-line" style="margin-top:{{ $z((int) $choice['room']) }};">{{ $label }}@if($name)<br><b>{{ $name }}</b>@endif</div></td>
                @endforeach
            </tr>
        </table>
        @break

    @case('next_term')
    @case('printed_on')
        <p class="{{ $part['part'] === 'printed_on' ? 'tiny' : '' }}">{{ $part['title'] }} : <b>{{ $says['text'] }}</b></p>
        @break

    @case('issued')
        @include('admin.documents._issued', ['issued' => $says['issued']])
        @break

    @case('rating_key')
        <div class="key">
            <span class="item"><b class="acquired">{{ __('A') }}</b> {{ __('Acquired') }} — {{ __('does it alone, reliably') }}</span>
            <span class="item"><b class="developing">{{ __('IP') }}</b> {{ __('In progress') }} — {{ __('does it with help or sometimes') }}</span>
            <span class="item"><b class="not_yet">{{ __('NY') }}</b> {{ __('Not yet') }} — {{ __('not seen yet this term') }}</span>
        </div>
        @break

    @case('areas')
        @php
            $labels = \App\Models\NurseryAssessment::labels();
            $across = (int) $choice['columns'];
        @endphp
        <table class="areas">
            @foreach(collect($facts['nursery']['areas'])->values()->chunk($across) as $beside)
            <tr>
                @foreach($beside->values() as $side => $area)
                <td style="width:{{ 100 / $across }}%; {{ $across === 1 ? '' : ($side ? 'padding-left:4px;' : 'padding-right:4px;') }}">
                    <table class="marks">
                        <thead>
                            <tr><th class="left" style="width:71%;">{{ $area->name }}</th><th class="c" style="width:29%;">{{ $term->name }}</th></tr>
                        </thead>
                        <tbody>
                            @foreach($area->competences as $competence)
                            @php
                                $rating = $competence->rating;
                                $was = $facts['nursery']['previous'][$competence->id] ?? null;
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
                @if($beside->count() < $across)<td></td>@endif
            </tr>
            @endforeach
        </table>
        @break

    @case('glance')
        @php
            $counts = $facts['nursery']['counts'];
            $rated = $facts['nursery']['total'] - $counts['unrated'];
        @endphp
        <div class="big">{{ $counts['acquired'] }}<span class="soft" style="font-size:{{ $z(11) }};"> / {{ $rated }} {{ __('acquired') }}</span></div>
        <div class="bar">@foreach(['acquired' => $paper['pass'], 'developing' => '#f59e0b', 'not_yet' => 'none'] as $rating => $ink)<span style="width:{{ $rated > 0 ? (int) round($counts[$rating] / $rated * 100) : 0 }}%; background:{{ $ink }}"></span>@endforeach</div>
        <table class="stats">
            <tr><td class="acquired">{{ __('Acquired') }}</td><td class="n">{{ $counts['acquired'] }}</td></tr>
            <tr><td class="developing">{{ __('In progress') }}</td><td class="n">{{ $counts['developing'] }}</td></tr>
            <tr><td class="not_yet">{{ __('Not yet') }}</td><td class="n">{{ $counts['not_yet'] }}</td></tr>
            @if($counts['unrated'] > 0)
            <tr><td>{{ __('Not rated') }}</td><td class="n">{{ $counts['unrated'] }}</td></tr>
            @endif
        </table>
        @break

    @default
        {{-- Words of the school's own, and how to read a nursery report --}}
        <p class="words" style="text-align:{{ $align }};">{{ $says['text'] }}</p>
@endswitch
