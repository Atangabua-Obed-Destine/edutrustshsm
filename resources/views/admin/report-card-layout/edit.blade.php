@extends('layouts.admin')

@section('title', __('Arrange the report card'))
@section('breadcrumb', __('School Settings').' / '.__('Report cards'))

@section('content')
@php
    $cardNames = ['marks' => __('Marks card'), 'competence' => __('Competency card (CBA / APC)'), 'nursery' => __('Nursery Progress Report')];
    $widths = [100 => __('Whole line'), 75 => '3/4', 67 => '2/3', 60 => '3/5', 50 => '1/2', 40 => '2/5', 33 => '1/3', 25 => '1/4'];
    $data = [
        'layout' => $layout, 'parts' => $parts, 'printed' => $printed, 'page' => \App\Support\CardLayout::page(), 'widths' => $widths,
        'scope' => $scope, 'card' => $card, 'sample' => route('admin.report-card-layout.sample'),
        'say' => [
            'up' => __('Move up'), 'down' => __('Move down'), 'off' => __('Take off the card'), 'add' => __('Put on the card'), 'width' => __('Width'), 'drag' => __('Drag to move'),
            'heading' => __('Heading'), 'printHeading' => __('Print the heading'), 'frame' => __('Draw a frame around it'), 'words' => __('Your words'), 'lines' => __('What it shows, in this order'),
            'columns' => __('Columns, from left to right'), 'own' => __('Your own wording'), 'beside' => __('beside the one above'), 'one' => __('Fits on one side of one sheet'),
            'two' => __('Goes over to a second side'), 'more' => __('Takes :n sides'), 'failed' => __('The sample could not be drawn. Your changes are still here; try again.'),
            'narrow' => __('Narrow'), 'normal' => __('Usual width'), 'wide' => __('Wide'), 'none' => __('Everything is on the card.'), 'must' => __('Always on the card'),
        ],
    ];
@endphp
@include('admin.report-card-layout._editor-style')

<div class="cl-card" style="display:flex; flex-wrap:wrap; gap:14px 22px; align-items:flex-end;">
    <form method="GET" action="{{ route('admin.report-card-layout.edit') }}" class="cl-pick" style="flex-direction:column; align-items:flex-start; gap:4px;">
        <label for="cl-scope" class="text-sm font-semibold text-gray-700">{{ __('Arrange the card of') }}</label>
        <select id="cl-scope" name="scope" onchange="this.form.submit()" class="px-3 py-2 border rounded-lg border-gray-300 text-sm" style="max-width:340px; font-size:14px; padding:8px 10px;">
            <optgroup label="{{ __('A part of the school') }}">
                @foreach($scopes as $key => $s)@if(! $s['class'])<option value="{{ $key }}" @selected($key === $scope)>{{ $s['label'] }}</option>@endif @endforeach
            </optgroup>
            <optgroup label="{{ __('One class that differs') }}">
                @foreach($scopes as $key => $s)@if($s['class'])<option value="{{ $key }}" @selected($key === $scope)>{{ $s['label'] }}</option>@endif @endforeach
            </optgroup>
        </select>
    </form>
    @if(count($cards) > 1)
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
        @foreach($cards as $c)
        <a href="{{ route('admin.report-card-layout.edit', ['scope' => $scope, 'card' => $c]) }}" @if($c === $card) aria-current="page" @endif
           class="px-3 py-2 rounded-lg text-sm" style="border:1px solid {{ $c === $card ? '#1e293b' : '#d1d5db' }}; {{ $c === $card ? 'background:#1e293b; color:#fff;' : 'color:#374151;' }}">{{ $cardNames[$c] }}@if($c === $inUse) · {{ __('used now') }}@endif</a>
        @endforeach
    </div>
    @endif
    <p class="text-sm text-gray-500" style="flex:1 1 260px;">
        @if($card !== $inUse)
            {{ __('These classes do not use this card at present. You can arrange it now and choose it in School Settings, Report cards.') }}
        @elseif($own)
            {{ $scopes[$scope]['class'] ? __('This class has its own arrangement.') : __('This is your own arrangement.') }}
        @else
            {{ $scopes[$scope]['class'] ? __('This class has the arrangement of its part of the school. What you save here is for this class only.') : __('This is the card as it was at the start. Change what you like: nothing is kept until you save.') }}
        @endif
        @if($apart) {{ __('Arranged apart, so not changed from here: :classes.', ['classes' => implode(', ', $apart)]) }} @endif
    </p>
</div>

<div class="cl-grid">
    <div>
        <div class="cl-card">
            <h3>{{ __('The whole card') }}</h3>
            <div id="cl-page"></div>
        </div>
        <div class="cl-card">
            <h3>{{ __('On the card, from top to bottom') }}</h3>
            <p class="text-xs text-gray-500">{{ __('Drag a part or use the arrows to move it. Press its name to change what it shows and its words. Parts that fit side by side share a line.') }}</p>
            <div id="cl-on"></div>
        </div>
        <div class="cl-card">
            <h3>{{ __('Not on the card') }}</h3>
            <div id="cl-off"></div>
        </div>
        <form method="POST" action="{{ route('admin.report-card-layout.update') }}" id="cl-save">
            @csrf
            @method('PUT')
            <input type="hidden" name="scope" value="{{ $scope }}">
            <input type="hidden" name="card" value="{{ $card }}">
            <input type="hidden" name="layout" id="cl-layout">
            @if($others)
            <details class="cl-card">
                <summary class="text-sm text-gray-700" style="cursor:pointer;">{{ __('Save it for others too') }}</summary>
                <div style="max-height:220px; overflow:auto; margin-top:8px;">
                    @foreach($others as $key => $s)
                    <label class="text-sm text-gray-700" style="display:flex; gap:8px; align-items:center; padding:3px 0;"><input type="checkbox" name="also[]" value="{{ $key }}"> {{ $s['label'] }}</label>
                    @endforeach
                </div>
            </details>
            @endif
            @error('layout') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </form>
        <div class="cl-foot">
            <button type="submit" form="cl-save" class="bg-[#1e293b] hover:bg-[#334155] text-white px-5 py-2 rounded-lg text-sm font-medium">{{ __('Save') }}</button>
            <button type="button" id="cl-undo" class="px-3 py-2 rounded-lg text-sm" style="border:1px solid #d1d5db;" disabled>{{ __('Undo the last change') }}</button>
            @if($own)
            <form method="POST" action="{{ route('admin.report-card-layout.update') }}" data-ask="{{ $scopes[$scope]['class'] ? __('Give this class the arrangement of its part of the school again? Its own is lost.') : __('Put the card back as it was at the start? Your arrangement is lost.') }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="scope" value="{{ $scope }}">
                <input type="hidden" name="card" value="{{ $card }}">
                <input type="hidden" name="original" value="1">
                <button type="submit" class="text-sm text-gray-600" style="text-decoration:underline;">{{ $scopes[$scope]['class'] ? __('As its part of the school') : __('As it was at the start') }}</button>
            </form>
            @endif
        </div>
    </div>

    <div class="cl-view">
        <div style="display:flex; justify-content:space-between; gap:10px; align-items:center; margin-bottom:8px;" class="text-sm text-gray-600">
            <span>{{ __('A sample, not a real child. Press any part of it to change it.') }}</span>
            <b id="cl-sides" role="status" style="white-space:nowrap;"></b>
        </div>
        <div class="cl-sheet" id="cl-sheet"><div id="cl-fit" style="overflow:hidden; margin:0 auto;"><iframe id="cl-frame" title="{{ __('A sample of the card') }}"></iframe></div></div>
    </div>
</div>

<script type="application/json" id="cl-data">{!! json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection

@push('scripts')
@include('admin.report-card-layout._editor-script')
@endpush
