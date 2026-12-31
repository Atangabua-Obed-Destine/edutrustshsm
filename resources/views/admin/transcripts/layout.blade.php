@extends('layouts.admin')

@section('title', __('Arrange the transcript'))
@section('breadcrumb', __('School Settings').' / '.__('Transcripts'))

@section('content')
@php
    $widths = [100 => __('Whole line'), 75 => '3/4', 67 => '2/3', 60 => '3/5', 50 => '1/2', 40 => '2/5', 33 => '1/3', 25 => '1/4'];
    $data = [
        'layout' => $layout, 'parts' => $parts, 'printed' => $printed, 'page' => \App\Support\CardLayout::page('transcript'), 'widths' => $widths,
        'scope' => $kind->id, 'card' => 'transcript', 'sample' => route('admin.transcripts.layout.sample', $kind),
        // Turned on its side by itself when the years would not fit upright (TranscriptPage).
        'wide' => count($kind->form_ids ?? []) > 4,
        'say' => [
            'up' => __('Move up'), 'down' => __('Move down'), 'off' => __('Take it off'), 'add' => __('Put it on'), 'width' => __('Width'), 'drag' => __('Drag to move'),
            'heading' => __('Heading'), 'printHeading' => __('Print the heading'), 'frame' => __('Draw a frame around it'), 'words' => __('Your words'), 'lines' => __('What it shows, in this order'),
            'columns' => __('Columns, from left to right'), 'own' => __('Your own wording'), 'beside' => __('beside the one above'), 'one' => __('Fits on one side of one sheet'),
            'two' => __('Goes over to a second side'), 'more' => __('Takes :n sides'), 'failed' => __('The sample could not be drawn. Your changes are still here; try again.'),
            'narrow' => __('Narrow'), 'normal' => __('Usual width'), 'wide' => __('Wide'), 'none' => __('Everything is on it.'), 'must' => __('Always on it'),
        ],
    ];
@endphp
@include('admin.report-card-layout._editor-style')

<div class="cl-card" style="display:flex; flex-wrap:wrap; gap:10px 22px; align-items:center;">
    <div style="flex:1 1 320px;">
        <div class="text-sm font-semibold text-gray-700">{{ __('Arrange: :name', ['name' => $kind->name]) }}</div>
        <p class="text-sm text-gray-500">
            {{ $own ? __('This is your own arrangement.') : __('This is the transcript as it is at the start. Change what you like: nothing is kept until you save.') }}
            {{ __('The colour of the paper is shown here only: printed, the paper brings it, and the ink is chosen to read on it.') }}
        </p>
    </div>
    <a href="{{ route('admin.transcripts.index') }}" class="text-sm text-blue-700 hover:underline">{{ __('Back to the transcripts') }}</a>
</div>

<div class="cl-grid">
    <div>
        <div class="cl-card">
            <h3>{{ __('The whole page') }}</h3>
            <div id="cl-page"></div>
        </div>
        <div class="cl-card">
            <h3>{{ __('On the page, from top to bottom') }}</h3>
            <p class="text-xs text-gray-500">{{ __('Drag a part or use the arrows to move it. Press its name to change what it shows and its words. Parts that fit side by side share a line.') }}</p>
            <div id="cl-on"></div>
        </div>
        <div class="cl-card">
            <h3>{{ __('Not on the page') }}</h3>
            <div id="cl-off"></div>
        </div>
        <form method="POST" action="{{ route('admin.transcripts.layout.update', $kind) }}" id="cl-save">
            @csrf
            @method('PUT')
            <input type="hidden" name="layout" id="cl-layout">
            @error('layout') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </form>
        <div class="cl-foot">
            <button type="submit" form="cl-save" class="bg-[#1e293b] hover:bg-[#334155] text-white px-5 py-2 rounded-lg text-sm font-medium">{{ __('Save') }}</button>
            <button type="button" id="cl-undo" class="px-3 py-2 rounded-lg text-sm" style="border:1px solid #d1d5db;" disabled>{{ __('Undo the last change') }}</button>
            @if($own)
            <form method="POST" action="{{ route('admin.transcripts.layout.update', $kind) }}" data-ask="{{ __('Put the transcript back as it was at the start? Your arrangement is lost.') }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="original" value="1">
                <button type="submit" class="text-sm text-gray-600" style="text-decoration:underline;">{{ __('As it was at the start') }}</button>
            </form>
            @endif
        </div>
    </div>

    <div class="cl-view">
        <div style="display:flex; justify-content:space-between; gap:10px; align-items:center; margin-bottom:8px;" class="text-sm text-gray-600">
            <span>{{ __('A sample, not a real child. Press any part of it to change it.') }}</span>
            <b id="cl-sides" role="status" style="white-space:nowrap;"></b>
        </div>
        <div class="cl-sheet" id="cl-sheet"><div id="cl-fit" style="overflow:hidden; margin:0 auto;"><iframe id="cl-frame" title="{{ __('A sample of the transcript') }}"></iframe></div></div>
    </div>
</div>

<script type="application/json" id="cl-data">{!! json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endsection

@push('scripts')
@include('admin.report-card-layout._editor-script')
@endpush
