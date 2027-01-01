@extends('layouts.admin')
@section('title', $person->exists ? __('Edit outside candidate') : __('Add an outside candidate'))

@section('content')
<div class="max-w-4xl mx-auto space-y-6">
    <div>
        <a href="{{ $person->exists ? route('admin.gce.external.show', $person) : route('admin.gce.external.index') }}" class="text-xs text-gray-400 hover:text-gray-600">&larr; {{ __('Outside candidates') }}</a>
        <h1 class="text-2xl font-bold text-gray-800 mt-1">{{ $person->exists ? $person->full_name : __('Add an outside candidate') }}</h1>
        <p class="text-sm text-gray-500 mt-1">{{ __('Names exactly as on the birth certificate: the Board prints them on the certificate.') }}</p>
    </div>

    @include('admin.gce._flash')

    @if(session('same_person'))
    <div class="bg-white border border-amber-200 rounded-xl p-4 text-sm">
        <a href="{{ route('admin.gce.external.show', session('same_person')) }}" class="font-semibold text-indigo-600 underline">{{ __('Open the record already on file') }}</a>
    </div>
    @endif

    <form method="POST" enctype="multipart/form-data" action="{{ $person->exists ? route('admin.gce.external.update', $person) : route('admin.gce.external.store') }}"
          class="bg-white rounded-xl border border-gray-100 p-6 space-y-6">
        @csrf
        @if($person->exists) @method('PUT') @endif

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            @foreach(['last_name' => __('Surname'), 'first_name' => __('First name'), 'other_names' => __('Other names')] as $field => $label)
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ $label }}</label>
                <input type="text" name="{{ $field }}" maxlength="100" value="{{ old($field, $person->{$field}) }}" @required($field !== 'other_names') class="border w-full rounded-lg border-gray-200 text-sm">
            </div>
            @endforeach
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Gender') }}</label>
                <select name="gender" required class="border w-full rounded-lg border-gray-200 text-sm">
                    <option value="female" @selected(old('gender', $person->gender) === 'female')>{{ __('Female') }}</option>
                    <option value="male" @selected(old('gender', $person->gender) === 'male')>{{ __('Male') }}</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Date of Birth') }}</label>
                <input type="date" name="date_of_birth" required max="{{ now()->subDay()->toDateString() }}" value="{{ old('date_of_birth', $person->date_of_birth?->format('Y-m-d')) }}" class="border w-full rounded-lg border-gray-200 text-sm">
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Place of Birth') }}</label>
                <input type="text" name="place_of_birth" maxlength="120" value="{{ old('place_of_birth', $person->place_of_birth) }}" class="border w-full rounded-lg border-gray-200 text-sm">
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('ID card number') }}</label>
                <input type="text" name="id_card_number" maxlength="40" value="{{ old('id_card_number', $person->id_card_number) }}" class="border w-full rounded-lg border-gray-200 text-sm">
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Phone') }}</label>
                <input type="tel" name="phone" maxlength="30" value="{{ old('phone', $person->phone) }}" class="border w-full rounded-lg border-gray-200 text-sm">
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Photo') }}</label>
                <input type="file" name="photo_file" accept="image/*" class="w-full text-sm">
            </div>
        </div>

        <div class="border-t border-gray-100 pt-5">
            <h2 class="text-sm font-semibold text-gray-700 mb-2">{{ __('Papers brought') }}</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                @php($have = array_keys(array_filter((array) old('documents') ? array_fill_keys((array) old('documents'), true) : (array) $person->documents)))
                @foreach(\App\Models\GceExternalCandidate::DOCUMENTS as $key => $label)
                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" name="documents[]" value="{{ $key }}" @checked(in_array($key, $have)) class="rounded text-indigo-600"> {{ __($label) }}
                </label>
                @endforeach
            </div>
        </div>

        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Notes') }}</label>
            <textarea name="notes" rows="2" maxlength="2000" class="border w-full rounded-lg border-gray-200 text-sm">{{ old('notes', $person->notes) }}</textarea>
        </div>

        @if(session('same_person'))
        <label class="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" name="confirm_new" value="1" class="rounded text-indigo-600"> {{ __('This is a different person') }}
        </label>
        @endif

        <div class="flex justify-end gap-2 border-t border-gray-100 pt-5">
            <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg px-5 py-2">{{ __('Save') }}</button>
        </div>
    </form>
</div>
@endsection
