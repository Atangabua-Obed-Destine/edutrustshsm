@extends('layouts.admin')
@section('title', __('Enter Candidate'))

@section('content')
<div class="max-w-5xl mx-auto space-y-6">

    <div>
        <a href="{{ route('admin.gce.candidates.index', $session) }}" class="text-xs text-gray-400 hover:text-gray-600">&larr; {{ __('Candidates') }}</a>
        <h1 class="text-2xl font-bold text-gray-800 mt-1">{{ __('Enter Candidate') }}</h1>
        <p class="text-sm text-gray-500 mt-1">
            {{ $session->name }} · {{ $session->level_label }} ·
            {{ __('between :min and :max subjects', ['min' => $session->min_subjects, 'max' => $session->max_subjects]) }}
            @if($session->closes_on) · {{ __('closes :date', ['date' => format_date($session->closes_on)]) }} @endif
        </p>
    </div>

    @include('admin.gce._flash')

    @if($gceSubjects->isEmpty())
        <div class="bg-amber-50 border border-amber-200 rounded-xl p-5">
            <p class="text-sm text-amber-800">
                {{ __('No board subjects are set up for this level, so nobody can be entered yet.') }}
                <a href="{{ route('admin.gce.subjects.index', ['level' => $session->level]) }}" class="font-medium underline">{{ __('Add board subjects') }}</a>
            </p>
        </div>
    @elseif(! auth()->user()->can('gce-registration.create'))
    @elseif($eligible->isEmpty())
        <div class="bg-white rounded-xl border border-gray-100 p-10 text-center text-sm text-gray-400">
            @if($session->forms->isEmpty())
                {{ __('This series has no classes attached, so the system cannot tell who should sit it.') }}
            @else
                {{ __('Every eligible student has already been entered for this series.') }}
            @endif
        </div>
    @else
        <form method="GET" class="bg-white rounded-xl border border-gray-100 p-5">
            <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Filter by Class') }}</label>
            <div class="flex gap-2">
                <select name="class_section_id" class="border rounded-lg border-gray-200 text-sm">
                    <option value="">{{ __('All classes') }}</option>
                    @foreach($classSections as $option)
                        <option value="{{ $option->id }}" @selected(request('class_section_id') == $option->id)>{{ $option->name }}</option>
                    @endforeach
                </select>
                <button type="submit" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-4 py-2">{{ __('Filter') }}</button>
            </div>
        </form>

        <form method="POST" action="{{ route('admin.gce.candidates.store', $session) }}"
              class="bg-white rounded-xl border border-gray-100 p-6 space-y-6">
            @csrf
            <h2 class="text-base font-semibold text-gray-800">{{ __('A pupil of the school') }}</h2>

            <div x-data="{ pupil: @js((string) old('student_id', '')) }">
                <label class="block text-sm font-semibold text-gray-700 mb-2">{{ __('Student') }}</label>
                <select name="student_id" required x-model="pupil" class="border w-full md:w-2/3 rounded-lg border-gray-200 text-sm">
                    <option value="">{{ __('Select a student...') }}</option>
                    @foreach($eligible as $enrollment)
                        <option value="{{ $enrollment->student_id }}" @selected(old('student_id') == $enrollment->student_id)>
                            {{ $enrollment->student?->full_name }}
                            — {{ $enrollment->student?->student_id }} ({{ $enrollment->classSection?->name }})
                        </option>
                    @endforeach
                </select>
                <p class="text-[11px] text-gray-400 mt-1">
                    {{ trans_choice(':count student not yet entered|:count students not yet entered', $eligible->count(), ['count' => $eligible->count()]) }}
                </p>
                @if($session->level === 'a_level')
                {{-- O Level passes count towards the A Level rule; they are kept on the pupil. --}}
                <a x-show="pupil" x-cloak :href="@js(route('admin.gce.prior-results.index', '__ID__')).replace('__ID__', pupil)" target="_blank"
                   class="inline-block text-xs text-indigo-600 hover:underline mt-1">{{ __('Earlier GCE results of this pupil') }}</a>
                @endif
            </div>

            <div class="border-t border-gray-100 pt-5 space-y-5">
                @include('admin.gce._subjects', ['chosen' => old('form') === 'external' ? [] : old('gce_subject_ids', []), 'candidate' => null])
            </div>

            <div class="flex justify-end gap-2 border-t border-gray-100 pt-5">
                <a href="{{ route('admin.gce.candidates.index', $session) }}" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-4 py-2">{{ __('Cancel') }}</a>
                <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg px-5 py-2">{{ __('Enter Candidate') }}</button>
            </div>
        </form>
    @endif

    @if(\App\Support\GceCentre::enabled() && $gceSubjects->isNotEmpty())
    @can('gce-external.enter')
    <form method="POST" action="{{ route('admin.gce.external.enter', $session) }}" id="external" class="bg-white rounded-xl border border-gray-100 p-6 space-y-6" data-external-entry>
        @csrf
        <input type="hidden" name="form" value="external">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-base font-semibold text-gray-800">{{ __('An outside candidate') }}</h2>
                <p class="text-xs text-gray-500 mt-1">{{ __('Somebody who is not a pupil of the school and registers at this centre. Add them first, with their papers and earlier results.') }}</p>
            </div>
            <a href="{{ route('admin.gce.external.create') }}" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-4 py-2">{{ __('Add an outside candidate') }}</a>
        </div>
        @if($externals->isEmpty())
            <p class="text-sm text-gray-400">{{ __('No outside candidate on file who is not already entered for this series.') }}</p>
        @else
            <div>
                <label class="block text-sm font-semibold text-gray-700 mb-2">{{ __('Outside candidate') }}</label>
                <select name="gce_external_candidate_id" required class="border w-full md:w-2/3 rounded-lg border-gray-200 text-sm">
                    <option value="">{{ __('Select...') }}</option>
                    @foreach($externals as $person)
                        <option value="{{ $person->id }}" @selected(old('gce_external_candidate_id', request('external')) == $person->id)>
                            {{ $person->full_name }} — {{ format_date($person->date_of_birth) }}@if($person->id_card_number) · {{ $person->id_card_number }}@endif
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="border-t border-gray-100 pt-5 space-y-5">
                @include('admin.gce._subjects', ['chosen' => old('form') === 'external' ? old('gce_subject_ids', []) : [], 'candidate' => null])
            </div>
            <div class="flex justify-end border-t border-gray-100 pt-5">
                <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg px-5 py-2">{{ __('Enter Candidate') }}</button>
            </div>
        @endif
    </form>
    @endcan
    @endif

</div>
@endsection
