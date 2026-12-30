@extends('layouts.admin')

@section('title', __('Create Class Section'))
@section('breadcrumb', __('Academic > Class Sections > Create'))

@section('content')
<div class="max-w-2xl">
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <h3 class="text-lg font-semibold text-gray-700 mb-6">{{ __('New Class Section') }}</h3>

        <form method="POST" action="{{ route('admin.class-sections.store') }}">
            @csrf

            <div class="space-y-4">
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Class') }}</label>
                        <select name="form_id" data-section-form class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none" required>
                            <option value="">{{ __('Select Class') }}</option>
                            @foreach($forms as $form)
                                <option value="{{ $form->id }}" {{ old('form_id') == $form->id ? 'selected' : '' }}>{{ $form->name }}</option>
                            @endforeach
                        </select>
                        @error('form_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Section Letter') }}</label>
                        <input type="text" name="section" value="{{ old('section', 'A') }}"
                               class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none"
                               placeholder="A" maxlength="5" required>
                        @error('section') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>

                @if($streams->isNotEmpty())
                <div data-stream-box>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Stream') }}</label>
                    <select name="stream_id" data-section-stream class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                        <option value="">{{ __('Any stream: chosen for each pupil') }}</option>
                        @foreach($streams as $stream)
                            <option value="{{ $stream->id }}" data-forms="{{ $stream->forms->pluck('id')->join(',') }}" {{ (string) old('stream_id', '') === (string) $stream->id ? 'selected' : '' }}>{{ $stream->name }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-gray-500 mt-1">{{ __('For a Sixth Form class that is one stream, such as Lower Sixth Science. Every pupil put in the class takes that stream, and with it its subjects and fees.') }}</p>
                    @error('stream_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                @endif

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Display Name') }}</label>
                    <input type="text" name="name" value="{{ old('name') }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none"
                           placeholder="{{ __('e.g., Form 3A') }}" required>
                    @error('name') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Class Teacher') }}</label>
                        <select name="class_teacher_id" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                            <option value="">{{ __('Not Assigned') }}</option>
                            @foreach($teachers as $teacher)
                                <option value="{{ $teacher->id }}" {{ old('class_teacher_id') == $teacher->id ? 'selected' : '' }}>{{ $teacher->full_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Room') }}</label>
                        <select name="room_id" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                            <option value="">{{ __('Not Assigned') }}</option>
                            @foreach($rooms as $room)
                                <option value="{{ $room->id }}" {{ old('room_id') == $room->id ? 'selected' : '' }}>{{ $room->name }} ({{ $room->capacity }})</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Max Students') }}</label>
                    <input type="number" name="max_students" value="{{ old('max_students', 60) }}" min="1" max="200"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none" required>
                    @error('max_students') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="flex items-center justify-end mt-6 space-x-3">
                <a href="{{ route('admin.class-sections.index') }}" class="px-4 py-2 text-sm text-gray-600 hover:text-gray-800 transition">{{ __('Cancel') }}</a>
                <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-6 py-2 rounded-lg text-sm font-medium transition">
                    {{ __('Create Class Section') }}
                </button>
            </div>
        </form>
    </div>
</div>
{{-- Only the streams of the chosen class, so a stream it does not have cannot be picked. --}}
<script>
(function () {
    var form = document.querySelector('[data-section-form]'), stream = document.querySelector('[data-section-stream]');
    if (!form || !stream) return;
    var box = stream.closest('[data-stream-box]');
    function fit() {
        var any = false;
        Array.prototype.forEach.call(stream.options, function (o) {
            if (!o.value) return;
            var ok = o.getAttribute('data-forms').split(',').indexOf(form.value) !== -1;
            o.hidden = !ok; o.disabled = !ok; any = any || ok;
            if (!ok && o.selected) stream.value = '';
        });
        if (box) box.style.display = any ? '' : 'none';
    }
    form.addEventListener('change', fit); fit();
})();
</script>
@endsection
