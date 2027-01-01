@extends('layouts.admin')
@section('title', __('My Classes'))
@section('breadcrumb', __('Dashboard'))

{{--
    A teacher's own desk: a welcome that says how their day stands, today's
    periods in order with the one in progress and the next one marked, what
    only the class teacher does (the register and the remarks), every subject
    they teach as a card that opens straight into its marks, their week, and
    what the school has told its staff. Built by DashboardController::teacher().
--}}

@php
    $time = fn ($entry) => substr((string) ($entry->start_time ?? $entry->slot?->start_time), 0, 5);
    $until = fn ($entry) => substr((string) ($entry->end_time ?? $entry->slot?->end_time), 0, 5);
    $subjectCards = $cards->where('nursery', false);

    $now = now();
    $part = $now->hour < 12 ? __('morning') : ($now->hour < 17 ? __('afternoon') : __('evening'));

    // Where the day stands: each period is finished, in progress, next, or later.
    $clock = $now->format('H:i');
    $states = $today->mapWithKeys(fn ($entry, $i) => [$i => $until($entry) <= $clock ? 'done' : ($time($entry) <= $clock ? 'now' : 'later')]);
    $nowIndex = $states->search('now');
    $nextIndex = $states->search('later');
    if ($nextIndex !== false) $states[$nextIndex] = 'next';
    $periodNow = $nowIndex !== false ? $today[$nowIndex] : null;
    $periodNext = $nextIndex !== false ? $today[$nextIndex] : null;
    $subjectOf = fn ($entry) => $entry->subject?->name ?? $entry->subject?->code ?? '';

    // The school week, Monday first; Saturday only if something is taught on it.
    $days = collect(['monday' => __('Monday'), 'tuesday' => __('Tuesday'), 'wednesday' => __('Wednesday'), 'thursday' => __('Thursday'), 'friday' => __('Friday'), 'saturday' => __('Saturday')])
        ->filter(fn ($label, $day) => $day !== 'saturday' || $week->where('day_of_week', 'saturday')->isNotEmpty());
    $todayKey = strtolower($now->englishDayOfWeek);
@endphp

@section('content')
@include('admin.partials.dashboard-style')
<div class="et-dash">

    {{-- ══ Masthead ══ --}}
    <header id="welcome-card" class="et-mast">
        <div class="et-date" aria-hidden="true">
            <span class="et-date-day">{{ $now->format('j') }}</span>
            <span class="et-date-week">{{ $now->translatedFormat('l') }}</span>
            <span class="et-date-month">{{ $now->translatedFormat('M Y') }}</span>
        </div>

        <div class="et-mast-main">
            <p class="et-eyebrow">{{ $school?->school_name }}</p>
            <h1 class="et-greet">{{ __('Good :part, :name', ['part' => $part, 'name' => auth()->user()->first_name]) }}</h1>
            <p class="et-lede">
                @if($periodNow)
                    {!! __('You are teaching :subject to :class now, until :end.', [
                        'subject' => '<strong>' . e($subjectOf($periodNow)) . '</strong>',
                        'class' => '<strong>' . e($periodNow->classSection?->name) . '</strong>',
                        'end' => e($until($periodNow)),
                    ]) !!}
                @elseif($periodNext)
                    {!! __('Your next period is :subject with :class at :time.', [
                        'subject' => '<strong>' . e($subjectOf($periodNext)) . '</strong>',
                        'class' => '<strong>' . e($periodNext->classSection?->name) . '</strong>',
                        'time' => e($time($periodNext)),
                    ]) !!}
                @elseif($today->isNotEmpty())
                    {{ __('That was your last period today. Thank you for your work.') }}
                @else
                    {{ today()->isWeekend() ? __('No school today.') : __('No period on your timetable today.') }}
                @endif
                @if($todo > 0)
                    {{ trans_choice('{1} :count thing is waiting for you below.|[2,*] :count things are waiting for you below.', $todo, ['count' => $todo]) }}
                @else
                    {{ __('Nothing is waiting for you. Everything due is done.') }}
                @endif
            </p>
        </div>

        <div class="et-mast-side">
            @if($currentSession)
                <span class="et-chip">{{ $currentSession->name }}{{ $term ? ' · ' . $term->name : '' }}</span>
            @endif
            <a href="{{ route('admin.timetable.teacher-schedule', ['teacher_id' => auth()->id()]) }}" class="et-link">{{ __('My Timetable') }} →</a>
        </div>
    </header>

    {{-- The day and the week, in three numbers --}}
    <div class="et-trio">
        <div><b>{{ $today->count() }}</b><span>{{ __('Periods today') }}</span></div>
        <div><b>{{ $subjectCards->count() }}</b><span>{{ __('Subjects I teach') }}</span></div>
        <a href="{{ route('admin.timetable.teacher-schedule', ['teacher_id' => auth()->id()]) }}"><b>{{ $week->count() }}</b><span>{{ __('Periods a week') }}</span></a>
    </div>

    @if($cards->isEmpty() && $duties->isEmpty())
        <div class="et-panel" style="padding: 36px 24px; text-align: center">
            <h3 class="et-panel-title">{{ __('You have no class yet.') }}</h3>
            <p class="et-item-text" style="max-width: 52ch; margin: 6px auto 0">{{ __('The head teacher assigns classes and subjects. Once that is done, your classes appear here with their registers and marks.') }}</p>
        </div>
    @endif

    <div class="et-row">
        {{-- Today's periods, in order --}}
        <div class="et-panel et-wide">
            <div class="et-panel-head">
                <h3 class="et-panel-title">{{ __("Today's periods") }}</h3>
                <span class="et-note">{{ $now->translatedFormat('l') }}</span>
            </div>
            @if($today->isEmpty())
                <div class="et-empty" style="color: var(--et-faint)">{{ today()->isWeekend() ? __('No school today.') : __('No period on your timetable today.') }}</div>
            @else
                <ol class="et-timeline">
                    @foreach($today as $i => $entry)
                        @php $state = $states[$i]; @endphp
                        <li class="et-period is-{{ $state }}">
                            <div class="et-period-time"><b>{{ $time($entry) }}</b><span>{{ $until($entry) }}</span></div>
                            <div class="et-node" aria-hidden="true"></div>
                            <div>
                                <p class="et-period-title">
                                    @if($entry->subject?->code)<span class="et-code">{{ $entry->subject->code }}</span>@endif{{ $entry->subject?->name }}
                                    @if($state === 'now')<span class="et-pill good">{{ __('Now') }}</span>
                                    @elseif($state === 'next')<span class="et-pill accent">{{ __('Next') }}</span>
                                    @elseif($state === 'done')<span class="et-pill quiet">{{ __('Finished') }}</span>@endif
                                </p>
                                <p class="et-period-meta">{{ $entry->classSection?->name }}@if($entry->room) · {{ $entry->room->name }}@endif</p>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>

        {{-- What only the class teacher does --}}
        <div class="et-panel">
            <div class="et-panel-head"><h3 class="et-panel-title">{{ __('My class') }}</h3></div>
            @forelse($duties as $d)
                <div class="et-duty">
                    <p class="et-duty-name">{{ $d['section']->name }} <span>· {{ trans_choice('{0} no pupils|{1} :count pupil|[2,*] :count pupils', $d['pupils'], ['count' => $d['pupils']]) }}</span></p>
                    @can('attendance.mark')
                        <a href="{{ route('admin.attendance.index', ['class_section_id' => $d['section']->id]) }}">
                            <span class="et-item-title" style="font-weight:500">{{ __("Today's register") }}</span>
                            @if($d['register_taken'])
                                <span class="et-pill good">{{ __('Taken') }} · {{ __(':n absent', ['n' => $d['absent_today']]) }}</span>
                            @else
                                <span class="et-pill warn">{{ __('Not taken yet') }}</span>
                            @endif
                        </a>
                    @endcan
                    @if($term)
                        <a href="{{ route('admin.report-cards.remarks', ['class_section_id' => $d['section']->id, 'term_id' => $term->id]) }}">
                            <span class="et-item-title" style="font-weight:500">{{ __('Report card remarks') }}</span>
                            <span class="et-link">{{ __('Write') }} &rarr;</span>
                        </a>
                    @endif
                </div>
            @empty
                <div class="et-empty" style="color: var(--et-faint)">{{ __('You are not class teacher of a class.') }}</div>
            @endforelse
        </div>
    </div>

    @include('admin.marks._left-open')

    {{-- My subjects, as cards --}}
    @if($cards->isNotEmpty())
        <section>
            <div class="et-section-head">
                <h2 class="et-section-title">{{ __('My subjects') }}{{ $term ? ' · '.$term->name : '' }}</h2>
                @canany(['marks-entry.view', 'marks-entry.duty'])<a href="{{ route('admin.marks.index') }}" class="et-link">{{ __('Marks Entry') }} &rarr;</a>@endcanany
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                @foreach($cards as $card)
                    @include('admin.marks._subject-card', ['card' => $card, 'term' => $term])
                @endforeach
            </div>
        </section>
    @endif

    {{-- The week --}}
    @if($week->isNotEmpty())
        <section>
            <div class="et-section-head">
                <h2 class="et-section-title">{{ __('My week') }}</h2>
                <a href="{{ route('admin.timetable.teacher-schedule', ['teacher_id' => auth()->id()]) }}" class="et-link">{{ __('My Timetable') }} →</a>
            </div>
            <div class="et-week" style="--et-days: {{ $days->count() }}">
                @foreach($days as $day => $label)
                    @php $slots = $week->where('day_of_week', $day)->sortBy(fn ($e) => $time($e))->values(); @endphp
                    <div class="et-weekday {{ $day === $todayKey ? 'is-today' : '' }} {{ $slots->isEmpty() ? 'is-empty' : '' }}">
                        <div class="et-weekday-name">{{ $label }}</div>
                        @forelse($slots as $slot)
                            <div class="et-slot" title="{{ $slot->subject?->name }}">
                                <b>{{ $time($slot) }} · {{ $slot->subject?->code ?: $slot->subject?->name }}</b>
                                <span>{{ $slot->classSection?->name }}@if($slot->room) · {{ $slot->room->name }}@endif</span>
                            </div>
                        @empty
                            <div class="et-slot-none">—</div>
                        @endforelse
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    @if($notices->isNotEmpty())
        <div class="et-panel">
            <div class="et-panel-head"><h3 class="et-panel-title">{{ __('Notices for staff') }}</h3></div>
            <ul class="et-list">
                @foreach($notices as $notice)
                    <li style="display:flex;justify-content:space-between;gap:12px"><span class="et-item-title">{{ $notice->title }}</span> <span class="et-when">{{ optional($notice->published_at)->format('d M') }}</span></li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
@endsection
