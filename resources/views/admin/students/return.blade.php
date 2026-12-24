@extends('layouts.admin')
@section('title', $left ? __('Bring a pupil back') : __('Put a pupil in a class'))
@section('breadcrumb', __('Students').' > '.($left ? __('Bring a pupil back') : __('Put a pupil in a class')))

@section('content')
<div class="max-w-3xl space-y-4">
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
        <h2 class="text-lg font-semibold text-gray-800">{{ $student->full_name }}</h2>
        <p class="text-sm text-gray-500">{{ $student->student_id }}
            @if($place['last']?->classSection) · {{ __('Last class: :class', ['class' => $place['last']->classSection->name]) }} @endif
            @if($left && $student->withdrawal_date) · {{ __('Left on :date', ['date' => $student->withdrawal_date->format('d/m/Y')]) }} @endif
        </p>
    </div>

    @if(! $place['year'] || ! $place['term'])
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ __('Set the current school year and its terms first: there is no year to put the pupil in.') }}</div>
    @else
    <form method="POST" action="{{ route('admin.students.readmit', $student) }}" class="bg-white rounded-xl shadow-sm border border-gray-200 p-5"
          x-data="{ cls: '{{ old('class_section_id', $place['last']?->class_section_id) }}', stream: '{{ old('stream_id', $place['last']?->stream_id) }}', streams: @js($streams) }">
        @csrf
        <p class="text-sm text-gray-600 mb-4">
            {{ __('They go into :year, :term. They are on that class\'s register from today, take its subjects and are billed its fees; fees already on their bill are not charged twice.', ['year' => $place['year']->name, 'term' => $place['term']->name]) }}
        </p>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Class') }} <span class="text-red-500">*</span></label>
                <select name="class_section_id" x-model="cls" required style="appearance:auto;" class="w-full px-4 py-2 border border-gray-300 rounded-lg bg-white">
                    <option value="">{{ __('Choose the class') }}</option>
                    @foreach($classes->groupBy(fn ($c) => $c->form->name) as $form => $sections)
                        <optgroup label="{{ $form }}">
                            @foreach($sections as $c)
                                <option value="{{ $c->id }}" @selected((int) old('class_section_id', $place['last']?->class_section_id) === $c->id)>{{ $c->name }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @error('class_section_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Residence Type') }} <span class="text-red-500">*</span></label>
                <select name="residence_type" required style="appearance:auto;" class="w-full px-4 py-2 border border-gray-300 rounded-lg bg-white">
                    @foreach(['day' => __('Day'), 'boarding' => __('Boarding'), 'half_boarding' => __('Half Boarding')] as $value => $label)
                        <option value="{{ $value }}" @selected(old('residence_type', $place['last']?->residence_type ?? 'day') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <p class="text-xs text-gray-400 mt-1">{{ __('A boarder is given a bed again on the Boarding screen.') }}</p>
                @error('residence_type') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>
            <div x-show="(streams[cls] || []).length" x-cloak>
                <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Stream') }} <span class="text-red-500">*</span></label>
                <select name="stream_id" x-model="stream" x-bind:disabled="!(streams[cls] || []).length" style="appearance:auto;" class="w-full px-4 py-2 border border-gray-300 rounded-lg bg-white">
                    <option value="">{{ __('Choose the stream') }}</option>
                    <template x-for="s in (streams[cls] || [])" :key="s.id"><option :value="s.id" x-text="s.name" :selected="String(s.id) === String(stream)"></option></template>
                </select>
                @error('stream_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>
        </div>
        <div class="flex items-center justify-end gap-3 mt-6">
            <a href="{{ route('admin.students.show', $student) }}" class="px-4 py-2 text-sm text-gray-600 hover:text-gray-800">{{ __('Cancel') }}</a>
            <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-6 py-2 rounded-lg text-sm font-medium transition">{{ __('Put in this class') }}</button>
        </div>
    </form>
    @endif
</div>
@endsection
