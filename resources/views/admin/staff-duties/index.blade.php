@extends('layouts.admin')
@section('title', __('Staff Duties'))
@section('breadcrumb', __('Academics > Staff Duties'))

@section('content')
@php $canEdit = auth()->user()->can('class-section.edit'); @endphp
<div class="space-y-5">
    <div>
        <h2 class="text-lg font-semibold text-gray-800">{{ __('Staff Duties') }}</h2>
        <p class="text-sm text-gray-500 mt-0.5 max-w-3xl">
            {{ __('Someone who types the marks of classes they do not teach: the office collecting the paper mark sheets from the teachers, for example. They see those mark sheets on Marks Entry and nothing more. The marks stay the subject teacher\'s, the sheet says who typed them, and someone else still approves them.') }}
        </p>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200">
        <div class="px-5 py-3 border-b border-gray-100 flex items-center justify-between">
            <h3 class="font-semibold text-gray-800">{{ __('Who types marks for the teachers') }}</h3>
            <a href="{{ route('admin.teaching-assignments.index') }}" class="text-sm text-teal-700 hover:underline">{{ __('Who Teaches What') }} &rarr;</a>
        </div>
        @if($duties->isEmpty())
            <p class="px-5 py-8 text-center text-sm text-gray-500">{{ __('Nobody yet. Each teacher types the marks of their own subjects.') }}</p>
        @else
            <div class="divide-y divide-gray-100">
                @foreach($duties as $rows)
                <div class="px-5 py-3" data-duty-holder="{{ $rows->first()->user_id }}">
                    <p class="font-medium text-gray-800">{{ $rows->first()->user?->full_name }} <span class="text-xs text-gray-400 font-normal">{{ $rows->first()->user?->roleLabels() }}</span></p>
                    <ul class="mt-1.5 space-y-1">
                        @foreach($rows as $duty)
                        <li class="flex flex-wrap items-center gap-2 text-sm text-gray-700">
                            <span>{{ $duty->reaches() }}</span>
                            @if($duty->teacher_keeps_entry)
                                <span class="text-xs px-2 py-0.5 rounded-full bg-slate-100 text-slate-600">{{ __('The teacher may type them too') }}</span>
                            @else
                                <span class="text-xs px-2 py-0.5 rounded-full bg-sky-100 text-sky-800">{{ __('Only they type them') }}</span>
                            @endif
                            @if($canEdit)
                            <form method="POST" action="{{ route('admin.staff-duties.destroy', $duty) }}" class="inline" data-ask="{{ __('Take this duty away?') }}">
                                @csrf @method('DELETE')
                                <button type="submit" class="text-xs text-red-600 hover:underline">{{ __('Remove') }}</button>
                            </form>
                            @endif
                        </li>
                        @endforeach
                    </ul>
                </div>
                @endforeach
            </div>
        @endif
    </div>

    @if($canEdit)
    <form method="POST" action="{{ route('admin.staff-duties.store') }}" class="bg-white rounded-xl shadow-sm border border-gray-200 p-5 space-y-4">
        @csrf
        <h3 class="font-semibold text-gray-800">{{ __('Give someone marks to type') }}</h3>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label for="duty-user" class="block text-xs font-medium text-gray-600 mb-1">{{ __('Member of staff') }}</label>
                <select id="duty-user" name="user_id" required style="appearance:auto;" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 bg-white">
                    <option value="">{{ __('— Choose —') }}</option>
                    @foreach($staff as $person)
                        <option value="{{ $person->id }}" @selected((int) old('user_id') === $person->id)>{{ $person->full_name }} ({{ $person->roleLabels() }})</option>
                    @endforeach
                </select>
                <p class="text-xs text-gray-400 mt-1">{{ __('The principal and administrators type any marks already.') }}</p>
            </div>
            <div>
                <label for="duty-subject" class="block text-xs font-medium text-gray-600 mb-1">{{ __('Subjects') }}</label>
                <select id="duty-subject" name="subject_id" style="appearance:auto;" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 bg-white">
                    <option value="">{{ __('Every subject of those classes') }}</option>
                    @foreach($subjects as $subject)
                        <option value="{{ $subject->id }}" @selected((int) old('subject_id') === $subject->id)>{{ __('Only :subject', ['subject' => $subject->name]) }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div>
            <p class="block text-xs font-medium text-gray-600 mb-2">{{ __('Classes') }}</p>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                @foreach($forms as $form)
                <div class="border border-gray-200 rounded-lg px-3 py-2" x-data="{ all: {{ in_array($form->id, old('forms', [])) ? 'true' : 'false' }} }">
                    <label class="flex items-center gap-2 text-sm font-medium text-gray-800">
                        <input type="checkbox" name="forms[]" value="{{ $form->id }}" x-model="all" class="rounded"> {{ __(':form — every class', ['form' => $form->name]) }}
                    </label>
                    <div class="mt-1 ml-6 flex flex-wrap gap-x-4 gap-y-1" x-show="!all">
                        @foreach($form->classSections as $section)
                        <label class="flex items-center gap-1.5 text-sm text-gray-600">
                            <input type="checkbox" name="sections[]" value="{{ $section->id }}" @checked(in_array($section->id, old('sections', []))) class="rounded"> {{ $section->name }}
                        </label>
                        @endforeach
                    </div>
                </div>
                @endforeach
            </div>
        </div>

        <label class="flex items-start gap-2 text-sm text-gray-700">
            <input type="checkbox" name="teacher_keeps_entry" value="1" @checked(old('teacher_keeps_entry', '1')) class="rounded mt-0.5">
            <span>{{ __('The subject teacher may still type these marks') }}
                <span class="block text-xs text-gray-500">{{ __('Untick it when the school has the office type them alone: the teacher then reads the sheet but cannot type on it, so two people do not type the same marks.') }}</span>
            </span>
        </label>

        <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-5 py-2 rounded-lg text-sm font-medium">{{ __('Give the duty') }}</button>
    </form>
    @endif
</div>
@endsection
