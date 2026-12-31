@extends('layouts.admin')

@section('title', __('Print transcripts'))
@section('breadcrumb', __('Report Cards').' / '.__('Transcripts'))

@section('content')
<div class="max-w-2xl">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Print transcripts for a class') }}</h3>
        @can('school-settings.edit')<a href="{{ route('admin.transcripts.index') }}" class="text-sm text-blue-700 hover:underline">{{ __('Set up transcripts') }}</a>@endcan
    </div>
    <p class="text-sm text-gray-500 mb-5">{{ __('One transcript per student on the class list of that year, in one file. Each copy is entered in the register of issued documents with its own check code. For one student, open their page.') }}</p>

    @if($kinds->isEmpty())
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            {{ __('No transcript is set up yet.') }}
            @can('school-settings.view')<a href="{{ route('admin.transcripts.index') }}" class="font-semibold underline">{{ __('Set one up') }}</a>@endcan
        </div>
    @else
        <form method="GET" action="{{ route('admin.transcripts.class') }}" target="_blank" class="bg-white rounded-xl shadow-sm border border-gray-200 px-5 py-4 space-y-4">
            <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">{{ __('Transcript') }}</label>
                <select name="transcript_kind_id" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" style="appearance:auto;-webkit-appearance:menulist;">
                    @foreach($kinds as $kind)<option value="{{ $kind->id }}">{{ $kind->name }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">{{ __('Class') }}</label>
                <select name="class_section_id" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" style="appearance:auto;-webkit-appearance:menulist;">
                    @foreach($sections as $section)<option value="{{ $section->id }}">{{ $section->name }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">{{ __('School year') }}</label>
                <select name="academic_session_id" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" style="appearance:auto;-webkit-appearance:menulist;">
                    @foreach($sessions as $session)<option value="{{ $session->id }}" @selected($current?->id === $session->id)>{{ $session->name }}</option>@endforeach
                </select>
                <p class="text-xs text-gray-500 mt-1">{{ __('Last year\'s Form 5 or Upper Sixth: choose last year.') }}</p>
            </div>
            <button type="submit" class="px-4 py-2 bg-[#1e293b] text-white rounded-lg hover:bg-[#334155] text-sm font-medium">{{ __('Print') }}</button>
        </form>
    @endif
</div>
@endsection
