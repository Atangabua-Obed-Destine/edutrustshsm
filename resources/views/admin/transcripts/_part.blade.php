{{-- One part of a transcript. Its own: the table of the years and the register line;
     every other part is drawn as on a report card. Tables only, for DomPDF. --}}
@switch($part['part'])
    @case('subjects')
        @php $says = $part['says']; @endphp
        @if($part['heading'] && $part['title'] !== null)<h4>{{ $part['title'] }}</h4>@endif
        @isset($says['none'])
            <div class="none">{{ $says['none'] }}</div>
        @else
        <table class="marks">
            <thead>
                <tr>
                    @foreach($says['columns'] as $c)
                    <th class="{{ $c['left'] ? 'left' : '' }}" style="width:{{ $c['width'] }}%;">{{ $c['say'] }}@if($c['under'])<br><span class="yr">{{ $c['under'] }}</span>@endif</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse($says['rows'] as $row)
                <tr>
                    @foreach($row as $k => $cell)
                    <td class="{{ $says['columns'][$k]['left'] ? 'left' : '' }}"><span class="{{ $cell[1] }}">{{ $cell[0] }}</span>@if(! empty($cell[2]))<span class="coef">{{ $cell[2] }}</span>@endif</td>
                    @endforeach
                </tr>
                @empty
                <tr><td colspan="{{ count($says['columns']) }}" class="none">{{ __('No subject marks are on record for these years.') }}</td></tr>
                @endforelse
            </tbody>
            @if($says['foot'])
            <tfoot>
                @foreach($says['foot'] as $line)
                <tr>
                    @foreach($line as [$text, $how])
                    <td class="{{ $how }}">{{ $text }}</td>
                    @endforeach
                </tr>
                @endforeach
            </tfoot>
            @endif
        </table>
        @endisset
        @break

    @case('issued')
        @if($part['says']['issued'])
            @include('admin.documents._issued', ['issued' => $part['says']['issued']])
        @endif
        @break

    @case('key')
        @if($part['heading'] && $part['title'] !== null)<h4>{{ $part['title'] }}</h4>@endif
        <p class="tiny words">{{ $part['says']['text'] }}</p>
        @break

    @default
        @include('admin.report-cards._part', ['part' => $part])
@endswitch
