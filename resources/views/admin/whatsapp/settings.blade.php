@extends('layouts.admin')
@section('title', __('WhatsApp settings'))
@section('breadcrumb', __('System Settings') . ' > ' . __('WhatsApp settings'))

@section('content')
@include('admin.whatsapp._style')
@php
    use App\Models\WhatsAppAccount;
    use App\Services\WhatsApp\Texts;
    $practice = WhatsAppAccount::practice();
    $connected = $account->connected();
    $trouble = $account->trouble();
    $days = $account->setting('days_before');
    $deadline = $account->setting('deadline_days');
    $again = old('form') === 'what';
    $modeWords = [WhatsAppAccount::OFF => __('Not sent'), WhatsAppAccount::CHECK => __('I check the list first'), WhatsAppAccount::AUTO => __('Sent by itself')];
    $approval = function (string $kind, string $language) use ($account) {
        $t = $account->template($kind, $language);

        return match ($t['status']) {
            'APPROVED' => ['good', __('Approved by Meta')],
            'PENDING', 'IN_APPEAL' => ['acc', __('Meta is looking at it')],
            'REJECTED' => ['bad', __('Refused by Meta')],
            'PAUSED', 'DISABLED', 'FLAGGED' => ['bad', __('Stopped by Meta')],
            null => ['', __('Not sent to Meta yet')],
            default => ['warn', $t['status']],
        };
    };
    $quality = ['GREEN' => __('Good'), 'YELLOW' => __('Some people complained'), 'RED' => __('Many people complained')];
    $school = \App\Models\WhatsAppAccount::school();
@endphp
<div class="wo">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold text-gray-800">{{ __('WhatsApp settings') }}</h2>
            <p class="wo-sub">{{ __('Messages the system sends by itself, from the school\'s own number, to people who said yes.') }}</p>
        </div>
        @can('whatsapp.view')<a class="wo-btn" href="{{ route('admin.whatsapp.index') }}">{{ __('WhatsApp messages') }}</a>@endcan
    </div>

    @if($errors->any())<div class="wo-note bad" role="alert">{{ __('Not saved:') }} {{ $errors->first() }}</div>@endif
    @if($trouble)<div class="wo-note bad" role="alert"><b>{{ __('Sending has stopped.') }}</b> {{ $trouble }}@if($account->problem) {{ __('When it is put right, press "Check the connection".') }}@endif</div>@endif
    @if($practice)<div class="wo-note">{{ __('This is a practice system. Everything can be tried, and nothing is ever really sent.') }}</div>@endif
    @if($pulse !== 'running')
        <div class="wo-note warn">{{ __('The scheduler is not running on this computer, so messages would be prepared but never leave. Whoever installed the system starts it.') }}</div>
    @endif
    @unless($connected || $practice)
        <div class="wo-note">{{ __('Without a connected number you can already use the green "Send on WhatsApp" buttons on receipts, fees and parents\' pages: they open your own WhatsApp with the message ready.') }}</div>
    @endunless

    {{-- What, when and to whom --}}
    <form class="wo-card" method="post" action="{{ route('admin.whatsapp-settings.save') }}">
        @csrf @method('PUT')
        <input type="hidden" name="form" value="what">
        <label class="wo-check font-semibold"><input type="checkbox" name="enabled" value="1" @checked($again ? old('enabled') : $account->enabled) @disabled(! $connected && ! $practice)> {{ __('The system may send WhatsApp messages') }}</label>
        @if(! $connected && ! $practice)<p class="wo-small mt-1">{{ __('This can be ticked once the school\'s number is connected, further down.') }}</p>@endif

        <h3 class="wo-h" id="texts" style="margin-top:22px">{{ __('Which messages') }}</h3>
        @foreach(Texts::kinds() as $kind)
        <div class="wo-kind">
            <div>
                <b id="k-{{ $kind }}" class="text-gray-800">{{ Texts::label($kind) }}</b>
                <div class="wo-small">{{ Texts::who($kind) }}</div>
                @unless($practice)
                <div class="wo-row mt-2">
                    @foreach(Texts::LANGUAGES as $l)<span class="wo-pill {{ $approval($kind, $l)[0] }}">{{ strtoupper($l) }}: {{ $approval($kind, $l)[1] }}</span>@endforeach
                </div>
                @endunless
            </div>
            <div><select class="wo-in w-full" name="modes[{{ $kind }}]" aria-labelledby="k-{{ $kind }}">
                @foreach(Texts::modes($kind) as $m)<option value="{{ $m }}" @selected(old('modes.'.$kind, $account->mode($kind)) === $m)>{{ $modeWords[$m] }}</option>@endforeach
            </select></div>
            <details><summary>{{ __('Read the message') }}</summary>
                @foreach(Texts::LANGUAGES as $l)
                <div class="wo-bubble" lang="{{ $l }}">{{ Texts::fill($kind, $l, Texts::example($kind)) }}</div>
                @if($account->template($kind, $l)['reason'])<p class="wo-err">{{ __('Meta said: :why', ['why' => $account->template($kind, $l)['reason']]) }}</p>@endif
                @endforeach
            </details>
        </div>
        @endforeach

        <h3 class="wo-h" style="margin-top:22px">{{ __('When') }}</h3>
        <div class="wo-grid">
            <div>
                <label class="wo-lab" for="days_before_1">{{ __('Remind of a fee before its date') }}</label>
                <div class="wo-row wo-sub">
                    <input class="wo-in" type="number" min="0" max="60" id="days_before_1" name="days_before_1" value="{{ old('days_before_1', $days[0] ?? 7) }}" required style="width:80px"> {{ __('days before, and again') }}
                    <input class="wo-in" type="number" min="0" max="60" name="days_before_2" value="{{ old('days_before_2', $days[1] ?? '') }}" style="width:80px" aria-label="{{ __('Second reminder, days before') }}"> {{ __('days before') }}
                </div>
            </div>
            <div>
                <label class="wo-lab" for="late_every">{{ __('Remind of a late fee') }}</label>
                <div class="wo-row wo-sub">{{ __('every') }}
                    <input class="wo-in" type="number" min="3" max="90" id="late_every" name="late_every" value="{{ old('late_every', $account->setting('late_every')) }}" required style="width:80px"> {{ __('days, at most') }}
                    <input class="wo-in" type="number" min="1" max="12" name="late_times" value="{{ old('late_times', $account->setting('late_times')) }}" required style="width:80px" aria-label="{{ __('At most this many times') }}"> {{ __('times') }}
                </div>
            </div>
            <div>
                <label class="wo-lab" for="deadline_1">{{ __('Remind teachers before marks close') }}</label>
                <div class="wo-row wo-sub">
                    <input class="wo-in" type="number" min="0" max="30" id="deadline_1" name="deadline_1" value="{{ old('deadline_1', $deadline[0] ?? 3) }}" required style="width:80px"> {{ __('days before, and again') }}
                    <input class="wo-in" type="number" min="0" max="30" name="deadline_2" value="{{ old('deadline_2', $deadline[1] ?? '') }}" style="width:80px" aria-label="{{ __('Second reminder, days before') }}"> {{ __('days before') }}
                </div>
            </div>
            <div>
                <label class="wo-lab" for="from">{{ __('Messages leave only between') }}</label>
                <div class="wo-row wo-sub">
                    <input class="wo-in" type="time" id="from" name="from" value="{{ old('from', $account->setting('from')) }}" required style="width:130px"> {{ __('and') }}
                    <input class="wo-in" type="time" name="until" value="{{ old('until', $account->setting('until')) }}" required style="width:130px" aria-label="{{ __('Until') }}">
                </div>
                <label class="wo-check mt-2"><input type="checkbox" name="sunday" value="1" @checked($again ? old('sunday') : $account->setting('sunday'))> {{ __('Also on Sundays') }}</label>
            </div>
        </div>

        <h3 class="wo-h" style="margin-top:22px">{{ __('To whom') }}</h3>
        <p class="wo-small mb-3">{{ __('WhatsApp requires that people agree first. Nobody is written to before they said yes, and STOP ends it at once. A family gets one message, whatever the number of its children.') }}</p>
        <label class="wo-check"><input type="checkbox" name="ask" value="1" @checked($again ? old('ask') : $account->setting('ask'))> {{ __('Ask parents, applicants and teachers on their own page whether the school may write to them') }}</label>
        <details class="mt-3"><summary>{{ __('A sentence for the paper registration form') }}</summary>
            <div class="wo-copy"><code id="wo-form-en">{{ __('I agree that :school may write to me on WhatsApp about fees, payments and report cards. Number: ____________ Yes / No. I can stop it at any time by replying STOP.', ['school' => $school], 'en') }}</code><button type="button" class="wo-btn" data-copy="wo-form-en">{{ __('Copy') }}</button></div>
            <div class="wo-copy"><code id="wo-form-fr">{{ __('I agree that :school may write to me on WhatsApp about fees, payments and report cards. Number: ____________ Yes / No. I can stop it at any time by replying STOP.', ['school' => $school], 'fr') }}</code><button type="button" class="wo-btn" data-copy="wo-form-fr">{{ __('Copy') }}</button></div>
        </details>
        <div class="mt-5"><button class="wo-btn main">{{ __('Save') }}</button></div>
    </form>

    {{-- The connection --}}
    <section class="wo-card" id="connection">
        <h3 class="wo-h">{{ __('The school\'s number') }}</h3>
        @if($connected)
        <dl class="wo-state">
            <div><dt>{{ __('Number') }}</dt><dd>{{ $account->display_number ?: '—' }}</dd></div>
            <div><dt>{{ __('Name people see') }}</dt><dd>{{ $account->verified_name ?: '—' }}</dd></div>
            <div><dt>{{ __('People in 24 hours') }}</dt><dd>{{ $account->dailyLimit() === PHP_INT_MAX ? __('No limit') : number_format($account->dailyLimit(), 0, '', ' ') }}</dd></div>
            <div><dt>{{ __('How people take it') }}</dt><dd>{{ $quality[$account->quality] ?? __('Not known yet') }}</dd></div>
            <div><dt>{{ __('Last checked') }}</dt><dd>{{ $account->checked_at ? format_date($account->checked_at, true) : __('Never') }}</dd></div>
            <div><dt>{{ __('Meta reports back') }}</dt><dd>{{ $account->last_webhook_at ? __('Yes, last :when', ['when' => $account->last_webhook_at->diffForHumans()]) : ($account->webhook_verified_at ? __('Address accepted, no news yet') : __('Not set up (step 7)')) }}</dd></div>
        </dl>
        <div class="wo-row">
            <form method="post" action="{{ route('admin.whatsapp-settings.check') }}">@csrf<button class="wo-btn">{{ __('Check the connection') }}</button></form>
            <form method="post" action="{{ route('admin.whatsapp-settings.texts') }}">@csrf<button class="wo-btn">{{ __('Ask Meta to approve the messages') }}</button></form>
        </div>
        <form method="post" action="{{ route('admin.whatsapp-settings.test') }}" class="wo-row mt-3">
            @csrf
            <label for="wo-test" class="wo-small">{{ __('Send an example to your own phone:') }}</label>
            <input class="wo-in" id="wo-test" name="number" inputmode="tel" placeholder="677 00 00 00" required style="width:180px">
            <button class="wo-btn">{{ __('Send example') }}</button>
        </form>
        @else
        <p class="wo-sub">{{ __('Not connected. Follow the steps, then fill in the four boxes.') }}</p>
        @endif

        @unless($reachable)
            <div class="wo-note warn mt-3">{{ __('Meta cannot reach this address (:address), because it is only known inside the school. Messages can go out, but the system will not hear whether they arrived, nor what people answer, nor STOP. It needs the school\'s public https address first.', ['address' => $callback]) }}</div>
        @endunless

        <details class="mt-4" @if(! $connected) open @endif><summary>{{ __('How to connect the number, step by step') }}</summary>
            <ol class="wo-steps">
                <li><b>{{ __('Have these ready.') }}</b> {{ __('A SIM card that has never been on WhatsApp (or whose WhatsApp was deleted), a bank card, the school\'s registration papers, and a Facebook account for the person who will look after it.') }}</li>
                <li><b>{{ __('Open a business account.') }}</b> {{ __('At business.facebook.com, create a business portfolio in the school\'s own name.') }}</li>
                <li><b>{{ __('Create the app.') }}</b> {{ __('At developers.facebook.com, choose My Apps, Create App, and the use case "Connect with customers through WhatsApp". Link it to the school\'s business portfolio.') }}</li>
                <li><b>{{ __('Add the SIM\'s number.') }}</b> {{ __('In WhatsApp Manager, choose Phone numbers, Add phone number. The name people see must be the school\'s real name. Meta sends a code to the SIM; type it in.') }}</li>
                <li><b>{{ __('Make the access token.') }}</b> {{ __('In Business Settings, choose Users, System users, and add one as Admin. Assign it the app and the WhatsApp account with full control. Then press Generate token, choose the longest life offered, and tick business_management, whatsapp_business_management and whatsapp_business_messaging. It is shown only once: paste it below straight away.') }}</li>
                <li><b>{{ __('Fill in the four boxes below and save.') }}</b> {{ __('The two IDs are on the app\'s page under WhatsApp, API Setup. The app secret is under App settings, Basic. Then press "Register the number".') }}</li>
                <li><b>{{ __('Let Meta report back.') }}</b> {{ __('On the app\'s page, under WhatsApp, Configuration, paste this address and this word, then subscribe to "messages", "message_template_status_update" and "template_category_update". Switch the app to Live.') }}
                    <div class="wo-copy"><code id="wo-url">{{ $callback }}</code><button type="button" class="wo-btn" data-copy="wo-url">{{ __('Copy the address') }}</button></div>
                    <div class="wo-copy"><code id="wo-word">{{ $account->verify_token }}</code><button type="button" class="wo-btn" data-copy="wo-word">{{ __('Copy the word') }}</button></div>
                </li>
                <li><b>{{ __('Add the bank card.') }}</b> {{ __('In Business Settings, Billing, add a payment method to the WhatsApp account. Meta takes a small amount for each message the school starts, and sends nothing without a card. Choose the currency with care: it cannot be changed later.') }}</li>
                <li><b>{{ __('Have the messages approved.') }}</b> {{ __('Press "Ask Meta to approve the messages" above. It usually takes less than a day.') }}</li>
                <li><b>{{ __('Have the school verified.') }}</b> {{ __('In Business Settings, Security Centre, send the registration papers. Until then the school may write to 250 different people in 24 hours; afterwards to 2,000 and more.') }}</li>
            </ol>
        </details>

        <h3 class="wo-h" style="margin-top:22px">{{ $connected ? __('Change the connection') : __('The four boxes') }}</h3>
        <form method="post" action="{{ route('admin.whatsapp-settings.connect') }}" autocomplete="off">
            @csrf
            <div class="wo-grid">
                <div><label class="wo-lab" for="phone_number_id">{{ __('Phone number ID') }}</label><input class="wo-in w-full" id="phone_number_id" name="phone_number_id" inputmode="numeric" value="{{ old('phone_number_id', $account->phone_number_id) }}" required><span class="wo-small">{{ __('A long number, not the phone number itself.') }}</span>@error('phone_number_id')<span class="wo-err">{{ $message }}</span>@enderror</div>
                <div><label class="wo-lab" for="waba_id">{{ __('WhatsApp Business Account ID') }}</label><input class="wo-in w-full" id="waba_id" name="waba_id" inputmode="numeric" value="{{ old('waba_id', $account->waba_id) }}" required>@error('waba_id')<span class="wo-err">{{ $message }}</span>@enderror</div>
                <div><label class="wo-lab" for="access_token">{{ __('Access token') }}</label><input class="wo-in w-full" type="password" id="access_token" name="access_token" autocomplete="new-password" @if($account->token()) placeholder="{{ __('Saved. Leave empty to keep it.') }}" @else required @endif><span class="wo-small">{{ __('Kept locked away; nobody can read it here again.') }}</span>@error('access_token')<span class="wo-err">{{ $message }}</span>@enderror</div>
                <div><label class="wo-lab" for="app_secret">{{ __('App secret') }}</label><input class="wo-in w-full" type="password" id="app_secret" name="app_secret" autocomplete="new-password" @if($account->appSecret()) placeholder="{{ __('Saved. Leave empty to keep it.') }}" @else required @endif>@error('app_secret')<span class="wo-err">{{ $message }}</span>@enderror</div>
            </div>
            <div class="mt-4"><button class="wo-btn main">{{ __('Save and check') }}</button></div>
        </form>

        @if($connected)
        <h3 class="wo-h" style="margin-top:22px">{{ __('Register the number') }}</h3>
        <p class="wo-small mb-2">{{ __('Once, before the first message. Choose six digits and write them down with the school\'s papers: Meta asks for them if the number is ever moved.') }}</p>
        <form method="post" action="{{ route('admin.whatsapp-settings.register') }}" class="wo-row" autocomplete="off">
            @csrf
            <input class="wo-in" name="pin" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required aria-label="{{ __('Six digits') }}" placeholder="{{ __('Six digits') }}" style="width:140px">
            <button class="wo-btn">{{ __('Register the number') }}</button>
        </form>
        @error('pin')<p class="wo-err">{{ $message }}</p>@enderror

        <form method="post" action="{{ route('admin.whatsapp-settings.disconnect') }}" class="mt-6" data-ask="{{ __('Disconnect the school\'s number? No message goes any more, and the keys have to be pasted again to start.') }}">
            @csrf
            <button class="wo-btn bad">{{ __('Disconnect the number') }}</button>
        </form>
        @endif
    </section>
</div>
@endsection

@push('scripts')
<script>
[].forEach.call(document.querySelectorAll('[data-copy]'), function (b) {
    b.addEventListener('click', function () {
        var box = document.getElementById(b.getAttribute('data-copy')), was = b.textContent;
        var said = function () { b.textContent = @js(__('Copied')); setTimeout(function () { b.textContent = was; }, 1800); };
        var pick = function () { var r = document.createRange(); r.selectNodeContents(box); var s = getSelection(); s.removeAllRanges(); s.addRange(r); try { document.execCommand('copy') && said(); } catch (e) {} };
        if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(box.textContent).then(said, pick); } else { pick(); }
    });
});
</script>
@endpush
