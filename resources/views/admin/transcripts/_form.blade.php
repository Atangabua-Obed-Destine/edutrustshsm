{{-- The fields of one transcript. $kind: the one being changed, or null for a new one. --}}
@php
    // After a failed save only the form that was sent takes back what was typed.
    $mine = (string) old('_kind') === (string) ($kind?->id ?? 'new');
    $old = fn (string $key, $default = null) => $mine ? old($key, $default) : $default;
    $chosen = collect($old('form_ids', $kind?->form_ids ?? []))->map(fn ($id) => (int) $id)->all();
    $listId = 'exams-'.($kind?->id ?? 'new');
@endphp
<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
    <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">{{ __('Title printed on it') }}</label>
        <input type="text" name="name" required maxlength="120" value="{{ $old('name', $kind?->name) }}"
               placeholder="{{ __('e.g. O Level Transcript, Relevé de notes du premier cycle') }}"
               class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
    </div>
    <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">{{ __('The exam it prepares for (optional)') }}</label>
        <input type="text" name="exam_name" maxlength="120" list="{{ $listId }}" value="{{ $old('exam_name', $kind?->exam_name) }}"
               placeholder="{{ __('Choose or type your own') }}"
               class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        <datalist id="{{ $listId }}">
            @foreach($exams as $exam)<option value="{{ $exam }}">@endforeach
        </datalist>
    </div>
    <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">{{ __('What a stream is called there (optional)') }}</label>
        <input type="text" name="series_label" maxlength="40" value="{{ $old('series_label', $kind?->series_label) }}"
               placeholder="{{ __('e.g. Series, Stream, Speciality, Série') }}"
               class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
    </div>
    <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">{{ __('Printed in') }}</label>
        <select name="language" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" style="appearance:auto;-webkit-appearance:menulist;">
            <option value="en" @selected($old('language', $kind?->language ?? 'en') === 'en')>English</option>
            <option value="fr" @selected($old('language', $kind?->language) === 'fr')>Français</option>
        </select>
    </div>
</div>

<div class="mt-4">
    <p class="text-xs font-semibold text-gray-600 mb-1">{{ __('The classes it covers, one column per year spent in them') }}</p>
    <div class="flex flex-wrap gap-x-5 gap-y-2">
        @foreach($forms as $form)
            <label class="inline-flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" name="form_ids[]" value="{{ $form->id }}" @checked(in_array($form->id, $chosen, true)) class="rounded border-gray-300">
                {{ $form->name }}
            </label>
        @endforeach
    </div>
</div>

<div class="mt-4">
    <label class="block text-xs font-semibold text-gray-600 mb-1">{{ __('A line at the bottom (optional)') }}</label>
    <input type="text" name="footer_note" maxlength="1000" value="{{ $old('footer_note', $kind?->footer_note) }}"
           placeholder="{{ __('e.g. Not valid without the school stamp.') }}"
           class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
</div>

@if($kind)
<label class="mt-3 inline-flex items-center gap-2 text-sm text-gray-700">
    <input type="hidden" name="is_active" value="0">
    <input type="checkbox" name="is_active" value="1" @checked($old('is_active', $kind->is_active)) class="rounded border-gray-300">
    {{ __('In use') }}
</label>
@endif
