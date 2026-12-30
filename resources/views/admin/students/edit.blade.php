@extends('layouts.admin')

@section('title', __('Edit Student'))
@section('breadcrumb', __('Students > Edit >') . ' ' . $student->student_id)

@section('content')
<div class="max-w-4xl">
    <form method="POST" action="{{ route('admin.students.update', $student) }}" enctype="multipart/form-data">
        @csrf @method('PUT')

        @if($errors->any())
        <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg mb-4 text-sm">
            {{ __('Please fix the errors below and try again.') }}
            <ul class="list-disc pl-5 mt-1">@foreach($errors->all() as $problem)<li>{{ $problem }}</li>@endforeach</ul>
        </div>
        @endif

        {{-- Personal Information --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-4">
            <h3 class="text-lg font-semibold text-gray-700 mb-4 border-b border-gray-200 pb-2">{{ __('Personal Information') }}</h3>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Student ID') }}</label>
                    <input type="text" value="{{ $student->student_id }}" class="w-full px-4 py-2 border border-gray-200 rounded-lg bg-gray-50 text-gray-500 cursor-not-allowed" disabled>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('First Name') }} <span class="text-red-500">*</span></label>
                    <input type="text" name="first_name" value="{{ old('first_name', $student->first_name) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none @error('first_name') border-red-500 @enderror" required>
                    @error('first_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Last Name') }} <span class="text-red-500">*</span></label>
                    <input type="text" name="last_name" value="{{ old('last_name', $student->last_name) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none @error('last_name') border-red-500 @enderror" required>
                    @error('last_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Other Names') }}</label>
                    <input type="text" name="other_names" value="{{ old('other_names', $student->other_names) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Date of Birth') }} <span class="text-red-500">*</span></label>
                    <input type="date" name="date_of_birth" value="{{ old('date_of_birth', $student->date_of_birth->format('Y-m-d')) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none" required>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Gender') }} <span class="text-red-500">*</span></label>
                    <select name="gender" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none" required>
                        <option value="male" {{ old('gender', $student->gender) == 'male' ? 'selected' : '' }}>{{ __('Male') }}</option>
                        <option value="female" {{ old('gender', $student->gender) == 'female' ? 'selected' : '' }}>{{ __('Female') }}</option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Nationality') }}</label>
                    <input type="text" name="nationality" value="{{ old('nationality', $student->nationality) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Place of Birth') }}</label>
                    <input type="text" name="place_of_birth" value="{{ old('place_of_birth', $student->place_of_birth) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Region of Origin') }}</label>
                    <select name="region_of_origin" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                        <option value="">{{ __('Select') }}</option>
                        @foreach(array_unique(array_filter(['Adamawa', 'Centre', 'East', 'Far North', 'Littoral', 'North', 'North West', 'South', 'South West', 'West', $student->region_of_origin])) as $region)
                            <option value="{{ $region }}" @selected(old('region_of_origin', $student->region_of_origin) === $region)>{{ $region }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Religion') }}</label>
                    <select name="religion" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                        <option value="">{{ __('Select') }}</option>
                        {{-- The words of the registration form, and whatever else is on file: saving must not empty it. --}}
                        @foreach(array_unique(array_filter(['Christianity', 'Islam', 'Traditional', 'Other', $student->religion])) as $r)
                            <option value="{{ $r }}" @selected(old('religion', $student->religion) === $r)>{{ __($r) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Phone') }}</label>
                    <input type="text" name="phone" value="{{ old('phone', $student->phone) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Email') }}</label>
                    <input type="email" name="email" value="{{ old('email', $student->email) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Town') }}</label>
                    <input type="text" name="town" value="{{ old('town', $student->town) }}" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Previous School') }}</label>
                    <input type="text" name="previous_school" value="{{ old('previous_school', $student->previous_school) }}" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Previous Class') }}</label>
                    <input type="text" name="previous_class" value="{{ old('previous_class', $student->previous_class) }}" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Home Address') }}</label>
                    <input type="text" name="home_address" value="{{ old('home_address', $student->home_address) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Status') }} <span class="text-red-500">*</span></label>
                    @if($student->hasLeft())
                        <input type="hidden" name="status" value="{{ say_code($student->status) }}">
                        <p class="px-4 py-2 border border-gray-200 rounded-lg bg-gray-50 text-sm text-gray-700">{{ __(ucfirst($student->status)) }}@if($student->withdrawal_date) · {{ $student->withdrawal_date->format('d/m/Y') }}@endif</p>
                        @can('student-exit.readmit')<a href="{{ route('admin.students.returning', $student) }}" class="text-xs text-teal-600 hover:text-teal-700">{{ __('Bring back into a class') }}</a>@endcan
                    @else
                    <select name="status" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none" required>
                        @foreach(['active','suspended'] as $s)
                            <option value="{{ $s }}" {{ old('status', $student->status) == $s ? 'selected' : '' }}>{{ __(ucfirst($s)) }}</option>
                        @endforeach
                    </select>
                    @can('student-exit.create')<a href="{{ route('admin.students.exit', $student) }}" class="text-xs text-teal-600 hover:text-teal-700">{{ __('Leaving the school? Record it here') }}</a>@endcan
                    @endif
                    @error('status') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>
        </div>

        {{-- Health: what the school should know in an emergency --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-4">
            <h3 class="text-lg font-semibold text-gray-700 mb-4 border-b border-gray-200 pb-2">{{ __('Health') }}</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Blood Group') }}</label>
                        <select name="blood_group" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                            <option value="">{{ __('Select') }}</option>
                            @foreach(array_unique(array_filter(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', $student->blood_group])) as $bg)
                                <option value="{{ $bg }}" @selected(old('blood_group', $student->blood_group) === $bg)>{{ $bg }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1" for="allergies">{{ __('Allergies') }}</label>
                        <textarea name="allergies" id="allergies" rows="2" maxlength="1000" placeholder="{{ __('e.g. groundnuts, penicillin') }}" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">{{ old('allergies', $student->allergies) }}</textarea>
                        @error('allergies') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1" for="medical_conditions">{{ __('Illnesses to know about') }}</label>
                        <textarea name="medical_conditions" id="medical_conditions" rows="2" maxlength="1000" placeholder="{{ __('e.g. asthma, sickle cell') }}" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">{{ old('medical_conditions', $student->medical_conditions) }}</textarea>
                        @error('medical_conditions') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1" for="special_needs">{{ __('Special needs') }}</label>
                        <textarea name="special_needs" id="special_needs" rows="2" maxlength="1000" placeholder="{{ __('e.g. sits in front, hearing') }}" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">{{ old('special_needs', $student->special_needs) }}</textarea>
                        @error('special_needs') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
            </div>
        </div>

        {{-- Photo and papers: brought after the first day (round 4, P9) --}}
        <div id="papers" class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-4">
            <h3 class="text-lg font-semibold text-gray-700 mb-4 border-b border-gray-200 pb-2">{{ __('Photo and papers') }}</h3>
            <p class="text-sm text-gray-500 mb-4">{{ __('Choose a file only for what has come. What is on file stays until another takes its place.') }}</p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach(['photo' => __('Passport Photo')] + \App\Models\Student::paperLabelsHere() + ['transfer_certificate' => __('Transfer Certificate'), 'medical_certificate' => __('Medical Certificate')] as $paper => $label)
                    <div class="p-3 bg-gray-50 rounded-lg">
                        <label class="block text-sm font-medium text-gray-700" for="{{ $paper }}_file">{{ $label }}
                            @if($student->$paper)
                                <a href="{{ $paper === 'photo' ? asset('storage/'.$student->photo) : private_file_url('student', $student, $paper) }}" target="_blank" class="text-xs text-blue-600 hover:underline">{{ __('on file, open it') }}</a>
                            @endif
                        </label>
                        <input type="file" name="{{ $paper }}_file" id="{{ $paper }}_file" accept="{{ $paper === 'photo' ? 'image/*' : '.pdf,.jpg,.jpeg,.png' }}" class="mt-1 block w-full text-sm text-gray-500">
                        @if($student->$paper)
                            <label class="mt-2 flex items-center gap-2 text-xs text-gray-600"><input type="checkbox" name="take_off[]" value="{{ $paper }}" @checked(in_array($paper, (array) old('take_off', [])))> {{ __('It belongs to another pupil: take it off this record') }}</label>
                        @endif
                        @error($paper.'_file') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
                @endforeach
            </div>
        </div>

        {{-- Enrollment --}}
        @if($currentSession && $student->currentEnrollment)
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-4">
            <h3 class="text-lg font-semibold text-gray-700 mb-4 border-b border-gray-200 pb-2">{{ __('Current Enrollment') }}</h3>
            <p class="text-sm text-gray-500 mb-3">{{ __('Session') }}: <strong>{{ $currentSession->name }}</strong></p>
            @if($student->currentEnrollment->closedReason())
                <p class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-enrolment-closed>{{ $student->currentEnrollment->closedReason() }}</p>
            @endif
            @error('class_section_id') <p class="mb-3 text-sm text-red-600">{{ $message }}</p> @enderror
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Class') }}</label>
                    <select name="class_section_id" onchange="window.offerStreams?.()" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                        @foreach($classSections as $cs)
                            <option value="{{ $cs->id }}" data-streams="{{ implode(',', $cs->streamChoices()) }}" {{ old('class_section_id', $student->currentEnrollment->class_section_id) == $cs->id ? 'selected' : '' }}>{{ $cs->name }}</option>
                        @endforeach
                    </select>
                </div>
                @if($streams->isNotEmpty())
                {{-- Only for a class with several streams (offerStreams below). --}}
                <div id="stream-of-class" @if(! $classSections->firstWhere('id', old('class_section_id', $student->currentEnrollment->class_section_id))?->streamChoices()) style="display:none" @endif>
                    <label for="stream_id" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Stream') }}</label>
                    <select name="stream_id" id="stream_id" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                        <option value="">{{ __('Which stream?') }}</option>
                        @foreach($streams as $stream)
                            <option value="{{ $stream->id }}" @selected((int) old('stream_id', $student->currentEnrollment->stream_id) === $stream->id)>{{ $stream->name }}</option>
                        @endforeach
                    </select>
                    @error('stream_id') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <script>
                function offerStreams() {
                    const stream = document.getElementById('stream_id');
                    const has = (document.querySelector('select[name="class_section_id"]').selectedOptions[0]?.dataset.streams || '').split(',').filter(Boolean);
                    document.getElementById('stream-of-class').style.display = has.length ? '' : 'none';
                    Array.from(stream.options).forEach((o) => { o.hidden = o.disabled = o.value !== '' && !has.includes(o.value); });
                    if (stream.selectedOptions[0]?.disabled) stream.value = '';
                }
                </script>
                @endif
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Residence Type') }}</label>
                    <select name="residence_type" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                        <option value="day" {{ old('residence_type', $student->currentEnrollment->residence_type) == 'day' ? 'selected' : '' }}>{{ __('Day') }}</option>
                        <option value="boarding" {{ old('residence_type', $student->currentEnrollment->residence_type) == 'boarding' ? 'selected' : '' }}>{{ __('Boarding') }}</option>
                        <option value="half_boarding" {{ old('residence_type', $student->currentEnrollment->residence_type) == 'half_boarding' ? 'selected' : '' }}>{{ __('Half Boarding') }}</option>
                    </select>
                </div>
            </div>
        </div>
        @endif

        {{-- Guardian Information --}}
        @php $g = $student->guardian; @endphp
        <div id="parents" class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-4">
            <h3 class="text-lg font-semibold text-gray-700 mb-4 border-b border-gray-200 pb-2">{{ __('Parent / Guardian Information') }}</h3>
            @if(($oddPhones ?? collect())->isNotEmpty())
                <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-odd-phones>
                    <p>{{ __('These numbers on file are not one dialable number. Saving keeps them as they are; correct them when you can, one number per box:') }}</p>
                    <ul class="list-disc pl-5 mt-1">@foreach($oddPhones as $label => $number)<li>{{ $label }}: {{ $number }}</li>@endforeach</ul>
                </div>
            @endif
            @if(($sharedWith ?? collect())->isNotEmpty())
                <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-shared-family>
                    {{ __('These details belong to a family record shared with :names. A change here changes it for all of them.', ['names' => $sharedWith->map(fn ($c) => $c->full_name)->implode(', ')]) }}
                    @if($student->guardian)
                        {{ __('If this child is not of that family, use Not this family on the') }} <a href="{{ route('admin.parent-portal.duplicates') }}" class="underline">{{ __('family check') }}</a>.
                    @endif
                </div>
            @endif

            <h4 class="text-sm font-semibold text-gray-600 mb-3">{{ __("Father's Details") }}</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Full Name') }}</label>
                    <input type="text" name="father_name" value="{{ old('father_name', $g?->father_name) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Phone') }}</label>
                    <input type="text" name="father_phone" value="{{ old('father_phone', $g?->father_phone) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Email') }}</label>
                    <input type="email" name="father_email" value="{{ old('father_email', $g?->father_email) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Occupation') }}</label>
                    <input type="text" name="father_occupation" value="{{ old('father_occupation', $g?->father_occupation) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Address') }}</label>
                    <input type="text" name="father_address" value="{{ old('father_address', $g?->father_address) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
            </div>

            <h4 class="text-sm font-semibold text-gray-600 mb-3">{{ __("Mother's Details") }}</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Full Name') }}</label>
                    <input type="text" name="mother_name" value="{{ old('mother_name', $g?->mother_name) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Phone') }}</label>
                    <input type="text" name="mother_phone" value="{{ old('mother_phone', $g?->mother_phone) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Email') }}</label>
                    <input type="email" name="mother_email" value="{{ old('mother_email', $g?->mother_email) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Occupation') }}</label>
                    <input type="text" name="mother_occupation" value="{{ old('mother_occupation', $g?->mother_occupation) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Address') }}</label>
                    <input type="text" name="mother_address" value="{{ old('mother_address', $g?->mother_address) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
            </div>

            <h4 class="text-sm font-semibold text-gray-600 mb-3">{{ __('Other Guardian') }}</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Full Name') }}</label>
                    <input type="text" name="guardian_name" value="{{ old('guardian_name', $g?->guardian_name) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Relationship') }}</label>
                    <input type="text" name="guardian_relationship" value="{{ old('guardian_relationship', $g?->guardian_relationship) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Phone') }}</label>
                    <input type="text" name="guardian_phone" value="{{ old('guardian_phone', $g?->guardian_phone) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Email') }}</label>
                    <input type="email" name="guardian_email" value="{{ old('guardian_email', $g?->guardian_email) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
            </div>

            <h4 class="text-sm font-semibold text-gray-600 mb-3">{{ __('Emergency Contact') }} <span class="text-red-500">*</span></h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Contact Name') }} <span class="text-red-500">*</span></label>
                    <input type="text" name="emergency_contact_name" value="{{ old('emergency_contact_name', $g?->emergency_contact_name) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none" required>
                    @error('emergency_contact_name') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Phone') }} <span class="text-red-500">*</span></label>
                    <input type="text" name="emergency_contact_phone" value="{{ old('emergency_contact_phone', $g?->emergency_contact_phone) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none" required>
                    @error('emergency_contact_phone') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Relationship') }}</label>
                    <input type="text" name="emergency_contact_relationship" value="{{ old('emergency_contact_relationship', $g?->emergency_contact_relationship) }}"
                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
            </div>
        </div>

        {{-- Submit --}}
        <div class="flex items-center justify-end space-x-3">
            <a href="{{ route('admin.students.show', $student) }}" class="px-4 py-2 text-sm text-gray-600 hover:text-gray-800 transition">{{ __('Cancel') }}</a>
            <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-6 py-2.5 rounded-lg text-sm font-medium transition">
                {{ __('Update Student') }}
            </button>
        </div>
    </form>
</div>
@endsection
