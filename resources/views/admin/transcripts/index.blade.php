@extends('layouts.admin')

@section('title', __('Transcripts'))
@section('breadcrumb', __('School Settings').' / '.__('Transcripts'))

@section('content')
<div class="max-w-4xl">
    <div class="flex flex-wrap items-start justify-between gap-3 mb-6">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Transcripts') }}</h3>
            <p class="text-sm text-gray-500 max-w-2xl">{{ __('Each transcript lists every subject with the student\'s mark for each year spent in the classes it covers, then the year\'s average, rank and decision. Name them as your school does: an O Level one over Form 1 to 5, an A Level one over the Sixth Form, a relevé de notes per cycle, a TVEE or CAP one.') }}</p>
        </div>
        @can('report-card.view')
            @if($kinds->where('is_active', true)->isNotEmpty())
                <a href="{{ route('admin.transcripts.print') }}" class="px-4 py-2 bg-[#1e293b] text-white rounded-lg hover:bg-[#334155] transition text-sm font-medium">{{ __('Print for a class') }}</a>
            @endif
        @endcan
    </div>

    @if($errors->any())
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>
    @endif

    @forelse($kinds as $kind)
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 mb-4">
            <details @if($errors->any() && old('_kind') == $kind->id) open @endif>
                <summary class="cursor-pointer px-5 py-4 flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span class="font-semibold text-gray-800">{{ $kind->name }}</span>
                    @if($kind->exam_name)<span class="text-xs text-gray-500">{{ $kind->exam_name }}</span>@endif
                    <span class="text-xs text-gray-500">· {{ $kind->forms()->pluck('name')->implode(', ') }}</span>
                    <span class="text-xs text-gray-400">· {{ $kind->language === 'fr' ? 'Français' : 'English' }}</span>
                    @unless($kind->is_active)<span class="text-xs rounded-full bg-gray-100 px-2 py-0.5 text-gray-500">{{ __('Not in use') }}</span>@endunless
                </summary>
                @can('school-settings.edit')
                <div class="border-t border-gray-100 px-5 py-4">
                    <form method="POST" action="{{ route('admin.transcripts.update', $kind) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="_kind" value="{{ $kind->id }}">
                        @include('admin.transcripts._form', ['kind' => $kind])
                        <div class="mt-4 flex items-center gap-3">
                            <button type="submit" class="px-4 py-2 bg-[#1e293b] text-white rounded-lg hover:bg-[#334155] text-sm font-medium">{{ __('Save') }}</button>
                            <a href="{{ route('admin.transcripts.layout', $kind) }}" class="px-4 py-2 rounded-lg text-sm text-gray-700" style="border:1px solid #d1d5db;">{{ __('Arrange the page and its paper') }}</a>
                        </div>
                    </form>
                    <form method="POST" action="{{ route('admin.transcripts.destroy', $kind) }}" class="mt-3" data-ask="{{ __('Remove this transcript? Copies already printed stay in the register.') }}">
                        @csrf @method('DELETE')
                        <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Remove') }}</button>
                    </form>
                </div>
                @endcan
            </details>
        </div>
    @empty
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 px-5 py-6 mb-4 text-sm text-gray-500">{{ __('No transcript is set up yet. Add the first one below.') }}</div>
    @endforelse

    @can('school-settings.edit')
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 px-5 py-4">
        <h4 class="font-semibold text-gray-700 mb-3">{{ __('Add a transcript') }}</h4>
        <form method="POST" action="{{ route('admin.transcripts.store') }}">
            @csrf
            <input type="hidden" name="_kind" value="new">
            @include('admin.transcripts._form', ['kind' => null])
            <button type="submit" class="mt-4 px-4 py-2 bg-[#1e293b] text-white rounded-lg hover:bg-[#334155] text-sm font-medium">{{ __('Add') }}</button>
        </form>
    </div>
    @endcan
</div>
@endsection
