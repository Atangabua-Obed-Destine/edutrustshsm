{{--
    The activity bubble (App\Services\Activity), on every staff, parent and applicant page. Built as in
    paxhitestbed:
      - collapsed: a round button floating over the page; the badge counts what needs the person now (red)
        or everything listed (grey); a pulse while something needs them. Drag it to either side: it stays
        there on this device.
      - open: a panel beside it (a sheet from the bottom on a phone), grouped NEEDS YOU NOW / NOT FINISHED /
        IN PROGRESS / REMINDERS, each line with one button; "Later" puts a reminder off until tomorrow.
      - something new that needs them: a chime, the tab title flashing and a short card beside the button.
      - "Ask": questions answered from the person's own records (App\Services\Activity\AskService).
      - quick tasks: a few guided steps inside the panel, ending on a check screen ticked before
        anything is saved (App\Services\Activity\Tasks, public/activity/activity-tasks.js).
    Its styles and scripts are plain files: the parent and applicant portals load no bundle.
    Usage: @include('components.activity-bubble', ['portal' => 'staff'|'parent'|'applicant'])
--}}
@php
    $actPerson = \Illuminate\Support\Facades\Auth::guard(\App\Services\Activity\Activity::GUARDS[$portal])->user();
    // Someone who must first choose a password of their own is let into nothing else, the bubble included.
    if ($actPerson?->must_change_password) {
        $actPerson = null;
    }
    $actData = null;
    if ($actPerson) {
        try {
            $actData = \App\Services\Activity\Activity::forPage($portal, $actPerson);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Activity bubble failed', ['portal' => $portal, 'error' => $e->getMessage()]);
            $actData = ['items' => [], 'needs' => 0, 'total' => 0, 'poll' => 60];
        }
    }
@endphp
@if($actPerson)
    @php
        $actRoute = ['staff' => 'admin.activity', 'parent' => 'parent.activity', 'applicant' => 'apply.activity'][$portal];
        $actAsk = \App\Services\Activity\Activity::askOn($portal);
        $actLeft = $actAsk ? app(\App\Services\Activity\AskService::class)->left($portal, $actPerson) : 0;
        $actLinks = \App\Services\Activity\Activity::links($portal, $actPerson);
        // quick tasks (App\Services\Activity\Tasks): only those this person may do
        $actTasks = \App\Services\Activity\Tasks\Tasks::for($portal, $actPerson);
        $actStarters = [
            'staff' => [__('What is waiting for me?'), __('Where do I record a payment?'), __('What do I teach today?')],
            'parent' => [__('How much do we still owe?'), __('Are the results out?'), __('When is the next exam?'), __('Was my child absent?')],
            'applicant' => [__('Where is my application?'), __('What do I still need to do?'), __('Which classes can I apply for?')],
        ][$portal];
        $actConfig = [
            'portal' => $portal,
            'me' => $actPerson->getKey(),
            'list' => route($actRoute),
            'ask' => $actAsk ? route($actRoute.'.ask') : null,
            'data' => $actData,
            'left' => $actLeft,
            'tasks' => $actTasks ?: null,
            'TL' => $actTasks ? \App\Services\Activity\Tasks\Tasks::words($portal) : null,
            'currency' => $actTasks ? \App\Services\Activity\Tasks\Tasks::currency() : null,
            'L' => [
                'title' => __('Your activity'), 'empty' => __('Nothing needs you right now.'),
                'g_now' => __('Needs you now'), 'g_unfinished' => __('Not finished'), 'g_progress' => __('In progress'), 'g_remind' => __('Reminders'),
                'btn' => __('Your activity'), 'btn_needs' => __(':n need you'), 'btn_total' => __(':n listed'),
                'sound_on' => __('Sound on'), 'sound_off' => __('Sound off'), 'flash' => __('(:n) Needs you'),
                'later' => __('Later'), 'later_title' => __('Hide until tomorrow'), 'peek' => __('Needs you'),
                'ask_title' => __('Ask'), 'thinking' => __('Looking at your records…'), 'left' => __(':n questions left today'),
                'network' => __('Ask could not be reached. Check your connection and try again.'),
            ],
        ];
        $actFile = fn (string $file) => asset('activity/'.$file).'?v='.@filemtime(public_path('activity/'.$file));
        // Whole numbers for the round parts: "8.001" in a drawing reads as a mark of 8.00 to a search of the page.
        $actIcons = [
            'pencil' => 'M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z',
            'check' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z',
            'clock' => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
            'upload' => 'M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12',
            'folder' => 'M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z',
            'key' => 'M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z',
            'home' => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6',
            'cash' => 'M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z',
            'user' => 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z',
            'users' => 'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z',
            'user-add' => 'M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z',
            'user-minus' => 'M13 7a4 4 0 11-8 0 4 4 0 018 0zM9 14a6 6 0 00-6 6v1h12v-1a6 6 0 00-6-6zM21 12h-6',
            'calendar' => 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
            'clipboard' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01',
            'academic' => 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14zm-4 6v-7.5l4-2.222',
            'receipt' => 'M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16l3.5-2 3.5 2 3.5-2 3.5 2z',
            'tag' => 'M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z',
            'chart' => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z',
            'book' => 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253',
            'refresh' => 'M4 4v5h.582m15.356 2A8 8 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8 8 0 01-15.357-2m15.357 2H15',
            'scale' => 'M3 6l3 1m0 0l-3 9a5 5 0 006 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5 5 0 006 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3',
            'megaphone' => 'M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4 4 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z',
            'camera' => 'M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9zM15 13a3 3 0 11-6 0 3 3 0 016 0z',
            'search' => 'M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z',
            'chat' => 'M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z',
            'back' => 'M10 19l-7-7m0 0l7-7m-7 7h18',
            'next' => 'M9 5l7 7-7 7',
            'send' => 'M12 19l9 2-9-18-9 18 9-2zm0 0v-8',
            'file' => 'M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z',
            'print' => 'M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z',
        ];
        $actIcon = fn (string $name) => new \Illuminate\Support\HtmlString('<svg class="edt-i" aria-hidden="true"><use href="#edt-i-'.e($name).'"/></svg>');
    @endphp
    <link rel="stylesheet" href="{{ $actFile('activity-bubble.css') }}">
    <svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false"><defs>
        @foreach($actIcons as $name => $d)<symbol id="edt-i-{{ $name }}" viewBox="0 0 24 24"><path d="{{ $d }}"/></symbol>@endforeach
    </defs></svg>

    <div class="edt-actw" id="edt_act" hidden>
        <button type="button" class="edt-act-btn" id="edt_act_btn" aria-expanded="false" aria-controls="edt_act_panel" aria-label="{{ __('Your activity') }}">
            {{ $actIcon('clipboard') }}<span class="edt-act-badge" id="edt_act_badge" hidden></span>
        </button>
        <div class="edt-act-peek" id="edt_act_peek" hidden role="status" aria-live="assertive"><b></b><span></span></div>
    </div>
    <div class="edt-act-back" id="edt_act_back" hidden></div>
    <section class="edt-act-panel" id="edt_act_panel" hidden role="dialog" aria-labelledby="edt_act_title">
        <div class="edt-act-grab" aria-hidden="true"></div>
        <div class="edt-act-head">
            <h3 id="edt_act_title">{{ __('Your activity') }}</h3>
            <button type="button" class="edt-act-mute" id="edt_act_mute"></button>
            <button type="button" class="edt-act-x" id="edt_act_close" aria-label="{{ __('Close') }}">&times;</button>
        </div>
        @if($actAsk)
            <button type="button" class="edt-ask-open" id="edt_ask_open">{{ $actIcon('chat') }} {{ __('Ask about your records') }} <span class="edt-ask-caret">{{ $actIcon('next') }}</span></button>
            <div class="edt-ask-view" id="edt_ask_view" hidden>
                <div class="edt-ask-bar">
                    <button type="button" class="edt-ask-back" id="edt_ask_back">{{ $actIcon('back') }} {{ __('Back to your activity') }}</button>
                    <button type="button" class="edt-ask-new" id="edt_ask_new">{{ __('New question') }}</button>
                </div>
                <div class="edt-ask-msgs" id="edt_ask_msgs" aria-live="polite">
                    <div class="edt-ask-intro">{{ __('Ask about your own records. Answers come from what the system holds about you, and may be wrong: check the screen it points to before acting on it.') }}
                        {{ __('Your question and those records are sent to Google Gemini, which writes the answer.') }}</div>
                    <div class="edt-ask-sugg" id="edt_ask_sugg">
                        @foreach($actStarters as $q)
                            <button type="button" class="edt-ask-chip">{{ $q }}</button>
                        @endforeach
                    </div>
                </div>
                <form class="edt-ask-form" id="edt_ask_form" data-no-busy>
                    <textarea id="edt_ask_q" rows="1" maxlength="{{ \App\Services\Activity\AskService::LONGEST }}" placeholder="{{ __('Type your question') }}" aria-label="{{ __('Type your question') }}"></textarea>
                    <button type="submit" id="edt_ask_send" aria-label="{{ __('Send') }}">{{ $actIcon('send') }}</button>
                </form>
                <div class="edt-ask-foot" id="edt_ask_left"></div>
            </div>
        @endif
        @if(count($actTasks))
            <div class="edt-task-tiles" id="edt_task_tiles" aria-label="{{ __('Do it here') }}">
                @foreach($actTasks as $taskKey => $task)
                    <button type="button" class="edt-task-tile" data-edt-task="{{ $taskKey }}">
                        <span class="edt-act-ic" style="background:{{ $task['color'] }}22;color:{{ $task['color'] }}">{{ $actIcon($task['icon']) }}</span>
                        <span><b>{{ $task['title'] }}</b><small>{{ $task['sub'] }}</small></span>
                    </button>
                @endforeach
            </div>
            <div class="edt-task-view" id="edt_task_view" hidden>
                <div class="edt-task-bar">
                    <button type="button" class="edt-ask-back" id="edt_task_back0">{{ $actIcon('back') }} {{ __('Back to your activity') }}</button>
                    <span class="edt-task-step" id="edt_task_step"></span>
                </div>
                <div class="edt-task-prog" id="edt_task_prog" hidden></div>
                <div class="edt-task-body" id="edt_task_body" aria-live="polite"></div>
                <div class="edt-task-nav" id="edt_task_nav" hidden>
                    <button type="button" class="edt-task-btn" id="edt_task_prev"></button>
                    <button type="button" class="edt-task-btn go" id="edt_task_next"></button>
                </div>
            </div>
        @endif
        <div class="edt-act-list" id="edt_act_list"></div>
        @if(count($actLinks))
            <div class="edt-act-foot">
                @foreach($actLinks as [$href, $icon, $text])
                    <a href="{{ $href }}">{{ $actIcon($icon) }} {{ $text }}</a>
                @endforeach
            </div>
        @endif
    </section>
    <script>window.EDUTRUST_ACT = {!! json_encode($actConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};</script>
    <script src="{{ $actFile('activity-bubble.js') }}" defer></script>
    @if(count($actTasks))
        <script src="{{ $actFile('activity-tasks.js') }}" defer></script>
    @endif
@endif
