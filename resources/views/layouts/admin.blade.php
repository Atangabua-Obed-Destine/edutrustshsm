@php $__school = \App\Models\SchoolSetting::current(); @endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') - {{ $__school->school_name ?? 'EduTrustSchool' }}</title>
    {{-- Installable, and opens in its own window from a desktop or phone icon. --}}
    @include('pwa.head', ['portal' => 'staff'])
    {{-- The screen's own name, for its tab in the workspace. --}}
    <meta name="edutrust-page" content="@yield('title', 'Dashboard')">
    {{-- Row density is set before the page draws, so it does not jump; and a
         screen shown inside a tab of the desktop workspace (shell.js) is
         marked, so it draws without the window's title bar, sidebar and bars. --}}
    <script>(function () { var d = document.documentElement, get = function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } }; d.dataset.density = get('edutrust.density') || 'compact'; try { if (window.parent !== window && window.parent.EDUTRUST_DESK) d.classList.add('framed'); } catch (e) {} })();</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        .sidebar-link.active, .sidebar-link:hover { background-color: rgba(255,255,255,0.1); }
        .sidebar-submenu { max-height: 0; overflow: hidden; transition: max-height 0.3s ease; }
        .sidebar-submenu.open { max-height: 1200px; }
        .sidebar-chevron { transition: transform 0.3s ease; }
        .sidebar-chevron.rotated { transform: rotate(90deg); }
        /* Row actions (View, Edit, Delete) big enough for a finger on a phone. */
        @media (max-width: 767px), (pointer: coarse) {
            td:last-child > a, td:last-child > button, td:last-child > form > button, td:last-child > div > a, td:last-child > div > button, td:last-child > div > form > button {
                display: inline-flex; align-items: center; min-height: 32px; padding-left: 6px; padding-right: 6px;
            }
            /* Closing a message, the list tools (Excel, CSV, PDF, Print) and sort headings (review V6). */
            .toast-close { min-width: 32px; min-height: 32px; display: inline-flex; align-items: center; justify-content: center; }
            [data-list-toolbar] a, [data-list-toolbar] button, [data-list-toolbar] select { min-height: 32px; display: inline-flex; align-items: center; }
            th > a.group { min-height: 32px; }
            .find-open { min-height: 32px; display: inline-flex; align-items: center; }
        }
        @media (min-width: 1024px) {
            body.sidebar-closed #sidebar { transform: translateX(-100%) !important; }
            body.sidebar-closed #main-content { margin-left: 0 !important; }
        }
    </style>
</head>
<body class="bg-gray-100 min-h-screen">
    @include('partials.going')
    {{-- The sidebar stays as it was left, without sliding on every page. --}}
    <script>try { if (window.innerWidth >= 1024 && localStorage.getItem('edutrust.sidebarClosed') === '1') document.body.classList.add('sidebar-closed'); if (localStorage.getItem('edutrust.sidebarFull') === '1') document.body.classList.add('sidebar-full'); } catch (e) {}</script>

    {{-- Desktop workspace (wide screens): a title bar with the menus, built
         by shell.js from the sidebar below, so a menu shows exactly what the
         person may open. Phones keep the sidebar alone. --}}
    <div id="app-titlebar" class="desk-only">
        <a href="{{ route(auth()->user()->homeRoute() ?? 'account.show') }}" class="tb-brand" title="{{ auth()->user()->can('dashboard.view') ? __('Dashboard') : __('Home') }}">
            <img src="{{ route('app.icon', 192) }}" alt="" width="18" height="18">
            <span>{{ $__school->school_short_name ?? $__school->school_name ?? 'EduTrust' }}</span>
        </a>
        <nav id="app-menubar" role="menubar" aria-label="{{ __('Menu') }}"></nav>
        <span class="tb-title">@yield('title', 'Dashboard')</span>
    </div>

    <div id="app-frame" class="flex min-h-screen">
        <!-- Sidebar -->
        <aside id="sidebar" class="w-64 bg-[#1e293b] text-white flex flex-col fixed inset-y-0 left-0 z-30 transition-transform duration-300 -translate-x-full lg:translate-x-0">
            <!-- Logo / School Name -->
            <div class="px-4 py-4 border-b border-slate-600">
                <h1 class="text-lg font-bold leading-tight">{{ $__school->school_short_name ?? $__school->school_name ?? 'EduTrustSchool' }}</h1>
                <p class="text-xs text-gray-400 mt-0.5">{{ $__school->school_name ?? 'School Management System' }}</p>
            </div>

            <!-- Navigation -->
            {{-- From here to the end of the sidebar, links the reader may not open are left out. --}}
            <?php ob_start(); ?>
            <nav class="flex-1 overflow-y-auto py-4 px-3 space-y-1" id="sidebar-nav">
                <!-- Dashboard -->
                <a href="{{ route(auth()->user()->homeRoute() ?? 'account.show') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.dashboard') ? 'active bg-white/10' : 'hover:bg-white/5' }}">
                    <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/></svg>
                    {{ auth()->user()->can('dashboard.view') ? __('Dashboard') : __('Home') }}
                </a>

                @php $teachingOnly = app(\App\Services\TeachingScope::class)->restricted(auth()->user()); @endphp
                @if($teachingOnly)
                {{-- A teacher's menu: their own work, nothing else. --}}
                <a href="{{ route('admin.marks.index') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.marks.*') ? 'active text-white' : 'text-gray-300' }}">{{ __('Marks Entry') }}</a>
                @if(\App\Support\LevelContext::runsNurseryPrimary())
                <a href="{{ route('admin.nursery.index') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.nursery.index', 'admin.nursery.edit') ? 'active text-white' : 'text-gray-300' }}">{{ __('Nursery Assessment') }}</a>
                @endif
                <a href="{{ route('admin.attendance.index') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.attendance.*') ? 'active text-white' : 'text-gray-300' }}">{{ __('Attendance') }}</a>
                <a href="{{ route('admin.report-cards.index') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.report-cards.*') ? 'active text-white' : 'text-gray-300' }}">{{ __('Report Cards') }}</a>
                @can('student.view')
                <a href="{{ route('admin.class-list.index') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.class-list.*') ? 'active text-white' : 'text-gray-300' }}">{{ __('Class List') }}</a>
                @endcan
                <a href="{{ route('admin.timetable.teacher-schedule', ['teacher_id' => auth()->id()]) }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.timetable.teacher-schedule') ? 'active text-white' : 'text-gray-300' }}">{{ __('My Timetable') }}</a>
                @endif
                {{-- Everything below is shown by permission. A teacher who also holds
                     another role (bursar, front desk) gets that role's sections after
                     their own; the school-wide academic screens stay with administrators. --}}
                {{-- The groups are not guarded here: ScreenAccess::openLinks takes out
                     the links that would refuse this person, then the groups with
                     nothing left in them. --}}
                @unless($teachingOnly)
                <!-- Academic Config -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('academic-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
                            {{ __('Academic') }}
                        </span>
                        <svg id="academic-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="academic-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.sessions.*', 'admin.terms.*', 'admin.sequences.*', 'admin.forms.*', 'admin.streams.*', 'admin.subjects.*', 'admin.subject-enrollments.*', 'admin.sequence-enrollments.*', 'admin.class-sections.*', 'admin.batches.*', 'admin.rooms.*', 'admin.past-years.*') ? 'open' : '' }}">
                        <a href="{{ route('admin.sessions.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.sessions.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Sessions') }}</a>
                        <a href="{{ route('admin.terms.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.terms.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Terms') }}</a>
                        @can('past-year.view')<a href="{{ route('admin.past-years.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.past-years.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Past Years') }}</a>@endcan
                        @can('data-migration.view')<a href="{{ route('admin.data-migration.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.data-migration.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Data Migration') }}</a>@endcan
                        <a href="{{ route('admin.sequences.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.sequences.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Exam Sequences') }}</a>
                        <a href="{{ route('admin.forms.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.forms.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Classes') }}</a>
                        @if(\App\Support\LevelContext::runsSecondary())
                        <a href="{{ route('admin.streams.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.streams.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Streams') }}</a>
                        @endif
                        <a href="{{ route('admin.subjects.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.subjects.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Subjects') }}</a>
                        <a href="{{ route('admin.subject-enrollments.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.subject-enrollments.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Enroll Subjects') }}</a>
                        <a href="{{ route('admin.sequence-enrollments.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.sequence-enrollments.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Enrol Sequences') }}</a>
                        <a href="{{ route('admin.class-sections.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.class-sections.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Class Sections') }}</a>
                        <a href="{{ route('admin.teaching-assignments.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.teaching-assignments.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Who Teaches What') }}</a>
                        <a href="{{ route('admin.staff-duties.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.staff-duties.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Staff Duties') }}</a>
                        <a href="{{ route('admin.rooms.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.rooms.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Classrooms') }}</a>
                        <a href="{{ route('admin.batches.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.batches.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Batches') }}</a>
                    </div>
                </div>

                @endunless

                <!-- Admissions -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('admissions-portal-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                            {{ __('Admissions') }}
                        </span>
                        <svg id="admissions-portal-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="admissions-portal-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.admissions.*') ? 'open' : '' }}">
                        <a href="{{ route('admin.admissions.applications.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.admissions.applications.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Applications') }}</a>
                        <a href="{{ route('admin.admissions.id-cards.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.admissions.id-cards.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('ID Cards') }}</a>
                    </div>
                </div>

                <!-- Students -->
                @if(! $teachingOnly || auth()->user()->can('student.create'))
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('admissions-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                            {{ __('Students') }}
                        </span>
                        <svg id="admissions-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="admissions-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.students.*', 'admin.class-list.*', 'admin.bulk-upload.*', 'admin.subject-add-drop.*', 'admin.group-enrol.*') ? 'open' : '' }}">
                        @can('student.create')
                        <a href="{{ route('admin.students.create') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.students.create') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('New Registration') }}</a>
                        @endcan
                        <a href="{{ route('admin.students.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.students.index') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Student List') }}</a>
                        <a href="{{ route('admin.class-list.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.class-list.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Class List') }}</a>
                        @if(auth()->user()->can('student.view') && app(\App\Services\OutOfScopeService::class)->hasAny())
                        <a href="{{ route('admin.students.out-of-scope') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.students.out-of-scope') ? 'text-white bg-white/10' : 'text-amber-300 hover:text-white' }}">{{ __('Outside this level') }}</a>
                        @endif
                        @can('student-exit.view')
                        <a href="{{ route('admin.students.archive') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.students.archive') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Former Pupils') }}</a>
                        <a href="{{ route('admin.issued-documents.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.issued-documents.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Certificates issued') }}</a>
                        @endcan
                        @can('group-enrol.view')
                        <a href="{{ route('admin.group-enrol.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.group-enrol.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Group Enrol') }}</a>
                        @endcan
                        @if(\App\Support\LevelContext::runsSecondary())
                        <a href="{{ route('admin.subject-add-drop.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.subject-add-drop.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Subject Add/Drop') }}</a>
                        @endif
                        @can('bulk-upload.view')
                        <a href="{{ route('admin.bulk-upload.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.bulk-upload.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Bulk Upload') }}</a>
                        @endcan
                    </div>
                </div>
                @endif

                <!-- Examinations -->
                @if(! $teachingOnly)
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('exams-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/></svg>
                            {{ __('Examinations') }}
                        </span>
                        <svg id="exams-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="exams-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.marks.*', 'admin.nursery.index', 'admin.nursery.edit', 'admin.report-cards.*', 'admin.exam-schedules.*', 'admin.exam-publishing.*', 'admin.documents.marksheet*', 'admin.transcripts.*', 'admin.gce.*', 'admin.analytics.*', 'admin.councils.*') ? 'open' : '' }}">
                        <a href="{{ route('admin.exam-schedules.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.exam-schedules.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Exam Schedule') }}</a>
                        <a href="{{ route('admin.marks.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.marks.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Marks Entry') }}</a>
                        @if(\App\Support\LevelContext::runsNurseryPrimary())
                        <a href="{{ route('admin.nursery.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.nursery.index', 'admin.nursery.edit') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Nursery Assessment') }}</a>
                        @endif
                        <a href="{{ route('admin.exam-publishing.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.exam-publishing.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Exam Publishing') }}</a>
                        <a href="{{ route('admin.report-cards.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.report-cards.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Report Cards') }}</a>
                        @can('academic-analytics.view')
                        <a href="{{ route('admin.analytics.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.analytics.index') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Academic Analytics') }}</a>
                        <a href="{{ route('admin.analytics.performance') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.analytics.performance') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Performance') }}</a>
                        <a href="{{ route('admin.analytics.readiness') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.analytics.readiness') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Exam Readiness') }}</a>
                        <a href="{{ route('admin.analytics.school-report') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.analytics.school-report') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('State of the School') }}</a>
                        @endcan
                        @can('class-council.view')
                        <a href="{{ route('admin.councils.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.councils.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Class Councils') }}</a>
                        @endcan
                        <a href="{{ route('admin.documents.marksheet') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.documents.marksheet*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Class Marksheet') }}</a>
                        @can('report-card.view')
                        <a href="{{ route('admin.transcripts.print') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.transcripts.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Transcripts') }}</a>
                        @endcan
                        @if(\App\Support\LevelContext::runsSecondary())
                        @can('gce-registration.view')
                        <a href="{{ route('admin.gce.sessions.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.gce.sessions.*', 'admin.gce.candidates.*', 'admin.gce.subjects.*', 'admin.gce.settings*', 'admin.gce.board.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('GCE Registration') }}</a>
                        @endcan
                        @canany(['gce-registration.view', 'gce-money.collect', 'gce-money.manage'])
                        <a href="{{ route('admin.gce.follow-up') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.gce.follow-up', 'admin.gce.payments.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('GCE follow-up') }}</a>
                        @endcanany
                        @canany(['gce-external.view', 'gce-external.enter'])
                        @if(\App\Support\GceCentre::readable())
                        <a href="{{ route('admin.gce.external.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.gce.external.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('GCE outside candidates') }}</a>
                        @endif
                        @endcanany
                        @endif
                    </div>
                </div>

                @endif

                <!-- Fees Collection -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('fees-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            {{ __('Fees Collection') }}
                        </span>
                        <svg id="fees-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="fees-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.fee-structures.*', 'admin.payments.*', 'admin.student-fees', 'admin.fee-categories.*', 'admin.fee-discounts.*', 'admin.fee-reports.*', 'admin.collect-fees.*', 'admin.quick-assign.*', 'admin.assignment-history.*', 'admin.payment-plans.*', 'admin.prior-payments.*', 'admin.student-credits.*', 'admin.fee-fines.*') ? 'open' : '' }}">
                        <a href="{{ route('admin.collect-fees.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.collect-fees.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Collect Fees') }}</a>
                        <a href="{{ route('admin.payment-plans.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payment-plans.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Payment Plans') }}</a>
                        <a href="{{ route('admin.quick-assign.create') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.quick-assign.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Quick Assign') }}</a>
                        <a href="{{ route('admin.assignment-history.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.assignment-history.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Assignment History') }}</a>
                        <a href="{{ route('admin.fee-structures.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.fee-structures.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Fee Structures') }}</a>
                        <a href="{{ route('admin.fee-categories.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.fee-categories.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Fee Categories') }}</a>
                        <a href="{{ route('admin.payments.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payments.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Payments') }}</a>
                        <a href="{{ route('admin.fee-discounts.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.fee-discounts.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Discounts & Waivers') }}@can('fee-discount.approve')@if($askedDiscounts = \App\Models\FeeDiscountRequest::waiting()->count())<span class="ml-2 inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full bg-amber-500 text-white text-[10px] font-bold">{{ $askedDiscounts }}</span>@endif @endcan</a>
                        @can('fee-fine.view')
                        <a href="{{ route('admin.fee-fines.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.fee-fines.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Late Fees') }}</a>
                        @endcan
                        @can('student-credit.view')
                        <a href="{{ route('admin.student-credits.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.student-credits.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Student Credits') }}</a>
                        @endcan
                        <a href="{{ route('admin.fee-reports.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.fee-reports.index', 'admin.fee-reports.partial*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Fee Reports') }}</a>
                        <a href="{{ route('admin.fee-reports.defaulters') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.fee-reports.defaulters*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Fee Defaulters') }}</a>
                        @can('fee-collection.view')
                        <a href="{{ route('admin.prior-payments.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.prior-payments.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Paid Before the Switch') }}</a>
                        @endcan
                    </div>
                </div>


                @unless($teachingOnly)
                <!-- Attendance -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('attendance-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            {{ __('Attendance') }}
                        </span>
                        <svg id="attendance-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="attendance-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.attendance.*') ? 'open' : '' }}">
                        <a href="{{ route('admin.attendance.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.attendance.index', 'admin.attendance.mark') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Mark Attendance') }}</a>
                        <a href="{{ route('admin.attendance.report') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.attendance.report') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Attendance Report') }}</a>
                    </div>
                </div>


                <!-- Boarding -->
                @if(auth()->user()->canAny(['boarding.view']))
                <a href="{{ route('admin.boarding.index') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.boarding.*') ? 'active bg-white/10' : 'hover:bg-white/5' }}">
                    <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7v11m0-4h18m0 4v-7a3 3 0 00-3-3h-8v7M7 10.5a1.5 1.5 0 110-3 1.5 1.5 0 010 3z"/></svg>
                    {{ __('Boarding') }}
                </a>
                @endif

                <!-- Routines -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('routines-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            {{ __('Routines') }}
                        </span>
                        <svg id="routines-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="routines-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.timetable.*') ? 'open' : '' }}">
                        <a href="{{ route('admin.timetable.class-schedule') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.timetable.class-schedule') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Class Schedules') }}</a>
                        <a href="{{ route('admin.timetable.teacher-schedule') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.timetable.teacher-schedule') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Teacher Routines') }}</a>
                        {{-- Setting the day's periods is set-up, not a teacher's screen. --}}
                        @if(auth()->user()->can('class-schedule.create') && auth()->user()->holdsRole('super_admin', 'admin', 'accountant', 'receptionist'))
                        <a href="{{ route('admin.timetable.slots') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.timetable.slots') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Periods') }}</a>
                        @endif
                    </div>
                </div>


                <!-- Promotion -->
                @if(auth()->user()->canAny(['promotion.view']))
                <a href="{{ route('admin.promotion.index') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.promotion.*') ? 'active bg-white/10' : 'hover:bg-white/5' }}">
                    <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/></svg>
                    {{ __('Promotion') }}
                </a>
                @endif

                <!-- Reports -->
                @can('report-and-analytics.view')
                <a href="{{ route('admin.reports.index') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium {{ request()->routeIs('admin.reports.*') ? 'active bg-white/10' : 'hover:bg-white/5' }}">
                    <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                    {{ __('Reports & Analytics') }}
                </a>
                @endcan

                <!-- User Accounts -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('user-accounts-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                            {{ __('User Accounts') }}
                        </span>
                        <svg id="user-accounts-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="user-accounts-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.users.*') ? 'open' : '' }}">
                        <a href="{{ route('admin.users.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.users.index') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Login Accounts') }}</a>
                        <a href="{{ route('admin.users.create') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.users.create') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Add User') }}</a>
                    </div>
                </div>

                <!-- Parent Portal & PTA -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('parent-pta-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                            {{ __('Parent Portal & PTA') }}
                        </span>
                        <svg id="parent-pta-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="parent-pta-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.parent-portal.*', 'admin.parent-payments.*', 'admin.pta.*', 'admin.announcements.*', 'admin.events.*', 'admin.whatsapp.*') ? 'open' : '' }}">
                        <a href="{{ route('admin.parent-portal.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.parent-portal.index', 'admin.parent-portal.show') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Parent Accounts') }}</a>
                        @can('parent-portal.merge')
                        <a href="{{ route('admin.parent-portal.duplicates') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.parent-portal.duplicates') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Duplicate Parents') }}</a>
                        @endcan
                        @php($pendingPayments = auth()->user()->can('parent-payment.view') ? \App\Models\ParentPaymentSubmission::where('status', 'pending')->count() : 0)
                        <a href="{{ route('admin.parent-payments.index') }}" class="flex items-center justify-between px-3 py-2 rounded text-sm {{ request()->routeIs('admin.parent-payments.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">
                            <span>{{ __('Payment Submissions') }}</span>
                            @if($pendingPayments > 0)
                                <span class="ml-2 inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full bg-amber-500 text-white text-[10px] font-bold">{{ $pendingPayments }}</span>
                            @endif
                        </a>
                        @can('whatsapp.view')
                        <a href="{{ route('admin.whatsapp.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.whatsapp.index', 'admin.whatsapp.batch') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('WhatsApp messages') }}</a>
                        <a href="{{ route('admin.whatsapp.families') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.whatsapp.families') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Who agreed to WhatsApp') }}</a>
                        @endcan
                        <a href="{{ route('admin.pta.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.pta.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('PTA Management') }}</a>
                        @can('announcement.view')
                        <a href="{{ route('admin.announcements.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.announcements.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Notice Board') }}</a>
                        @endcan
                        @can('event.view')
                        <a href="{{ route('admin.events.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.events.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('School Calendar') }}</a>
                        @endcan
                    </div>
                </div>

                @endunless

                <!-- Income & Expense -->
            <div class="sidebar-group">
                <button onclick="toggleSubmenu('accounts-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                    <span class="flex items-center">
                        <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3"/></svg>
                        {{ __('Income & Expense') }}
                    </span>
                    <svg id="accounts-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                </button>
                <div id="accounts-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.account.*', 'admin.daybook.*') ? 'open' : '' }}">
                    @can('daybook.view')
                    <a href="{{ route('admin.daybook.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.daybook.index', 'admin.daybook.pdf', 'admin.daybook.csv', 'admin.daybook.excel') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Cash Book') }}</a>
                    <a href="{{ route('admin.daybook.analysis') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.daybook.analysis*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Trends & Analysis') }}</a>
                    <a href="{{ route('admin.daybook.summary') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.daybook.summary') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Monthly Summary') }}</a>
                    @endcan
                    <a href="{{ route('admin.account.income.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.account.income.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Income List') }}</a>
                    <a href="{{ route('admin.account.income-category.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.account.income-category.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Income Categories') }}</a>
                    <a href="{{ route('admin.account.expense.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.account.expense.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Expense List') }}</a>
                    <a href="{{ route('admin.account.expense-category.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.account.expense-category.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Expense Categories') }}</a>
                    <a href="{{ route('admin.account.outcome.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.account.outcome.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Outcome Overview') }}</a>
                </div>
            </div>

            <!-- Payment Accounts -->
            <div class="sidebar-group">
                <button onclick="toggleSubmenu('payment-accounts-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                    <span class="flex items-center">
                        <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
                        {{ __('Payment Accounts') }}
                    </span>
                    <svg id="payment-accounts-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                </button>
                <div id="payment-accounts-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.payment-account*') ? 'open' : '' }}">
                    <a href="{{ route('admin.payment-account.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payment-account.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Accounts') }}</a>
                    <a href="{{ route('admin.payment-account-transfer.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payment-account-transfer.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Fund Transfers') }}</a>
                    <a href="{{ route('admin.payment-account-report.cashflow') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payment-account-report.cashflow') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Cash Flow') }}</a>
                    <a href="{{ route('admin.payment-account-report.summary') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payment-account-report.summary') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Summary') }}</a>
                    <a href="{{ route('admin.payment-account-report.unlinked') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payment-account-report.unlinked') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Unlinked Transactions') }}</a>
                </div>
            </div>

                <!-- Budgets -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('budgets-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                            {{ __('Budgets') }}
                        </span>
                        <svg id="budgets-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="budgets-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.budget*') ? 'open' : '' }}">
                        <a href="{{ route('admin.budget-dashboard') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.budget-dashboard') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Dashboard') }}</a>
                        <a href="{{ route('admin.budget.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.budget.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Budgets') }}</a>
                        @can('budget-sheet.view')
                        <a href="{{ route('admin.budget-sheet.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.budget-sheet.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Income & Expenditure') }}</a>
                        @endcan
                        @can('budget-line.view')
                        <a href="{{ route('admin.budget-line.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.budget-line.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Budget Lines') }}</a>
                        @endcan
                        <a href="{{ route('admin.budget-report.performance') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.budget-report.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Reports') }}</a>
                    </div>
                </div>

                <!-- Accounting (OHADA) -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('accounting-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m-6 4h6m-6 4h4M5 3h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2z"/></svg>
                            {{ __('Accounting (OHADA)') }}
                        </span>
                        <svg id="accounting-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="accounting-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.chart-of-accounts.*', 'admin.fiscal-years.*', 'admin.accounting-periods.*', 'admin.journal-entries.*', 'admin.recurring-entries.*', 'admin.account-mappings.*', 'admin.accounting-reports.*', 'admin.supplier-bills.*', 'admin.supplier-payments.*', 'admin.suppliers.*', 'admin.bank-reconciliations.*', 'admin.financial-health.*') ? 'open' : '' }}">
                        <a href="{{ route('admin.chart-of-accounts.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.chart-of-accounts.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Chart of Accounts') }}</a>
                        <a href="{{ route('admin.fiscal-years.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.fiscal-years.*', 'admin.accounting-periods.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Fiscal Years') }}</a>
                        <a href="{{ route('admin.journal-entries.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.journal-entries.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Journal Entries') }}</a>
                        @can('supplier-bill.view')
                        <a href="{{ route('admin.supplier-bills.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.supplier-bills.*', 'admin.supplier-payments.*', 'admin.suppliers.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Supplier Bills') }}</a>
                        @endcan
                        {{-- Suppliers, leave types and tax brackets are opened from another
                             screen; whoever may not open that one gets the link here. --}}
                        @if(auth()->user()->can('supplier.view') && ! auth()->user()->can('supplier-bill.view'))
                        <a href="{{ route('admin.suppliers.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.suppliers.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Suppliers') }}</a>
                        @endif
                        @can('bank-reconciliation.view')
                        <a href="{{ route('admin.bank-reconciliations.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.bank-reconciliations.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Bank Reconciliation') }}</a>
                        @endcan
                        @can('recurring-entry.view')
                        <a href="{{ route('admin.recurring-entries.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.recurring-entries.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Recurring Entries') }}</a>
                        @endcan
                        {{-- One Reports page (review C1); the three statements straight from the menu. --}}
                        <a href="{{ route(auth()->user()->can('accounting-report.view') ? 'admin.accounting-reports.index' : 'admin.accounting-reports.general-ledger') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.accounting-reports.*') && ! request()->routeIs('admin.accounting-reports.trial-balance', 'admin.accounting-reports.balance-sheet', 'admin.accounting-reports.income-statement') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Reports') }}</a>
                        @can('general-ledger.view')
                        <a href="{{ route('admin.accounting-reports.trial-balance') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.accounting-reports.trial-balance') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Trial Balance') }}</a>
                        <a href="{{ route('admin.accounting-reports.balance-sheet') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.accounting-reports.balance-sheet') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Balance Sheet') }}</a>
                        <a href="{{ route('admin.accounting-reports.income-statement') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.accounting-reports.income-statement') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Income Statement') }}</a>
                        @endcan
                        <a href="{{ route('admin.account-mappings.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.account-mappings.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Transaction Mappings') }}</a>
                        @can('accounting-report.view')
                        <a href="{{ route('admin.financial-health.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.financial-health.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Financial Health') }}</a>
                        @endcan
                        @can('fixed-asset.view')
                        <a href="{{ route('admin.fixed-assets.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.fixed-assets.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Fixed Assets') }}</a>
                        @endcan
                    </div>
                </div>

                <!-- Human Resources -->
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('hr-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                            {{ __('Human Resources') }}
                        </span>
                        <svg id="hr-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="hr-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.staff.*', 'admin.payroll.*', 'admin.payroll-settings.*', 'admin.payroll-hours.*', 'admin.hourly-rates.*', 'admin.hourly-attendance.*', 'admin.staff-loans.*', 'admin.designations.*', 'admin.work-shifts.*', 'admin.allowance-types.*', 'admin.deduction-types.*', 'admin.tax-groups.*', 'admin.tax-settings.*', 'admin.tax-report.*', 'admin.tax-remittances.*') ? 'open' : '' }}">
                        @can('staff.view')
                        <a href="{{ route('admin.staff.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.staff.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Staff List') }}</a>
                        @endcan
                        <a href="{{ route('admin.payroll.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payroll.index', 'admin.payroll.generate', 'admin.payroll.store') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Payrolls') }}</a>
                        @can('staff-leave.view')
                        <a href="{{ route('admin.leaves.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.leaves.*') || request()->routeIs('admin.leave-types.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Staff Leave') }}</a>
                        @endcan
                        @if(auth()->user()->can('leave-type.view') && ! auth()->user()->can('staff-leave.view'))
                        <a href="{{ route('admin.leave-types.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.leave-types.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Leave Types') }}</a>
                        @endif
                        @can('staff-attendance.view')
                        <a href="{{ route('admin.staff-attendance.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.staff-attendance.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Staff Attendance') }}</a>
                        @endcan
                        @can('hourly-attendance.view')
                        <a href="{{ route('admin.hourly-attendance.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.hourly-attendance.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Register of lessons') }}</a>
                        @endcan
                        <a href="{{ route('admin.payroll.report') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payroll.report') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Payroll Reports') }}</a>
                        <a href="{{ route('admin.payroll-hours.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payroll-hours.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Hours paid') }}</a>
                        @can('payroll.settings')
                        <a href="{{ route('admin.hourly-rates.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.hourly-rates.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Hourly rate card') }}</a>
                        @endcan
                        @can('staff-loan.view')
                        <a href="{{ route('admin.staff-loans.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.staff-loans.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Staff loans') }}</a>
                        @endcan
                        @can('payroll.settings')
                        <a href="{{ route('admin.payroll-settings.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.payroll-settings.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Payroll settings') }}</a>
                        @endcan
                        @can('work-shift-type.view')
                        <a href="{{ route('admin.work-shifts.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.work-shifts.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Work Shift Types') }}</a>
                        @endcan
                        @can('designation.view')
                        <a href="{{ route('admin.designations.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.designations.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Designations') }}</a>
                        @endcan
                        <a href="{{ route('admin.allowance-types.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.allowance-types.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Allowance Type') }}</a>
                        <a href="{{ route('admin.deduction-types.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.deduction-types.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Deduction Type') }}</a>
                        <a href="{{ route('admin.tax-groups.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.tax-groups.*', 'admin.tax-settings.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Tax Groups') }}</a>
                        <a href="{{ route('admin.tax-report.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.tax-report.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Tax Distribution Report') }}</a>
                        @if(auth()->user()->can('tax-setting.view') && ! auth()->user()->can('tax-group.view'))
                        <a href="{{ route('admin.tax-settings.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.tax-settings.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Tax Settings / Brackets') }}</a>
                        @endif
                        @can('tax-remittance.view')
                        <a href="{{ route('admin.tax-remittances.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.tax-remittances.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Tax Remittances') }}</a>
                        @endcan
                    </div>
                </div>

                {{-- Every member of staff: their own paid payslips, when the school allows it. --}}
                @if(setting('payroll.staff_payslips_enabled', false))
                <a href="{{ route('admin.my-payslips.index') }}" class="sidebar-link flex items-center px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5 {{ request()->routeIs('admin.my-payslips.*') ? 'bg-white/10 text-white' : '' }}">
                    <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    {{ __('My payslips') }}
                </a>
                @endif
            </nav>

            <!-- System Settings -->
            <div class="px-3 pb-2">
                <div class="sidebar-group">
                    <button onclick="toggleSubmenu('system-settings-menu')" class="sidebar-link w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm font-medium hover:bg-white/5">
                        <span class="flex items-center">
                            <svg class="w-5 h-5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.066 2.573c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.573 1.066c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.066-2.573c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                            {{ __('System Settings') }}
                        </span>
                        <svg id="system-settings-menu-chevron" class="sidebar-chevron w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div id="system-settings-menu" class="sidebar-submenu ml-8 space-y-1 {{ request()->routeIs('admin.roles.*') || request()->routeIs('admin.settings.*') || request()->routeIs('admin.audit-log.*', 'admin.backups.*', 'admin.activity-settings.*', 'admin.whatsapp-settings.*', 'admin.licence.*') ? 'open' : '' }}">
                        @can('role-and-permission.view')
                        <a href="{{ route('admin.roles.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.roles.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Roles & Permissions') }}</a>
                        @endcan
                        @can('audit-log.view')
                        <a href="{{ route('admin.audit-log.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.audit-log.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Audit Log') }}</a>
                        @endcan
                        @if(auth()->user()->role === 'super_admin')
                        <a href="{{ route('admin.branches.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.branches.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Branches') }}</a>
                        <a href="{{ route('admin.backups.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.backups.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Backups') }}</a>
                        @endif
                        @can('edutrustpay-reporting.view')
                        <a href="{{ route('admin.edutrustpay.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.edutrustpay.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('EdutrustPay Reporting') }}</a>
                        @endcan
                        @can('licence.view')
                        <a href="{{ route('admin.licence.show') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.licence.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Licence') }}</a>
                        @endcan
                        @can('whatsapp.setting')
                        <a href="{{ route('admin.whatsapp-settings.show') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.whatsapp-settings.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('WhatsApp settings') }}</a>
                        @endcan
                        @can('activity-bubble.view')
                        <a href="{{ route('admin.activity-settings.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.activity-settings.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Activity bubble') }}</a>
                        @endcan

                        @can('school-settings.view')
                        <a href="{{ route('admin.settings.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.settings.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('School Settings') }}</a>
                        <a href="{{ route('admin.configuration-health.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.configuration-health.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Configuration Health') }}</a>
                        @if(\App\Support\LevelContext::runsNurseryPrimary())
                        <a href="{{ route('admin.nursery.competences.index') }}" class="block px-3 py-2 rounded text-sm {{ request()->routeIs('admin.nursery.competences.*') ? 'text-white bg-white/10' : 'text-gray-400 hover:text-white' }}">{{ __('Nursery Competences') }}</a>
                        @endif
                        @endcan
                    </div>
                </div>
            </div>

            <!-- User Info at bottom -->
            <div class="border-t border-slate-600 px-4 py-3">
                <a href="{{ route('account.show') }}" class="flex items-center rounded-lg hover:bg-white/5" title="{{ __('My account') }}">
                    <div class="w-8 h-8 rounded-full bg-slate-500 flex items-center justify-center text-sm font-bold">
                        {{ strtoupper(substr(auth()->user()->first_name, 0, 1)) }}{{ strtoupper(substr(auth()->user()->last_name, 0, 1)) }}
                    </div>
                    <div class="ml-3 flex-1 min-w-0">
                        <p class="text-sm font-medium truncate">{{ auth()->user()->full_name }}</p>
                        <p class="text-xs text-gray-400">{{ collect(auth()->user()->roleNames())->map(fn ($r) => __(\Illuminate\Support\Str::headline($r)))->join(' · ') }}</p>
                        <p class="text-xs text-gray-300 underline underline-offset-2">{{ __('My account') }}</p>
                    </div>
                </a>
            </div>
            <?php echo \App\Support\ScreenAccess::openLinks(ob_get_clean(), auth()->user()); ?>
        </aside>

        <!-- Main Content -->
        <div id="main-content" class="flex-1 flex flex-col min-h-screen lg:ml-64 transition-all duration-300" style="min-width: 0;">
            <!-- Top Bar -->
            <header id="app-toolbar" class="bg-white shadow-sm border-b border-gray-200 sticky top-0 z-20">
                <div class="flex items-center justify-between gap-2 px-3 sm:px-4 lg:px-6 py-3">
                    <div class="flex items-center min-w-0">
                        <!-- Sidebar toggle -->
                        <button id="sidebar-toggle" class="mr-3 p-2 rounded-lg hover:bg-gray-100">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                        </button>
                        {{-- Toolbar buttons of the desktop workspace. --}}
                        <div class="tb-nav desk-only" role="toolbar" aria-label="{{ __('Toolbar') }}">
                            <button type="button" data-tb="back" title="{{ __('Back') }} (Alt+←)" aria-label="{{ __('Back') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg></button>
                            <button type="button" data-tb="forward" title="{{ __('Forward') }} (Alt+→)" aria-label="{{ __('Forward') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg></button>
                            <button type="button" data-tb="reload" title="{{ __('Refresh') }} (F5)" aria-label="{{ __('Refresh') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.6m14.8 2A8 8 0 004.6 9M4.6 9H9m11 11v-5h-.6m0 0a8 8 0 01-15.4-2m15.4 2H15"/></svg></button>
                            <span class="tb-sep"></span>
                            <button type="button" data-tb="print" title="{{ __('Print') }} (Ctrl+P)" aria-label="{{ __('Print') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg></button>
                            <span class="hidden xl:inline"><button type="button" data-tb="palette" class="tb-wide" title="{{ __('Go to any screen, or find a pupil') }} (Ctrl+K)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg><span>{{ __('Go to…') }}</span></button></span>
                        </div>
                        <div class="min-w-0 desk-hide">
                            <h2 class="text-base sm:text-lg font-semibold text-gray-800 truncate">@yield('title', 'Dashboard')</h2>
                            @hasSection('breadcrumb')
                                <div class="hidden sm:block text-sm text-gray-500 truncate">@yield('breadcrumb')</div>
                            @endif
                        </div>
                    </div>

                    <div class="flex items-center gap-2 sm:gap-4 shrink-0">
                        @can('student.view')
                        <form method="GET" action="{{ route('admin.students.index') }}" class="hidden sm:block" role="search">
                            <label for="global-pupil-search" class="sr-only">{{ __('Find a pupil') }}</label>
                            <input id="global-pupil-search" type="search" name="search" value="{{ request()->routeIs('admin.students.index') ? request('search') : '' }}"
                                   placeholder="{{ __('Find a pupil — name or matricule') }}"
                                   style="width: clamp(10rem, 42vw - 17rem, 18rem)" class="text-sm border border-gray-300 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-teal-400 focus:border-teal-400 outline-none">
                        </form>
                        @endcan

                        {{-- Branch Switcher — only when the user can access more than one branch --}}
                        @if(\App\Support\BranchContext::showSwitcher())
                        @php($currentBranch = session(\App\Support\BranchContext::SESSION_KEY))
                        <form method="POST" action="{{ route('admin.branch-context.switch') }}" id="branch-context-form" class="flex items-center">
                            @csrf
                            <label class="sr-only" for="branch-select">{{ __('Branch') }}</label>
                            <select name="branch" id="branch-select" onchange="document.getElementById('branch-context-form').submit()"
                                    style="appearance: auto; -webkit-appearance: menulist;"
                                    class="text-sm border border-teal-200 rounded-lg px-2 py-1 text-teal-800 bg-teal-50 focus:ring-2 focus:ring-teal-500 outline-none cursor-pointer">
                                @foreach(\App\Support\BranchContext::availableBranches() as $branch)
                                    <option value="{{ $branch->id }}" {{ (int) \App\Support\BranchContext::current() === $branch->id && !\App\Support\BranchContext::isAllBranches() ? 'selected' : '' }}>{{ $branch->name }}</option>
                                @endforeach
                                <option value="all" {{ \App\Support\BranchContext::isAllBranches() ? 'selected' : '' }}>{{ __('All Branches') }}</option>
                            </select>
                        </form>
                        @endif

                        {{-- School Level Switcher — only when the school runs more than one level --}}
                        @if(auth()->user()->canAny(['academic-session.view', 'form.view', 'student.view']) && \App\Support\LevelContext::showSwitcher())
                        <form method="POST" action="{{ route('admin.level-context.switch') }}" id="level-context-form" class="flex items-center">
                            @csrf
                            <label class="sr-only" for="school-level-select">{{ __('School Level') }}</label>
                            <select name="school_level" id="school-level-select" onchange="document.getElementById('level-context-form').submit()"
                                    style="appearance: auto; -webkit-appearance: menulist;"
                                    class="text-sm border border-gray-200 rounded-lg px-2 py-1 text-gray-700 bg-white focus:ring-2 focus:ring-blue-500 outline-none cursor-pointer">
                                @foreach(\App\Support\LevelContext::availableLabels() as $value => $label)
                                    <option value="{{ $value }}" {{ \App\Support\LevelContext::current() === $value ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </form>
                        @elseif(auth()->user()->canAny(['academic-session.view', 'form.view', 'student.view']) && \App\Support\LevelContext::isConfigured())
                        {{-- One level, so nothing to switch — but every list on
                             every screen is still filtered by it. Without this
                             the filter is invisible, and a school whose mode is
                             set wrongly looks like a school with no pupils. --}}
                        <span class="hidden md:inline-flex items-center gap-1.5 text-sm border border-gray-200 rounded-lg px-2 py-1 text-gray-600 bg-gray-50"
                              title="{{ __('This school runs one level. Every list is filtered to it.') }}">
                            <svg class="w-3.5 h-3.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/></svg>
                            {{ \App\Support\LevelContext::currentLabel() }}
                        </span>
                        @endif

                        {{-- Language Switcher --}}
                        <div class="flex items-center border border-gray-200 rounded-lg overflow-hidden text-sm">
                            <a href="{{ route('lang.switch', 'en') }}"
                               class="px-2 py-1 {{ app()->getLocale() === 'en' ? 'bg-slate-800 text-white' : 'text-gray-600 hover:bg-gray-100' }}">EN</a>
                            <a href="{{ route('lang.switch', 'fr') }}"
                               class="px-2 py-1 {{ app()->getLocale() === 'fr' ? 'bg-slate-800 text-white' : 'text-gray-600 hover:bg-gray-100' }}">FR</a>
                        </div>

                        {{-- Shown only when this device can install the app (pwa.head). --}}
                        <div class="relative" data-app-install hidden>
                            <button type="button" data-app-install-btn class="text-sm border border-gray-200 rounded-lg px-2 py-1 text-gray-700 hover:bg-gray-100 flex items-center gap-1" title="{{ __('Install the app') }}">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v12m0 0l-4-4m4 4l4-4M5 20h14"/></svg>
                                <span class="hidden sm:inline">{{ __('Install the app') }}</span>
                            </button>
                            <p data-app-install-steps hidden class="absolute right-0 top-full mt-2 w-64 z-50 rounded-lg border border-gray-200 bg-white p-3 text-xs text-gray-600 shadow-lg">{{ __('On an iPhone or iPad: open this page in Safari, tap the Share button, then “Add to Home Screen”.') }}</p>
                        </div>

                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="text-sm text-gray-600 hover:text-red-600 transition flex items-center p-1" title="{{ __('Logout') }}" aria-label="{{ __('Logout') }}">
                                <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                                <span class="hidden sm:inline">{{ __('Logout') }}</span>
                            </button>
                        </form>
                    </div>
                </div>
            </header>

            {{-- The screens open in this window, as tabs (shell.js). --}}
            <nav id="app-tabs" class="desk-only" aria-label="{{ __('Open screens') }}"></nav>

            <!-- Page Content -->
            {{-- Wide tables scroll inside the page instead of being cut off on a phone. --}}
            <main class="flex-1 p-4 lg:p-6 overflow-x-auto">
                {{-- Messages after a save appear as toasts, bottom right. Success
                     fades on its own; an error stays until it is closed. --}}
                <div id="toast-stack" class="toast-stack" aria-live="polite">
                    @foreach(['success' => 'border-emerald-200 bg-emerald-50 text-emerald-900', 'warning' => 'border-amber-200 bg-amber-50 text-amber-900', 'error' => 'border-red-200 bg-red-50 text-red-900'] as $__kind => $__style)
                        @if(session($__kind))
                            <div class="toast {{ $__style }}" data-toast="{{ $__kind }}" role="{{ $__kind === 'error' ? 'alert' : 'status' }}" @if($__kind === 'success') id="flash-success" @endif>
                                <div class="flex-1 whitespace-pre-line">{{ session($__kind) }}</div>
                                <button type="button" data-toast-close class="toast-close" aria-label="{{ __('Close') }}">&times;</button>
                            </div>
                        @endif
                    @endforeach
                </div>

                @include('partials.licence-notice', ['for' => 'staff'])

                @if(\App\Support\BranchContext::isAllBranches())
                    <div class="bg-indigo-50 border border-indigo-200 text-indigo-800 px-4 py-2 rounded-lg mb-4 text-sm flex items-center gap-2">
                        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z"/></svg>
                        {{ __('Consolidated view — showing data across all branches. Switch to a single branch to edit or record.') }}
                    </div>
                @endif

                <?php $page = $__env->yieldContent('content'); ?>
                @include('layouts._not_saved')
                {!! $page !!}
            </main>

            {{-- Status bar: the year and term everything is filed under, the
                 connection, and the time, always in view. --}}
            {{-- Inline php() form only here: this layout already uses it, and
                 a php block closed after one would swallow everything between. --}}
            @php($__year = \App\Models\AcademicSession::current())
            @php($__term = \App\Models\Term::current())
            {{-- A page's own bottom bar (Save all...) sits here, outside main:
                 main scrolls sideways on a phone, which would stop it sticking
                 (review W3). The status bar stays under it. --}}
            <div id="bottom-dock" class="sticky bottom-0 z-10">
            @stack('bottom-bar')
            <footer id="status-bar" class="flex items-center gap-x-4 gap-y-1 flex-wrap border-t border-gray-200 bg-white/95 px-3 lg:px-6 py-1 text-xs text-gray-600 backdrop-blur">
                <span id="sb-conn" data-state="online" class="inline-flex items-center gap-1.5" title="{{ __('Connection to the school server') }}">
                    <span class="sb-dot"></span><span data-conn-text>{{ __('Connected') }}</span>
                </span>
                @if($__year)
                    <span class="inline-flex items-center gap-1" title="{{ __('New records are filed under this year and term') }}">
                        <span class="font-semibold text-gray-800">{{ $__year->name }}</span>
                        @if($__term)
                            <span class="text-gray-400">·</span><span>{{ $__term->name }}</span>
                        @else
                            <span class="text-gray-400">·</span><span class="font-semibold text-amber-700">{{ __('No current term') }}</span>
                        @endif
                    </span>
                @else
                    <span class="font-semibold text-amber-700">{{ __('No current academic year') }}</span>
                @endif
                <span class="ml-auto"></span>
                <button type="button" class="hidden lg:inline rounded px-1.5 py-0.5 hover:bg-gray-100" onclick="window.openPalette && window.openPalette()"
                        title="{{ __('Go to any screen, or find a pupil') }}"><kbd class="sb-key">Ctrl K</kbd> {{ __('Go to…') }}</button>
                @can('student.view')<span class="hidden xl:inline"><kbd class="sb-key">/</kbd> {{ __('Find a pupil') }}</span>@endcan
                <button type="button" id="sb-density" class="rounded px-1.5 py-0.5 hover:bg-gray-100" title="{{ __('Show more or fewer rows on a screen') }}">{{ __('Compact rows') }}</button>
                <button type="button" id="sb-activity" data-edt-act-toggle hidden class="rounded px-1.5 py-0.5 hover:bg-gray-100" title="{{ __('What needs you, and quick tasks') }}"></button>
                <span id="sb-clock" class="tabular-nums text-gray-700"></span>
            </footer>
            </div>
        </div>
    </div>

    <?php
        $__shell = [
            'keepAlive' => route('admin.keep-alive'),
            'pupils' => auth()->user()->can('student.view') ? route('admin.palette.pupils') : null,
            'login' => route('login'),
            'lifetime' => (int) config('session.lifetime'),
            'text' => [
                'close' => __('Close'),
                'cancel' => __('Cancel'),
                'yes' => __('Yes'),
                'delete' => __('Delete'),
                'conn_online' => __('Connected'),
                'conn_offline' => __('No network'),
                'conn_unreachable' => __('Server not answering'),
                'offline_toast' => __('This computer has lost its network. Anything you save now will not reach the school server.'),
                'unreachable_toast' => __('The school server is not answering. Wait for it to come back before saving.'),
                'back_online' => __('Connected to the school server again.'),
                'session_warn_title' => __('Still there?'),
                'session_warn_text' => __('Nothing has happened on this page for a while. You will be signed out when the time below runs out.'),
                'session_stay' => __('Stay signed in'),
                'session_ended_title' => __('You have been signed out'),
                'session_ended_text' => __('Sign in again in a new tab, then come back here: this page stays as it is, so what you typed can still be saved.'),
                'session_sign_in' => __('Sign in again'),
                'session_back' => __('Signed in again. You can save now.'),
                'density_compact' => __('Compact rows'),
                'density_comfortable' => __('Comfortable rows'),
                'palette_placeholder' => __('Go to a screen or find a pupil…'),
                'palette_screens' => __('Screens'),
                'palette_pupils' => __('Pupils'),
                'palette_empty' => __('Nothing matches.'),
                'palette_hint' => __('↑ ↓ to choose · Enter to open · Esc to close'),
                'bulk_none' => __('Tick at least one row first.'),
                'tab_close' => __('Close this tab'),
                'loading' => __('Opening…'),
                'tabs_full' => __('Two screens are already open. Besides the Dashboard, two stay open at a time: opening “:new” will close “:old”, the one you used longest ago. Anything not saved on “:old” will be lost.'),
                'tabs_full_ok' => __('Close “:old” and open'),
                'tab_dropped' => __('“:old” was closed: besides the Dashboard, two screens stay open at a time.'),
                'menu_home' => auth()->user()->can('dashboard.view') ? __('Dashboard') : __('Home'),
                'menu_go' => __('My work'),
                'menu_school' => __('School'),
                'menu_pupils' => __('Pupils'),
                'menu_exams' => __('Exams'),
                'menu_money' => __('Money'),
                'menu_people' => __('People'),
                'menu_reports' => __('Reports'),
                'menu_settings' => __('Settings'),
                'menu_more' => __('More'),
            ],
        ];
    ?>
    <script>
        window.EDUTRUST_SHELL = {!! json_encode($__shell, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!};
    </script>

    {{-- Type to find in long account lists: any select with data-find (review C2). --}}
    <script src="{{ asset('js/find-select.js') }}?v=3" data-label="{{ __('Type a code or name to find') }}" data-find="{{ __('Find') }}" data-none="{{ __('No match: the choice is unchanged.') }}" defer></script>

    <!-- Mobile sidebar overlay -->
    <div id="sidebar-overlay" class="fixed inset-0 bg-black/50 z-20 hidden lg:hidden" onclick="closeSidebar()"></div>

    {{-- Forced School Level Mode setup (appears until configured) --}}
    @include('admin.partials.level-mode-setup')

    <script>
        function toggleSubmenu(id) {
            const submenu = document.getElementById(id);
            const chevron = document.getElementById(id + '-chevron');
            submenu.classList.toggle('open');
            chevron.classList.toggle('rotated');
        }

        // Auto-open active submenus
        document.querySelectorAll('.sidebar-submenu.open').forEach(el => {
            const chevron = document.getElementById(el.id + '-chevron');
            if (chevron) chevron.classList.add('rotated');
        });

        // Mobile sidebar toggle
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('sidebar-overlay');

        document.getElementById('sidebar-toggle')?.addEventListener('click', () => {
            if (window.innerWidth >= 1024) {
                document.body.classList.toggle('sidebar-closed');
            } else {
                sidebar.classList.toggle('-translate-x-full');
                overlay.classList.toggle('hidden');
            }
        });

        function closeSidebar() {
            sidebar.classList.add('-translate-x-full');
            overlay.classList.add('hidden');
        }
    </script>
    @include('partials.confirm-action')
    @include('admin.accounting.partials.review-dialog')
    @include('components.activity-bubble', ['portal' => 'staff'])
    @include('partials.whatsapp-send')
    {{-- Messages sit above a page's bottom bar, never over its Save button (review W2). --}}
    <script>
        (function () {
            function lift() {
                var stack = document.getElementById('toast-stack');
                if (!stack) return;
                var top = window.innerHeight;
                document.querySelectorAll('[data-bottom-bar]').forEach(function (bar) {
                    var r = bar.getBoundingClientRect();
                    if (r.height > 0 && r.top < top) top = r.top;
                });
                stack.style.bottom = top < window.innerHeight ? (window.innerHeight - top + 8) + 'px' : '';
            }
            // The desktop tabs (shell.js) lay other screens over main, but the
            // bottom dock is outside main: its bar belongs to this page's own
            // screen, so it shows only while that screen does (review X1).
            function follow() {
                var frames = document.getElementById('app-frames');
                var main = document.querySelector('#main-content > main');
                var away = (frames && frames.classList.contains('on')) || !main || main.childElementCount === 0;
                document.querySelectorAll('[data-bottom-bar]').forEach(function (bar) {
                    bar.hidden = away;
                    bar.inert = away;
                });
                lift();
            }
            var watching = null;
            function watch() {
                var frames = document.getElementById('app-frames');
                if (frames && frames !== watching) {
                    watching = frames;
                    new MutationObserver(follow).observe(frames, { attributes: true, attributeFilter: ['class'] });
                }
                follow();
            }
            document.addEventListener('DOMContentLoaded', function () {
                if (!document.querySelector('[data-bottom-bar]')) return;
                var main = document.querySelector('#main-content > main');
                if (main) new MutationObserver(follow).observe(main, { childList: true });
                new MutationObserver(watch).observe(document.body, { childList: true });
                watch();
            });
            window.addEventListener('resize', lift);
            window.addEventListener('scroll', lift, { passive: true });
            document.addEventListener('DOMContentLoaded', lift);
            lift();
        })();
    </script>
    @stack('scripts')
</body>
</html>
