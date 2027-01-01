@extends('layouts.admin')

@section('title', __('Marks Entry'))
@section('breadcrumb', __('Examinations') . ' > ' . __('Marks Entry'))

@section('content')
<div class="space-y-6">
    {{-- Header --}}
    <div>
        <h1 class="text-2xl font-bold text-gray-900">{{ __('Marks Entry') }}</h1>
        <p class="mt-1 text-sm text-gray-500">{{ __('Select class, subject & sequence, then enter student marks') }}</p>
    </div>

    @if(($nurseryClasses ?? 0) > 0)
    <div class="bg-sky-50 border border-sky-200 rounded-lg px-4 py-3 text-sm text-sky-900 flex flex-col sm:flex-row sm:items-center gap-3">
        <p class="flex-1">{{ trans_choice('{1} The nursery class is not listed here: nursery children are assessed by competence, not marked.|[2,*] The :count nursery classes are not listed here: nursery children are assessed by competence, not marked.', $nurseryClasses, ['count' => $nurseryClasses]) }}</p>
        <a href="{{ route('admin.nursery.index') }}" class="font-medium underline underline-offset-2 whitespace-nowrap">{{ __('Nursery Assessment') }}</a>
    </div>
    @endif

    {{-- Alerts --}}
    @if(session('error'))
    <div class="bg-red-50 border border-red-200 rounded-lg p-4">
        <div class="flex items-center">
            <svg class="w-5 h-5 text-red-500 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <span class="text-red-800 text-sm font-medium">{{ session('error') }}</span>
        </div>
    </div>
    @endif
    @if($errors->any())
    <div class="bg-red-50 border border-red-200 rounded-lg p-4">
        <ul class="list-disc list-inside text-sm text-red-700">
            @foreach($errors->all() as $error)
            <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
    @endif


    @include('admin.marks._left-open')

    {{-- My assigned subjects, as cards. A tap on a sequence opens its grid. --}}
    @if($cards->isNotEmpty())
    @php $finished = $cards->where('done', true)->count(); @endphp
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden" x-data="{ open: {{ $filtered ? 'false' : 'true' }}, showDone: {{ $showDone ? 'true' : 'false' }} }">
        <div class="bg-slate-800 text-white px-4 sm:px-5 py-3 flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <h2 class="font-semibold">{{ __('My assigned subjects') }}</h2>
                <p class="text-xs text-indigo-100">{{ $current?->name ?? '' }} · {{ trans_choice('{1} :count subject|[2,*] :count subjects', $cards->count(), ['count' => $cards->count()]) }}@if($finished) · {{ trans_choice('{1} :count finished|[2,*] :count finished', $finished, ['count' => $finished]) }}@endif</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if($cardTerms->count() > 1)
                    <div class="flex rounded-lg bg-white/10 p-0.5 text-xs">
                        @foreach($cardTerms as $t)
                            <a href="{{ route('admin.marks.index', ['cards_term' => $t->id]) }}" class="px-2.5 py-1 rounded-md {{ $cardsTerm?->id === $t->id ? 'bg-white text-indigo-800 font-semibold' : 'text-white/90 hover:bg-white/10' }}">{{ $t->name }}</a>
                        @endforeach
                    </div>
                @endif
                @if($finished)
                    <button type="button" @click="showDone = !showDone" class="text-xs px-2.5 py-1 rounded-md bg-white/10 hover:bg-white/20" x-text="showDone ? @js(__('Hide finished')) : @js(__('Show finished'))"></button>
                @endif
                <button type="button" @click="open = !open" class="text-xs px-2.5 py-1 rounded-md bg-white/10 hover:bg-white/20" x-text="open ? @js(__('Hide')) : @js(__('Show'))"></button>
            </div>
        </div>
        <div x-show="open" x-cloak class="p-4 sm:p-5">
            @if($finished === $cards->count())
                <div x-show="!showDone" class="text-center py-6">
                    <p class="font-semibold text-emerald-700">{{ __('All your marks for :term are approved.', ['term' => $cardsTerm?->name]) }}</p>
                    <button type="button" @click="showDone = true" class="mt-2 text-sm text-indigo-700 hover:underline">{{ __('Show finished') }}</button>
                </div>
            @endif
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                @foreach($cards as $card)
                    <div @if($card['done']) x-show="showDone" x-cloak @endif class="flex min-w-0">
                        @include('admin.marks._subject-card', ['card' => $card, 'term' => $cardsTerm])
                    </div>
                @endforeach
            </div>
        </div>
    </div>
    @endif

    {{-- Filter Bar: folds to one line once a grid is open, so a teacher on a
         phone lands on the pupils, not on seven dropdowns. With cards above,
         it starts folded: the filters are the way to anything else. --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 sm:p-6" x-data="{ open: {{ ($filtered && $classSection && $subject && $sequence) || $cards->isNotEmpty() ? 'false' : 'true' }} }">
        @if($filtered && $classSection && $subject && $sequence)
        <div x-show="!open" class="flex items-center justify-between gap-3">
            <p class="text-sm text-gray-700 min-w-0 truncate"><span class="font-semibold">{{ $classSection->name }}</span> · {{ $subject->name }} · {{ $sequence->name }}</p>
            <button type="button" @click="open = true" class="shrink-0 text-sm font-medium text-teal-700 hover:text-teal-900">{{ __('Change') }}</button>
        </div>
        @elseif($cards->isNotEmpty())
        <div x-show="!open" class="flex items-center justify-between gap-3">
            <p class="text-sm text-gray-500">{{ __('Or choose a class, subject and sequence with the filters.') }}</p>
            <button type="button" @click="open = true" class="shrink-0 text-sm font-medium text-teal-700 hover:text-teal-900">{{ __('Filters') }}</button>
        </div>
        @endif
        <form method="GET" action="{{ route('admin.marks.index') }}" id="filterForm" x-show="open" x-cloak>
            {{-- Row 1: Session, Educational System, Form, Section --}}
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-4">
                {{-- Session --}}
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Session') }} <span class="text-red-500">*</span></label>
                    <select name="academic_session_id" id="sessionSelect" required
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white"
                            style="appearance: auto; -webkit-appearance: menulist;">
                        <option value="">{{ __('— Select Session —') }}</option>
                        @foreach($sessions as $s)
                        <option value="{{ $s->id }}" {{ $sessionId == $s->id ? 'selected' : '' }}>
                            {{ $s->name }}
                        </option>
                        @endforeach
                    </select>
                </div>

                {{-- Educational System: only when the school has classes in both --}}
                <div class="{{ $forms->pluck('education_system')->unique()->count() <= 1 ? 'hidden' : '' }}">
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Educational System') }} <span class="text-red-500">*</span></label>
                    <select name="education_system" id="eduSystemSelect" required
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white"
                            style="appearance: auto; -webkit-appearance: menulist;">
                        <option value="english" {{ ($educationSystem ?? 'english') === 'english' ? 'selected' : '' }}>{{ __('English') }}</option>
                        <option value="french" {{ ($educationSystem ?? '') === 'french' ? 'selected' : '' }}>{{ __('French') }}</option>
                    </select>
                </div>

                {{-- Form --}}
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Class') }} <span class="text-red-500">*</span></label>
                    <select name="form_id" id="formSelect" required
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white"
                            style="appearance: auto; -webkit-appearance: menulist;">
                        <option value="">{{ __('— Select Class —') }}</option>
                        @foreach($forms as $form)
                        <option value="{{ $form->id }}" data-system="{{ $form->education_system }}"
                                {{ $formId == $form->id ? 'selected' : '' }}>
                            {{ $form->name }}
                        </option>
                        @endforeach
                    </select>
                </div>

                {{-- Section --}}
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Section') }} <span class="text-red-500">*</span></label>
                    <select name="class_section_id" id="sectionSelect" required
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white"
                            style="appearance: auto; -webkit-appearance: menulist;">
                        <option value="">{{ __('— Select Section —') }}</option>
                        @foreach($classSections as $cs)
                        <option value="{{ $cs->id }}" {{ $classSectionId == $cs->id ? 'selected' : '' }}>
                            {{ $cs->name }}
                        </option>
                        @endforeach
                    </select>
                </div>
            </div>

            {{-- Row 2: Subject, Term, Sequence, Load Button --}}
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                {{-- Subject --}}
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Subject') }} <span class="text-red-500">*</span></label>
                    <select name="subject_id" id="subjectSelect" required
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white"
                            style="appearance: auto; -webkit-appearance: menulist;">
                        <option value="">{{ __('— Select Subject —') }}</option>
                        @foreach($subjects as $subj)
                        <option value="{{ $subj->id }}" {{ $subjectId == $subj->id ? 'selected' : '' }}>
                            {{ $subj->name }} ({{ $subj->code }})
                        </option>
                        @endforeach
                    </select>
                </div>

                {{-- Term --}}
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Term') }} <span class="text-red-500">*</span></label>
                    <select name="term_id" id="termSelect" required
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white"
                            style="appearance: auto; -webkit-appearance: menulist;">
                        <option value="">{{ __('— Select Term —') }}</option>
                        @foreach($terms as $t)
                        <option value="{{ $t->id }}" {{ $termId == $t->id ? 'selected' : '' }}>
                            {{ $t->name }}
                        </option>
                        @endforeach
                    </select>
                </div>

                {{-- Sequence --}}
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Sequence') }} <span class="text-red-500">*</span></label>
                    <select name="sequence_id" id="sequenceSelect" required
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white"
                            style="appearance: auto; -webkit-appearance: menulist;">
                        <option value="">{{ __('— Select Sequence —') }}</option>
                        @foreach($sequences as $seq)
                        <option value="{{ $seq->id }}" {{ $sequenceId == $seq->id ? 'selected' : '' }}>
                            {{ $seq->name }}
                        </option>
                        @endforeach
                    </select>
                </div>

                {{-- Load Button --}}
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">&nbsp;</label>
                    <button type="submit" id="loadBtn"
                            class="w-full inline-flex items-center justify-center px-6 py-2.5 text-white rounded-lg font-medium text-sm transition"
                            style="background-color: #0ea5e9;"
                            onmouseover="this.style.backgroundColor='#0284c7'"
                            onmouseout="this.style.backgroundColor='#0ea5e9'">
                        <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                        {{ __('Load') }}
                    </button>
                </div>
            </div>
        </form>
    </div>

    @if($filtered && $classSection && $subject && $sequence)
    {{-- Marks Entry Card --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">

        {{-- Info Bar --}}
        <div class="px-6 py-4 border-b border-gray-200" style="background-color: #f8fafc;">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h2 class="text-lg font-semibold text-gray-900">{{ $classSection->name }} — {{ $subject->name }} ({{ $subject->code }})</h2>
                    <p class="text-sm text-gray-500 mt-0.5">
                        {{ $sessions->firstWhere('id', $sessionId)->name ?? '' }} &bull;
                        {{ $sequence->name }} &bull;
                        @if((float) $coefficient !== 1.0)
                        {{ __('Coefficient') }}: <strong>{{ $coefficient }}</strong> &bull;
                        @endif
                        {{ $enrollments->count() }} {{ __('student(s)') }}
                    </p>
                </div>
                <div class="flex items-center gap-3">
                    @if($submission)
                    @php
                        $statusStyles = [
                            'draft' => 'background-color: #f3f4f6; color: #374151;',
                            'submitted' => 'background-color: #dbeafe; color: #1d4ed8;',
                            'approved' => 'background-color: #dcfce7; color: #15803d;',
                            'returned' => 'background-color: #fee2e2; color: #b91c1c;',
                        ];
                    @endphp
                    <span class="inline-flex px-3 py-1 text-xs font-semibold rounded-full" style="{{ $statusStyles[$submission->status] ?? '' }}">
                        {{ __(ucfirst($submission->status)) }}
                    </span>
                    @endif
                </div>
            </div>

            @if($submission && $submission->status === 'returned' && $submission->admin_comment)
            <div class="mt-3 p-3 rounded-lg text-sm" style="background-color: #fee2e2; border: 1px solid #fecaca; color: #b91c1c;">
                <strong>{{ __('Returned:') }}</strong> {{ $submission->admin_comment }}
            </div>
            @endif
        </div>

        @if($enrollments->isEmpty())
        {{-- No students --}}
        <div class="p-12 text-center">
            <svg class="w-16 h-16 mx-auto text-gray-300 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
            <h3 class="text-lg font-medium text-gray-600 mb-1">{{ __('No students found') }}</h3>
            <p class="text-sm text-gray-400">{{ __('No active students in this section have this subject enrolled.') }}</p>
        </div>
        @else

        @php
            $__canCorrect = $submission && in_array($submission->status, ['approved', 'published'], true)
                && auth()->user()->can('results-control.correct');
        @endphp

        {{-- The office types this subject from the paper sheets (Staff Duties), and who typed what. --}}
        @if($typedByOffice && ! $mayType)
        <div class="mx-6 mt-4 rounded-lg px-4 py-2.5 text-sm bg-sky-50 border border-sky-200 text-sky-900" data-typed-by-office>
            {{ __(':name types the marks of this subject from the paper mark sheets. Hand yours to them; you can read the sheet here.', ['name' => $typedByOffice->full_name]) }}
        </div>
        @endif
        @if($submission && $submission->typed_by && (int) $submission->typed_by !== (int) $submission->teacher_id && $submission->typist)
        <div class="mx-6 mt-4 rounded-lg px-4 py-2.5 text-sm bg-slate-50 border border-slate-200 text-slate-700" data-typed-by>
            {{ __('Typed in by :typist for :teacher.', ['typist' => $submission->typist->full_name, 'teacher' => $submission->teacher?->full_name ?? '—']) }}
        </div>
        @endif

        {{-- When entry closes for this sequence this year (Exam Sequences screen). --}}
        @if($deadline)
        <div class="mx-6 mt-4 rounded-lg px-4 py-2.5 text-sm {{ $deadline->isClosed() ? 'bg-red-50 border border-red-200 text-red-800' : 'bg-slate-50 border border-slate-200 text-slate-700' }}" data-deadline>
            @if($deadline->isClosed())
                <strong>{{ __('Mark entry closed on :date.', ['date' => $deadline->closes_on->format('d/m/Y')]) }}</strong>
                @can('results-control.deadline')
                    {{ __('You can still enter and submit these marks; teachers cannot.') }}
                @else
                    {{ __('Ask the principal or deputy to enter these marks or to move the deadline.') }}
                @endcan
            @else
                {{ __('Mark entry for this sequence closes at the end of :date.', ['date' => $deadline->closes_on->format('d/m/Y')]) }}
            @endif
        </div>
        @endif

        {{-- Marks Form --}}
        <form method="POST" action="{{ route('admin.marks.save') }}" id="marksForm">
            @csrf
            <input type="hidden" name="class_section_id" value="{{ $classSection->id }}">
            <input type="hidden" name="subject_id" value="{{ $subject->id }}">
            <input type="hidden" name="sequence_id" value="{{ $sequence->id }}">

            @if($mayType && $asksCompetence && in_array($submission->status, ['draft', 'returned'], true))
            <div class="px-6 py-4">
                @include('admin.marks._competence')
            </div>
            @endif

            <div class="overflow-x-auto">
                {{-- data-grid: Up and Down move between pupils (shell.js). --}}
                <table class="w-full text-sm" data-grid>
                    <thead>
                        <tr style="background-color: #1e293b; color: #fff;">
                            <th class="px-4 py-3 text-left w-12 font-medium">{{ __('S/N') }}</th>
                            <th class="hidden sm:table-cell px-4 py-3 text-left font-medium">{{ __('Matricule') }}</th>
                            <th class="px-4 py-3 text-left font-medium">{{ __('Student Name') }}</th>
                            <th class="px-4 py-3 text-center w-36 font-medium">{{ __('Marks') }} (/{{ number_format($maxMark, 0) }})</th>
                            <th class="px-4 py-3 text-center w-20 font-medium">{{ __('Absent') }}</th>
                            <th class="hidden md:table-cell px-4 py-3 text-center w-20 font-medium">{{ __('Grade') }}</th>
                            <th class="hidden md:table-cell px-4 py-3 text-center w-24 font-medium">{{ __('Note') }}</th>
                            @if($__canCorrect)
                            <th class="px-4 py-3 text-center w-24 font-medium">{{ __('Correct') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($enrollments as $i => $enrollment)
                        @php
                            $mark = $existingMarks[$enrollment->id] ?? null;
                            $isLocked = ! $mayType || ($submission && ! in_array($submission->status, ['draft', 'returned'], true));
                            // Shown as typed: 12, 9.5, 9.75 (stored with two decimals).
                            $score = $mark && !$mark->is_absent && $mark->score !== null ? rtrim(rtrim((string) $mark->score, '0'), '.') : '';
                            $absent = $mark && $mark->is_absent;
                            // What the box holds as drawn: sent back as "was", so the
                            // save can tell an untouched box from a changed one (R4).
                            $was = $absent ? 'ABS' : $score;
                            // Both this teacher and a colleague changed it: redraw what
                            // this teacher sent, and ask which to keep. "was" becomes the
                            // saved value shown, so a third change asks again.
                            $conflict = session('mark_conflicts')[$enrollment->id] ?? null;
                            if ($conflict) {
                                $score = $conflict['mine_score'];
                                $absent = (bool) $conflict['mine_absent'];
                                $was = $conflict['saved_was'];
                            }
                            $rowBg = $i % 2 === 0 ? '' : 'background-color: #f9fafb;';
                        @endphp
                        <tr style="{{ $rowBg }}" id="row-{{ $enrollment->id }}">
                            <td class="px-4 py-2.5 text-gray-400 font-medium">{{ $i + 1 }}</td>
                            <td class="hidden sm:table-cell px-4 py-2.5 text-gray-500 font-mono text-xs">{{ $enrollment->student->student_id }}</td>
                            <td class="px-4 py-2.5 font-medium text-gray-800">
                                {{ $enrollment->student->full_name }}
                            </td>
                            <td class="px-4 py-2.5 text-center">
                                {{-- Rows keyed by pupil: a pupil joining or leaving the class
                                     between two pages cannot move a mark onto a neighbour. --}}
                                <input type="hidden" name="marks[{{ $enrollment->id }}][enrollment_id]" value="{{ $enrollment->id }}">
                                <input type="hidden" name="marks[{{ $enrollment->id }}][was]" value="{{ $was }}">
                                <input type="number"
                                       name="marks[{{ $enrollment->id }}][score]"
                                       id="score-{{ $enrollment->id }}"
                                       value="{{ $score }}"
                                       min="0" max="{{ $maxMark }}" step="{{ \App\Support\MarkStep::attribute($score) }}" inputmode="decimal"
                                       class="w-24 px-2 py-1.5 border border-gray-300 rounded text-center text-sm focus:ring-2 focus:ring-blue-500 outline-none score-input"
                                       data-row="{{ $enrollment->id }}"
                                       placeholder="0 - {{ number_format($maxMark, 0) }}"
                                       aria-label="{{ __('Mark for :name', ['name' => $enrollment->student->full_name]) }}"
                                       {{ $isLocked ? 'disabled' : '' }}
                                       {{ $absent ? 'disabled' : '' }}>
                                @if($conflict)
                                    <div class="mt-1 text-left text-xs text-amber-900 bg-amber-50 border border-amber-200 rounded px-2 py-1" data-conflict="{{ $enrollment->id }}">
                                        <input type="hidden" name="asked[{{ $enrollment->id }}]" value="1">
                                        {{ __('Yours :yours; saved :saved by :who at :time.', $conflict) }}
                                        <label class="block"><input type="radio" name="resolve[{{ $enrollment->id }}]" value="mine" required> {{ __('Keep mine') }}</label>
                                        <label class="block"><input type="radio" name="resolve[{{ $enrollment->id }}]" value="saved" required> {{ __('Keep the saved mark') }}</label>
                                    </div>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-center">
                                <input type="checkbox"
                                       name="marks[{{ $enrollment->id }}][is_absent]"
                                       value="1"
                                       id="absent-{{ $enrollment->id }}"
                                       class="w-5 h-5 border-gray-300 rounded absent-checkbox"
                                       aria-label="{{ __('Absent') }}"
                                       style="accent-color: #dc2626;"
                                       data-row="{{ $enrollment->id }}"
                                       {{ $absent ? 'checked' : '' }}
                                       {{ $isLocked ? 'disabled' : '' }}>
                            </td>
                            <td class="hidden md:table-cell px-4 py-2.5 text-center">
                                <span id="grade-{{ $enrollment->id }}"
                                      class="inline-flex px-2 py-0.5 text-xs font-semibold rounded-full"
                                      style="{{ $mark && $mark->is_absent ? 'background-color: #fee2e2; color: #b91c1c;' : ($mark && $mark->grade ? 'background-color: #dbeafe; color: #1d4ed8;' : 'color: #9ca3af;') }}">
                                    {{ $mark && $mark->is_absent ? 'ABS' : ($mark->grade ?? '—') }}
                                </span>
                            </td>
                            <td class="hidden md:table-cell px-4 py-2.5 text-center" id="note-{{ $enrollment->id }}">
                                @if($mark && $mark->score !== null && !$mark->is_absent)
                                    @if($mark->score >= $passMark)
                                    <span class="text-xs font-medium" style="color: #15803d;">{{ __('Pass') }}</span>
                                    @else
                                    <span class="text-xs font-medium" style="color: #b91c1c;">{{ __('Fail') }}</span>
                                    @endif
                                @elseif($mark && $mark->is_absent)
                                    <span class="text-xs font-medium" style="color: #d97706;">{{ __('Absent') }}</span>
                                @else
                                    <span class="text-gray-300">—</span>
                                @endif
                            </td>
                            @if($__canCorrect)
                            <td class="px-4 py-2.5 text-center">
                                <button type="button" data-correct
                                        data-enrollment="{{ $enrollment->id }}"
                                        data-name="{{ $enrollment->student->full_name }}"
                                        data-score="{{ $mark && ! $mark->is_absent ? $mark->score : '' }}"
                                        data-absent="{{ $mark && $mark->is_absent ? '1' : '0' }}"
                                        class="text-xs font-medium text-amber-700 hover:text-amber-900 underline">{{ __('Correct') }}</button>
                            </td>
                            @endif
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Stats Bar --}}
            @if($submission && $submission->marks_entered > 0)
            <div class="px-6 py-3 border-t border-gray-100 flex flex-wrap gap-6 text-sm" style="background-color: #f8fafc;">
                <div><span class="text-gray-500">{{ __('Entered:') }}</span> <strong>{{ $submission->marks_entered }}</strong> / {{ $submission->total_students }}</div>
                <div><span class="text-gray-500">{{ __('Class Average:') }}</span> <strong>{{ $submission->class_average !== null ? number_format($submission->class_average, 2) : '—' }}</strong></div>
                <div><span class="text-gray-500">{{ __('Highest:') }}</span> <strong style="color: #15803d;">{{ $submission->highest_mark !== null ? \App\Models\SchoolSetting::writeMark($submission->highest_mark) : '—' }}</strong></div>
                <div><span class="text-gray-500">{{ __('Lowest:') }}</span> <strong style="color: #b91c1c;">{{ $submission->lowest_mark !== null ? \App\Models\SchoolSetting::writeMark($submission->lowest_mark) : '—' }}</strong></div>
                <div><span class="text-gray-500">{{ __('Pass Rate:') }}</span> <strong>{{ $submission->pass_rate !== null ? number_format($submission->pass_rate, 1) . '%' : '—' }}</strong></div>
            </div>
            @endif

            {{-- Action Buttons --}}
            @if($mayType && (!$submission || in_array($submission->status, ['draft', 'returned'])))
            <div class="px-6 py-4 border-t border-gray-200 flex flex-wrap items-center gap-3">
                <button type="submit"
                        class="inline-flex items-center px-5 py-2 text-white rounded-lg text-sm font-medium transition"
                        style="background-color: #1e293b;"
                        onmouseover="this.style.backgroundColor='#334155'"
                        onmouseout="this.style.backgroundColor='#1e293b'">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    {{ __('Save Marks') }}
                </button>
                <label class="inline-flex items-center gap-2 text-xs text-gray-600"><input type="checkbox" name="clear_blanks" value="1" class="rounded"> {{ __('Erase saved marks left blank') }}</label>
            </div>
            @endif
        </form>

        {{-- What was assessed is no mark: a sheet sent in without it need not come back. --}}
        @if($asksCompetence && ! in_array($submission->status, ['draft', 'returned'], true) && $mayType
            && ($submission->status !== 'published' || auth()->user()->can('results-control.correct')))
        <form method="POST" action="{{ route('admin.marks.competence', $submission) }}" class="px-6 py-4 border-t border-gray-200">
            @csrf
            @method('PUT')
            @include('admin.marks._competence')
            <button type="submit" class="mt-3 bg-[#1e293b] hover:bg-[#334155] text-white px-5 py-2 rounded-lg text-sm font-medium">{{ __('Save the competency') }}</button>
        </form>
        @endif

        {{-- One mark changed after approval, with the reason (MarkCorrectionService). --}}
        @if($__canCorrect)
        <dialog id="correctDialog" style="margin: auto; border: none; border-radius: 12px; padding: 0; width: min(440px, 92vw); box-shadow: 0 20px 50px rgba(0,0,0,0.25);">
            <form method="POST" action="{{ route('admin.marks.correct', $submission) }}" style="padding: 20px;">
                @csrf
                <input type="hidden" name="enrollment_id" id="correctEnrollment">
                <h3 class="text-base font-bold text-gray-900">{{ __('Correct a mark') }}: <span id="correctName"></span></h3>
                <p class="text-xs text-gray-500 mt-1">{{ __('These marks are :status. The sheet stays as it is; the change is recorded with your reason, and the report cards are recalculated.', ['status' => __(ucfirst($submission->status))]) }}</p>
                <p class="text-sm text-gray-700 mt-3">{{ __('On the sheet now') }}: <strong id="correctNow"></strong></p>
                <div class="mt-3 flex items-center gap-4">
                    <label class="text-sm font-medium text-gray-700">{{ __('New mark') }}
                        <input type="number" name="score" id="correctScore" min="0" max="{{ $maxMark }}" step="{{ \App\Support\MarkStep::attribute() }}" class="ml-2 w-24 px-2 py-1 border border-gray-300 rounded text-center">
                    </label>
                    <label class="text-sm text-gray-700 flex items-center gap-1.5">
                        <input type="checkbox" name="is_absent" value="1" id="correctAbsent"> {{ __('Absent') }}
                    </label>
                </div>
                <label for="correctReason" class="block text-sm font-medium text-gray-700 mt-3">{{ __('Reason') }}</label>
                <textarea name="reason" id="correctReason" rows="3" required minlength="10" maxlength="500" class="w-full mt-1 px-3 py-2 border border-gray-300 rounded-lg text-sm"
                          placeholder="{{ __('e.g. Script re-marked: two questions had not been added in.') }}"></textarea>
                <div class="flex justify-end gap-2 mt-4">
                    <button type="button" onclick="document.getElementById('correctDialog').close()" class="px-4 py-2 border border-gray-300 rounded-lg text-sm">{{ __('Cancel') }}</button>
                    <button type="submit" class="px-4 py-2 rounded-lg text-sm font-semibold text-white" style="background-color: #b45309;">{{ __('Correct the mark') }}</button>
                </div>
            </form>
        </dialog>
        <script>
        document.addEventListener('click', (e) => {
            const b = e.target.closest('[data-correct]');
            if (!b) return;
            const absent = b.dataset.absent === '1';
            document.getElementById('correctEnrollment').value = b.dataset.enrollment;
            document.getElementById('correctName').textContent = b.dataset.name;
            document.getElementById('correctNow').textContent = absent ? @json(__('Absent')) : (b.dataset.score || '—');
            const score = document.getElementById('correctScore');
            const box = document.getElementById('correctAbsent');
            score.value = absent ? '' : b.dataset.score;
            box.checked = absent;
            score.disabled = absent;
            box.onchange = () => { score.disabled = box.checked; if (box.checked) score.value = ''; };
            document.getElementById('correctReason').value = '';
            document.getElementById('correctDialog').showModal();
            score.focus();
        });
        </script>
        @endif

        @if($corrections->isNotEmpty())
        <div class="px-6 pb-4" data-corrections>
            <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-2">{{ __('Corrected after approval') }}</h4>
            <ul class="space-y-1 text-sm text-gray-700">
                @foreach($corrections as $c)
                <li>
                    <span class="text-gray-400">{{ $c->created_at->format('d/m/Y H:i') }}</span>
                    &middot; <strong>{{ $c->mark?->enrollment?->student?->full_name }}</strong>:
                    {{ \App\Models\MarkCorrection::describe($c->old_score, $c->old_absent) }} → {{ \App\Models\MarkCorrection::describe($c->new_score, $c->new_absent) }}
                    &middot; {{ $c->reason }} <span class="text-gray-400">({{ $c->correctedBy?->full_name ?? '—' }})</span>
                </li>
                @endforeach
            </ul>
        </div>
        @endif

        {{-- A returned sheet is corrected and sent back the same way; without
             'returned' here the teacher could fix it but never resubmit it. --}}
        @if($mayType && $submission && in_array($submission->status, ['draft', 'returned'], true) && $submission->marks_entered > 0)
        @php $__resubmit = $submission->status === 'returned'; @endphp
        <div class="px-6 pb-4 flex flex-wrap items-center gap-3">
            @php $__confirm1 = [
                      'title' => $__resubmit ? __('Resubmit these marks?') : __('Submit these marks?'),
                      'warning' => __('The sheet goes to the Vice Principal for approval. You cannot change a mark until it is approved or returned to you.'),
                      'rows' => [[__('Class'), $classSection->name ?? ''], [__('Subject'), $subject->name ?? ''], [__('Sequence'), $sequence->name ?? ''], [__('Marks entered'), $submission->marks_entered.' / '.$submission->total_students]],
                      'issues' => $withoutMark->isNotEmpty() ? [['level' => 'warn', 'text' => trans_choice('{1} :count student has no mark and is not marked absent.|[2,*] :count students have no mark and are not marked absent.', $withoutMark->count(), ['count' => $withoutMark->count()]).' '.$withoutMark->implode(', ')]] : [],
                      'check' => 'marksUnsaved',
                      'tick' => __('I have checked every mark on this sheet.'),
                      'confirm' => $__resubmit ? __('Yes, resubmit for approval') : __('Yes, submit for approval'),
                  ]; @endphp
            <form method="POST" action="{{ route('admin.marks.submit', $submission) }}" class="inline"
                  data-confirm='@json($__confirm1)'>
                @csrf
                <input type="hidden" name="without_mark" value="{{ $withoutMark->count() }}">
                <button type="submit"
                        class="inline-flex items-center px-5 py-2 text-white rounded-lg text-sm font-medium transition"
                        style="background-color: #2563eb;"
                        onmouseover="this.style.backgroundColor='#1d4ed8'"
                        onmouseout="this.style.backgroundColor='#2563eb'">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    {{ $__resubmit ? __('Resubmit for Approval') : __('Submit for Approval') }}
                </button>
            </form>
        </div>
        @endif

        @if($submission && $submission->status === 'submitted' && auth()->user()->can('marks-entry.edit'))
        <div class="px-6 pb-4 flex flex-wrap items-center gap-3">
            @php $__confirm2 = [
                      'title' => __('Approve these marks?'),
                      'warning' => __('Approved marks go into report cards. The teacher can no longer change them.'),
                      'rows' => [[__('Class'), $classSection->name ?? ''], [__('Subject'), $subject->name ?? ''], [__('Sequence'), $sequence->name ?? ''], [__('Marks entered'), $submission->marks_entered.' / '.$submission->total_students], [__('Class Average:'), $submission->class_average !== null ? number_format($submission->class_average, 2) : '—'], [__('Pass Rate:'), $submission->pass_rate !== null ? number_format($submission->pass_rate, 1).'%' : '—']],
                      'issues' => $withoutMark->isNotEmpty() ? [['level' => 'warn', 'text' => trans_choice('{1} :count student has no mark and is not marked absent.|[2,*] :count students have no mark and are not marked absent.', $withoutMark->count(), ['count' => $withoutMark->count()]).' '.$withoutMark->implode(', ')]] : [],
                      'tick' => __('I have looked over these marks and they are ready for report cards.'),
                      'confirm' => __('Yes, approve'),
                  ]; @endphp
            <form method="POST" action="{{ route('admin.marks.approve', $submission) }}" class="inline"
                  data-confirm='@json($__confirm2)'>
                @csrf
                <input type="hidden" name="without_mark" value="{{ $withoutMark->count() }}">
                <button type="submit"
                        class="inline-flex items-center px-5 py-2 text-white rounded-lg text-sm font-medium transition"
                        style="background-color: #16a34a;"
                        onmouseover="this.style.backgroundColor='#15803d'"
                        onmouseout="this.style.backgroundColor='#16a34a'">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    {{ __('Approve') }}
                </button>
            </form>
            <button type="button" onclick="document.getElementById('returnModal').classList.remove('hidden')"
                    class="inline-flex items-center px-5 py-2 text-white rounded-lg text-sm font-medium transition"
                    style="background-color: #dc2626;"
                    onmouseover="this.style.backgroundColor='#b91c1c'"
                    onmouseout="this.style.backgroundColor='#dc2626'">
                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6"/></svg>
                {{ __('Return for Correction') }}
            </button>
        </div>
        @endif

        @endif {{-- enrollments not empty --}}
    </div>

    {{-- Return Modal --}}
    @if($submission && $submission->status === 'submitted')
    <div id="returnModal" class="hidden fixed inset-0 z-50 flex items-center justify-center" style="background-color: rgba(0,0,0,0.4);">
        <div class="bg-white rounded-xl shadow-xl w-full max-w-md mx-4 p-6">
            <h4 class="text-lg font-semibold text-gray-800 mb-3">{{ __('Return Marks for Correction') }}</h4>
            <form method="POST" action="{{ route('admin.marks.return', $submission) }}">
                @csrf
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Reason / Comment') }}</label>
                    <textarea name="admin_comment" rows="3" required
                              class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-red-500 outline-none"
                              placeholder="{{ __('Explain why marks are being returned...') }}"></textarea>
                </div>
                <div class="mt-4 flex justify-end gap-3">
                    <button type="button" onclick="document.getElementById('returnModal').classList.add('hidden')"
                            class="px-4 py-2 text-sm text-gray-600 hover:text-gray-800">{{ __('Cancel') }}</button>
                    <button type="submit"
                            class="px-5 py-2 text-white rounded-lg text-sm font-medium transition"
                            style="background-color: #dc2626;"
                            onmouseover="this.style.backgroundColor='#b91c1c'"
                            onmouseout="this.style.backgroundColor='#dc2626'">
                        {{ __('Return Marks') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endif

    @elseif($cards->isEmpty())
    {{-- Not filtered yet, and no cards to start from --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-12 text-center">
        <svg class="w-16 h-16 mx-auto text-gray-300 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/></svg>
        <h3 class="text-lg font-medium text-gray-600 mb-1">{{ __('Select filters to begin') }}</h3>
        <p class="text-sm text-gray-400">{{ __('Choose session, form, section, subject, term and sequence above, then click Load to enter marks.') }}</p>
    </div>
    @endif

    {{-- Recent Submissions --}}
    @if($recentSubmissions->isNotEmpty())
    <div class="bg-white rounded-xl shadow-sm border border-gray-200">
        <div class="px-6 py-4 border-b border-gray-100">
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Recent Submissions') }}</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead style="background-color: #f9fafb;">
                    <tr class="text-gray-600 uppercase text-xs">
                        <th class="px-4 py-3 text-left">{{ __('Class Section') }}</th>
                        <th class="px-4 py-3 text-left">{{ __('Subject') }}</th>
                        <th class="px-4 py-3 text-left">{{ __('Sequence') }}</th>
                        <th class="px-4 py-3 text-left">{{ __('Teacher') }}</th>
                        <th class="px-4 py-3 text-center">{{ __('Entered') }}</th>
                        <th class="px-4 py-3 text-center">{{ __('Average') }}</th>
                        <th class="px-4 py-3 text-center">{{ __('Pass Rate') }}</th>
                        <th class="px-4 py-3 text-center">{{ __('Status') }}</th>
                        <th class="px-4 py-3 text-center">{{ __('Action') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($recentSubmissions as $sub)
                    <tr class="hover:bg-gray-50">
                        <td class="px-4 py-3 font-medium">{{ $sub->classSection->name ?? '-' }}</td>
                        <td class="px-4 py-3">{{ $sub->subject->name ?? '-' }}</td>
                        <td class="px-4 py-3">{{ $sub->sequence->name ?? '-' }}</td>
                        <td class="px-4 py-3">{{ $sub->teacher ? trim(($sub->teacher->first_name ?? '') . ' ' . ($sub->teacher->last_name ?? '')) : '-' }}@if($sub->typist && (int) $sub->typed_by !== (int) $sub->teacher_id)<span class="block text-xs text-gray-400">{{ __('typed by :name', ['name' => $sub->typist->full_name]) }}</span>@endif</td>
                        <td class="px-4 py-3 text-center">{{ $sub->marks_entered ?? 0 }} / {{ $sub->total_students ?? 0 }}</td>
                        <td class="px-4 py-3 text-center">{{ $sub->class_average !== null ? number_format($sub->class_average, 2) : '—' }}</td>
                        <td class="px-4 py-3 text-center">{{ $sub->pass_rate !== null ? number_format($sub->pass_rate, 1) . '%' : '—' }}</td>
                        <td class="px-4 py-3 text-center">
                            @php
                                $sColors = [
                                    'draft' => 'background-color: #f3f4f6; color: #374151;',
                                    'submitted' => 'background-color: #dbeafe; color: #1d4ed8;',
                                    'approved' => 'background-color: #dcfce7; color: #15803d;',
                                    'returned' => 'background-color: #fee2e2; color: #b91c1c;',
                                ];
                            @endphp
                            <span class="inline-flex px-2 py-0.5 text-xs font-semibold rounded-full" style="{{ $sColors[$sub->status] ?? '' }}">
                                {{ __(ucfirst($sub->status)) }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-center">
                            @php
                                $subSection = $sub->classSection;
                                $subFormId = $subSection && $subSection->form ? $subSection->form->id : '';
                            @endphp
                            <a href="{{ route('admin.marks.index', [
                                'academic_session_id' => $sessionId,
                                'form_id' => $subFormId,
                                'term_id' => $termOf[$subFormId.':'.$sub->sequence_id] ?? $sub->sequence?->term_id,
                                'education_system' => $sub->classSection?->form?->education_system ?? 'english',
                                'class_section_id' => $sub->class_section_id,
                                'subject_id' => $sub->subject_id,
                                'sequence_id' => $sub->sequence_id,
                            ]) }}"
                               class="text-xs font-medium" style="color: #2563eb;">
                                {{ in_array($sub->status, ['draft', 'returned'], true) ? __('Edit') : __('View') }}
                            </a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif
</div>

@push('scripts')
<script>
    // ── Data ──
    const allForms = @json($forms->map(fn($f) => ['id' => $f->id, 'name' => $f->name, 'education_system' => $f->education_system]));
    const baseUrl = @json(url('admin/marks'));

    function escapeHtml(t) {
        const d = document.createElement('div');
        d.textContent = t;
        return d.innerHTML;
    }

    function clearSelect(id, placeholder) {
        document.getElementById(id).innerHTML = '<option value="">' + placeholder + '</option>';
    }

    // ── Educational System → Form ──
    function filterFormsBySystem() {
        const system = document.getElementById('eduSystemSelect').value;
        const formSelect = document.getElementById('formSelect');
        const currentVal = formSelect.value;
        formSelect.innerHTML = '<option value="">' + @json(__('— Select Class —')) + '</option>';
        allForms.filter(f => f.education_system === system).forEach(f => {
            const opt = document.createElement('option');
            opt.value = f.id;
            opt.textContent = f.name;
            if (f.id == currentVal) opt.selected = true;
            formSelect.appendChild(opt);
        });
    }

    document.getElementById('eduSystemSelect').addEventListener('change', function() {
        filterFormsBySystem();
        clearSelect('sectionSelect', @json(__('— Select Section —')));
        clearSelect('subjectSelect', @json(__('— Select Subject —')));
        clearSelect('termSelect', @json(__('— Select Term —')));
        clearSelect('sequenceSelect', @json(__('— Select Sequence —')));
    });

    // ── Form → Section + Subject + Term (AJAX) ──
    document.getElementById('formSelect').addEventListener('change', function() {
        const formId = this.value;
        clearSelect('sectionSelect', @json(__('— Select Section —')));
        clearSelect('subjectSelect', @json(__('— Select Subject —')));
        clearSelect('termSelect', @json(__('— Select Term —')));
        clearSelect('sequenceSelect', @json(__('— Select Sequence —')));

        if (!formId) return;

        fetch(baseUrl + '/sections-by-form/' + formId)
            .then(r => r.json())
            .then(data => {
                let html = '<option value="">' + @json(__('— Select Section —')) + '</option>';
                data.forEach(s => { html += '<option value="' + s.id + '"' + (data.length === 1 ? ' selected' : '') + '>' + escapeHtml(s.name) + '</option>'; });
                document.getElementById('sectionSelect').innerHTML = html;
            });

        fetch(baseUrl + '/subjects-by-form/' + formId)
            .then(r => r.json())
            .then(data => {
                let html = '<option value="">' + @json(__('— Select Subject —')) + '</option>';
                data.forEach(s => { html += '<option value="' + s.id + '">' + escapeHtml(s.label) + '</option>'; });
                document.getElementById('subjectSelect').innerHTML = html;
            });

        fetch(baseUrl + '/terms-by-form/' + formId)
            .then(r => r.json())
            .then(data => {
                let html = '<option value="">' + @json(__('— Select Term —')) + '</option>';
                // The term the school is in, without asking.
                data.forEach(t => { html += '<option value="' + t.id + '"' + (t.is_current || data.length === 1 ? ' selected' : '') + '>' + escapeHtml(t.name) + '</option>'; });
                document.getElementById('termSelect').innerHTML = html;
                loadSequences();
            });
    });

    // ── Term → Sequence (AJAX), opening on the first sheet still to be filled in ──
    let asked = 0;
    function loadSequences() {
        const mine = ++asked;
        const termId = document.getElementById('termSelect').value;
        const section = document.getElementById('sectionSelect').value;
        const subject = document.getElementById('subjectSelect').value;
        const formId = document.getElementById('formSelect').value;
        clearSelect('sequenceSelect', @json(__('— Select Sequence —')));

        if (!termId || !formId) return;

        const sheet = new URLSearchParams({ class_section_id: section, subject_id: subject, academic_session_id: document.getElementById('sessionSelect').value });
        fetch(baseUrl + '/sequences-by-form-term/' + formId + '/' + termId + '?' + sheet)
            .then(r => r.json())
            .then(data => {
                let html = '<option value="">' + @json(__('— Select Sequence —')) + '</option>';
                if (mine !== asked) return; // a later choice has been made since
                const next = data.find((s) => s.waiting) || (data.length === 1 ? data[0] : null);
                data.forEach(s => { html += '<option value="' + s.id + '"' + (s === next ? ' selected' : '') + '>' + escapeHtml(s.name + (s.state ? ' · ' + s.state : '')) + '</option>'; });
                document.getElementById('sequenceSelect').innerHTML = html;
            });
    }
    ['termSelect', 'sectionSelect', 'subjectSelect', 'sessionSelect'].forEach((id) => document.getElementById(id).addEventListener('change', loadSequences));

    // ── Init ──
    filterFormsBySystem();

    // ── Grade lookup & Absent toggle ──
    @if($filtered && $gradeScales->isNotEmpty())
    const gradeScales = @json($gradeScales);

    // Highest first: the first band the mark reaches, as the server does.
    function getGrade(score) {
        for (const gs of gradeScales) {
            if (score >= parseFloat(gs.min_mark)) return gs.grade;
        }
        return '—';
    }

    function updateNote(rowId, score, isAbsent) {
        const noteTd = document.getElementById('note-' + rowId);
        if (!noteTd) return;
        if (isAbsent) {
            noteTd.innerHTML = '<span class="text-xs font-medium" style="color: #d97706;">{{ __("Absent") }}</span>';
        } else if (score !== null && !isNaN(score)) {
            noteTd.innerHTML = score >= {{ $passMark }}
                ? '<span class="text-xs font-medium" style="color: #15803d;">{{ __("Pass") }}</span>'
                : '<span class="text-xs font-medium" style="color: #b91c1c;">{{ __("Fail") }}</span>';
        } else {
            noteTd.innerHTML = '<span class="text-gray-300">—</span>';
        }
    }

    document.querySelectorAll('.score-input').forEach(input => {
        input.addEventListener('input', function() {
            const rowId = this.dataset.row;
            const gradeEl = document.getElementById('grade-' + rowId);
            const val = parseFloat(this.value);
            if (!isNaN(val) && val >= 0 && val <= {{ $maxMark }}) {
                gradeEl.textContent = getGrade(val);
                gradeEl.style.cssText = 'background-color: #dbeafe; color: #1d4ed8;';
                gradeEl.className = 'inline-flex px-2 py-0.5 text-xs font-semibold rounded-full';
                updateNote(rowId, val, false);
            } else {
                gradeEl.textContent = '—';
                gradeEl.style.cssText = 'color: #9ca3af;';
                gradeEl.className = 'inline-flex px-2 py-0.5 text-xs font-semibold rounded-full';
                updateNote(rowId, null, false);
            }
        });
    });

    document.querySelectorAll('.absent-checkbox').forEach(cb => {
        cb.addEventListener('change', function() {
            const rowId = this.dataset.row;
            const scoreInput = document.getElementById('score-' + rowId);
            const gradeEl = document.getElementById('grade-' + rowId);
            if (this.checked) {
                scoreInput.value = '';
                scoreInput.disabled = true;
                gradeEl.textContent = 'ABS';
                gradeEl.style.cssText = 'background-color: #fee2e2; color: #b91c1c;';
                gradeEl.className = 'inline-flex px-2 py-0.5 text-xs font-semibold rounded-full';
                updateNote(rowId, null, true);
            } else {
                scoreInput.disabled = false;
                gradeEl.textContent = '—';
                gradeEl.style.cssText = 'color: #9ca3af;';
                gradeEl.className = 'inline-flex px-2 py-0.5 text-xs font-semibold rounded-full';
                updateNote(rowId, null, false);
            }
        });
    });
    @endif
</script>
@endpush
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('marksForm');
    if (!form) return;
    const inputs = [...form.querySelectorAll('.score-input')];
    let dirty = false;

    inputs.forEach((input, i) => {
        // Enter goes down the column like on paper, instead of submitting
        // a half-entered class.
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const next = inputs.slice(i + 1).find((el) => !el.disabled);
                if (next) { next.focus(); next.select(); }
            }
        });
        // A French keyboard types 12,5; the field wants 12.5.
        input.addEventListener('change', () => { input.value = input.value.replace(',', '.'); });
        input.addEventListener('input', () => { dirty = true; });
    });
    form.querySelectorAll('.absent-checkbox').forEach((c) => c.addEventListener('change', () => { dirty = true; }));
    form.addEventListener('submit', () => { dirty = false; });
    window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
});
</script>
@endpush

<script>
    // A mark typed but not saved is lost if the sheet is submitted.
    window.marksUnsaved = function () {
        const changed = [...document.querySelectorAll('#marksForm input[type=number], #marksForm input[type=checkbox]')]
            .filter((el) => el.type === 'checkbox' ? el.checked !== el.defaultChecked : el.value !== el.defaultValue).length;
        return changed ? [{ level: 'stop', text: @json(__('Some marks on the sheet have been changed but not saved. Click Save Marks first.')) }] : [];
    };
</script>
@endsection
