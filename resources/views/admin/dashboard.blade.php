@extends('layouts.admin')

@section('title', __('Dashboard'))

{{--
    The head teacher's and the office's first screen, laid out like a day book:
    today's date in the margin, a greeting that says how the day stands, then
    what is waiting for a decision (only what is actually waiting), the
    questions asked first thing (registers, marks, money, pupils), what the
    school has told its staff and what is coming up, and the day's work.

    A teacher whose view is limited to their own classes gets
    admin.dashboard-teacher instead (DashboardController::teacher()).
--}}

@section('content')
@include('admin.partials.dashboard-style')
@php
    $me = auth()->user();
    $now = now();
    $part = $now->hour < 12 ? __('morning') : ($now->hour < 17 ? __('afternoon') : __('evening'));
    $g = $glance;
    $schoolDay = ! today()->isWeekend();

    // What is waiting on this person: only what they may act on, only above zero.
    $canWaiting = false;
    $waiting = [];
    if ($g) {
        $missing = $g['registers']['missing'];
        foreach ([
            ['attendance.view', $schoolDay ? $missing->count() : 0, 'admin.attendance.index', __('Registers not taken today'),
                $missing->take(4)->join(', ') . ($missing->count() > 4 ? '…' : ''), 'warn'],
            ['marks-entry.edit', $g['waiting']['marks'], 'admin.exam-publishing.index', __('Marks to approve'), __('Mark sheets handed in by teachers'), ''],
            ['parent-portal.view', $g['waiting']['parent_payments'], 'admin.parent-payments.index', __('Parent payments to check'), __('Sent by parents from their portal'), 'warn'],
            ['admission.view', $g['waiting']['applications'], 'admin.admissions.applications.index', __('Applications to review'), __('Waiting for a decision'), ''],
        ] as [$permission, $count, $route, $label, $note, $tone]) {
            if (! $me->can($permission)) continue;
            $canWaiting = true;
            if ($count > 0) $waiting[] = compact('count', 'route', 'label', 'note', 'tone');
        }
    }
    $waitingTotal = count($waiting);
    $term = $g['marks']['term'] ?? null;
@endphp

<div class="et-dash">

    {{-- The change of term or year, near or overdue (TermChange::reminder). --}}
    @if($termReminder ?? null)
        <a href="{{ route('admin.term-change.index') }}" id="term-reminder"
           style="display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:14px; padding:12px 16px; border-radius:10px; text-decoration:none; font-size:0.875rem;
                  {{ $termReminder['tone'] === 'due' ? 'background:#fff7ed; border:1px solid #fdba74; color:#9a3412;' : 'background:#f0f9ff; border:1px solid #bae6fd; color:#075985;' }}">
            <span>{{ $termReminder['text'] }}</span>
            <span style="white-space:nowrap; font-weight:600; text-decoration:underline;">{{ $termReminder['kind'] === 'year' ? __('Change of school year') : __('Change of term') }} →</span>
        </a>
    @endif

    {{-- ══ Masthead ══ --}}
    <header id="welcome-card" class="et-mast">
        <div class="et-date" aria-hidden="true">
            <span class="et-date-day">{{ $now->format('j') }}</span>
            <span class="et-date-week">{{ $now->translatedFormat('l') }}</span>
            <span class="et-date-month">{{ $now->translatedFormat('M Y') }}</span>
        </div>

        <div class="et-mast-main">
            <p class="et-eyebrow">{{ $school?->school_name ?? 'EduTrustSchool Management System' }}</p>
            <h1 class="et-greet">{{ __('Good :part, :name', ['part' => $part, 'name' => $me->first_name]) }}</h1>
            <p class="et-lede">
                @if(! $currentSession)
                    {{ __('No active academic session.') }} <a href="{{ route('admin.sessions.create') }}">{{ __('Create one') }}</a>
                @else
                    @if($canWaiting)
                        @if($waitingTotal)
                            {{ trans_choice('{1} One thing is waiting on you today.|[2,*] :count things are waiting on you today.', $waitingTotal, ['count' => $waitingTotal]) }}
                        @else
                            {{ __('Nothing is waiting on you today. Everything is up to date.') }}
                        @endif
                    @else
                        {{ __('Here is the school today.') }}
                    @endif
                    @if($g && $schoolDay && $g['registers']['classes'] > 0 && $me->can('attendance.view'))
                        {{ __(':taken of :classes registers have been taken so far.', ['taken' => $g['registers']['taken'], 'classes' => $g['registers']['classes']]) }}
                    @endif
                @endif
            </p>
        </div>

        <div class="et-mast-side">
            @if($currentSession)
                <span class="et-chip">{{ $currentSession->name }}{{ $term ? ' · ' . $term->name : '' }}</span>
            @endif
            <span class="et-note">{{ $now->translatedFormat('l j F Y') }}</span>
        </div>
    </header>

    <x-setup-notice />
    <x-out-of-scope-notice />

    {{-- ══ Today at a glance ══ --}}
    <section aria-labelledby="et-glance-title">
        <div class="et-section-head">
            <h2 class="et-section-title" id="et-glance-title">{{ __('Today at a glance') }}</h2>
        </div>
        <div class="et-row">
            @if($canWaiting)
            <div class="et-panel">
                <div class="et-panel-head">
                    <h3 class="et-panel-title">{{ __('Waiting for you') }}</h3>
                </div>
                @if($waitingTotal)
                    <ul class="et-todo">
                        @foreach($waiting as $item)
                        <li>
                            <a href="{{ route($item['route']) }}">
                                <span class="et-count {{ $item['tone'] }}">{{ number_format($item['count']) }}</span>
                                <span>
                                    <span class="et-todo-label">{{ $item['label'] }}</span>
                                    @if($item['note'])<span class="et-todo-note">{{ $item['note'] }}</span>@endif
                                </span>
                                <svg class="et-chev" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                            </a>
                        </li>
                        @endforeach
                    </ul>
                @else
                    <div class="et-empty">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        {{ __('Nothing is waiting on you today. Everything is up to date.') }}
                    </div>
                @endif
            </div>
            @endif

            <div class="et-figures et-wide">
                @if($g)
                    @can('attendance.view')
                    @php
                        $registerShare = $g['registers']['classes'] > 0 ? round($g['registers']['taken'] / $g['registers']['classes'] * 100) : 0;
                    @endphp
                    <a href="{{ route('admin.attendance.index') }}" class="et-figure">
                        <p class="et-figure-label">{{ __("Today's registers") }}</p>
                        <p class="et-figure-value">{{ $g['registers']['taken'] }} <small>/ {{ $g['registers']['classes'] }}</small></p>
                        <div class="et-meter" aria-hidden="true"><span class="{{ $registerShare >= 100 ? 'good' : 'accent' }}" style="width: {{ $registerShare }}%"></span></div>
                        <p class="et-figure-sub">
                            @if($g['registers']['missing']->isNotEmpty())
                                {{ __('Not taken: :list', ['list' => $g['registers']['missing']->take(4)->join(', ') . ($g['registers']['missing']->count() > 4 ? '…' : '')]) }}
                            @elseif($g['registers']['classes'] > 0)
                                {{ __('Every class has its register.') }}
                            @else
                                {{ __('No pupils are enrolled yet.') }}
                            @endif
                        </p>
                        @if($stats['present_today'] + $stats['absent_today'] > 0)
                            <div class="et-key"><span class="good">{{ __(':n present', ['n' => number_format($stats['present_today'])]) }}</span><span class="bad">{{ __(':n absent', ['n' => number_format($stats['absent_today'])]) }}</span></div>
                        @endif
                    </a>
                    @endcan

                    @can('marks-entry.view')
                    <a href="{{ $g['marks']['term'] ? route('admin.analytics.readiness', ['term_id' => $g['marks']['term']->id]) : route('admin.marks.index') }}" class="et-figure">
                        <p class="et-figure-label">{{ __('Marks this term') }}</p>
                        @if($g['marks']['expected'] > 0)
                            <p class="et-figure-value">{{ $g['marks']['percent'] }}%</p>
                            <div class="et-meter" aria-hidden="true"><span class="{{ $g['marks']['percent'] >= 100 ? 'good' : 'accent' }}" style="width: {{ min(100, $g['marks']['percent']) }}%"></span></div>
                            <p class="et-figure-sub">{{ __(':done of :total subject-sequences approved', ['done' => $g['marks']['done'], 'total' => $g['marks']['expected']]) }}{{ $g['marks']['term'] ? ' · ' . $g['marks']['term']->name : '' }}</p>
                        @else
                            <p class="et-figure-value is-blank">—</p>
                            <p class="et-figure-sub">{{ __('Nothing to mark yet: no class has pupils, subjects and sequences for this term.') }}</p>
                        @endif
                    </a>
                    @endcan

                    @can('fee-report.view')
                    <a href="{{ route('admin.fee-reports.index') }}" class="et-figure">
                        <p class="et-figure-label">{{ __('Fees collected this year') }}</p>
                        @if($g['fees']['billed'] > 0)
                            <p class="et-figure-value">{{ $g['fees']['rate'] }}%</p>
                            <div class="et-meter" aria-hidden="true"><span class="good" style="width: {{ min(100, $g['fees']['rate']) }}%"></span></div>
                            <p class="et-figure-sub">{{ __(':paid of :billed · :today today', ['paid' => format_amount($g['fees']['paid']), 'billed' => format_amount($g['fees']['billed']), 'today' => format_amount($g['fees']['today'])]) }}</p>
                        @else
                            <p class="et-figure-value is-blank">—</p>
                            <p class="et-figure-sub">{{ __('Nothing billed yet this year.') }}</p>
                        @endif
                    </a>
                    @endcan
                @endif

                @php $pupilsTag = $me->can('student.view') ? 'a' : 'div'; @endphp
                <{{ $pupilsTag }} @if($pupilsTag === 'a') href="{{ route('admin.students.index') }}" @endif class="et-figure">
                    <p class="et-figure-label">{{ __('Active Students') }}</p>
                    <p class="et-figure-value">{{ number_format($stats['active_students']) }}</p>
                    <p class="et-figure-sub">
                        <b>{{ number_format($stats['total_classes']) }}</b> {{ __('Active Classes') }}
                        · <b>{{ number_format($stats['total_teachers']) }}</b> {{ __('Teachers') }}
                        @if($stats['total_staff']) · <b>{{ number_format($stats['total_staff']) }}</b> {{ __('other staff') }}@endif
                    </p>
                </{{ $pupilsTag }}>
            </div>
        </div>
    </section>

    {{-- ══ What the school has told its staff, and the calendar ══ --}}
    @if($notices->isNotEmpty() || $events->isNotEmpty())
    <section class="et-row">
        <div class="et-panel et-wide">
            <div class="et-panel-head">
                <h3 class="et-panel-title">{{ __('For staff') }}</h3>
                @can('announcement.view')
                    <a href="{{ route('admin.announcements.index') }}" class="et-link">{{ __('Notice Board') }} →</a>
                @endcan
            </div>
            @if($notices->isNotEmpty())
                <ul class="et-list">
                    @foreach($notices as $notice)
                    <li>
                        <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start">
                            <div style="min-width:0">
                                @if($notice->category)
                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ $notice->category->badgeClasses() }}">{{ $notice->category->name }}</span>
                                @endif
                                <span class="et-item-title">{{ $notice->title }}</span>
                                <p class="et-item-text">{{ \Illuminate\Support\Str::limit($notice->body, 140) }}</p>
                            </div>
                            <span class="et-when">{{ $notice->published_at?->diffForHumans() }}</span>
                        </div>
                    </li>
                    @endforeach
                </ul>
            @else
                <div class="et-empty">{{ __('Nothing has been posted for staff.') }}</div>
            @endif
        </div>

        <div class="et-panel">
            <div class="et-panel-head">
                <h3 class="et-panel-title">{{ __('Coming up') }}</h3>
                @can('event.view')
                    <a href="{{ route('admin.events.index') }}" class="et-link">{{ __('School Calendar') }} →</a>
                @endcan
            </div>
            @if($events->isNotEmpty())
                <ul class="et-list">
                    @foreach($events as $event)
                    <li class="et-cal">
                        <span class="et-cal-date" aria-hidden="true"><b>{{ $event->starts_on->format('j') }}</b><span>{{ $event->starts_on->translatedFormat('M') }}</span></span>
                        <span style="min-width:0">
                            <span class="et-item-title">{{ $event->title }}</span>
                            <p class="et-item-text">{{ $event->whenLabel() }}@if($event->venue) · {{ $event->venue }}@endif</p>
                        </span>
                        @if($event->isRunning())<span class="et-pill good">{{ __('On now') }}</span>@endif
                    </li>
                    @endforeach
                </ul>
            @else
                <div class="et-empty">{{ __('Nothing is scheduled.') }}</div>
            @endif
        </div>
    </section>
    @endif

    {{-- ══ The day's work, not setup ══ --}}
    @php
        $actions = collect([
            ['student.create', 'admin.students.create', __('Register a pupil'), 'M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z'],
            ['fee-collection.collect', 'admin.collect-fees.index', __('Collect fees'), 'M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8V7m0 1v8m0 0v1m9-5a9 9 0 11-18 0 9 9 0 0118 0z'],
            ['attendance.mark', 'admin.attendance.index', __('Take a register'), 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
            ['marks-entry.view|marks-entry.duty', 'admin.marks.index', __('Enter marks'), 'M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z'],
            ['report-card.view', 'admin.report-cards.index', __('Report cards'), 'M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
            ['announcement.create', 'admin.announcements.create', __('Send a notice'), 'M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z'],
            ['daybook.view', 'admin.daybook.index', __('Cash book'), 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253'],
            ['student.view', 'admin.students.index', __('Find a pupil'), 'M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z'],
        ])->filter(fn ($a) => $me->canAny(explode('|', $a[0])) && \Illuminate\Support\Facades\Route::has($a[1]));
    @endphp
    @if($actions->isNotEmpty())
    <section aria-labelledby="et-actions-title">
        <div class="et-section-head">
            <h2 class="et-section-title" id="et-actions-title">{{ __('Quick Actions') }}</h2>
        </div>
        <div class="et-actions">
            @foreach($actions as [$perm, $route, $label, $icon])
            <a href="{{ route($route) }}" class="et-action">
                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="{{ $icon }}"/></svg>
                <span>{{ $label }}</span>
            </a>
            @endforeach
        </div>
    </section>
    @endif
</div>
@endsection
