@extends('layouts.admin')
@section('title', __('Licence'))
@section('breadcrumb', __('System Settings') . ' > ' . __('Licence'))

@section('content')
@include('admin.whatsapp._style')
{{-- The bill is photographed, often from a phone: nothing of it may be cut off. --}}
<style>@media (max-width:640px){.lic-bill .lic-each{display:none}.lic-bill th,.lic-bill td{padding-left:4px;padding-right:4px}.lic-bill td:last-child{white-space:nowrap}}</style>
@php
    use App\Services\Licence;
    $day = fn ($d) => $d?->translatedFormat('j F Y');
    $may = auth()->user()->can('licence.enter');
    [$tone, $word] = match ($now['state']) {
        Licence::LICENSED => ['good', __('Licensed')],
        Licence::TRIAL => ['acc', __('On trial')],
        Licence::GRACE => ['warn', __('Ended, still open')],
        Licence::WAITING => ['', __('Not needed yet')],
        default => ['bad', __('Run out')],
    };
    $names = \App\Support\LevelContext::labels();
    $sum = $roll['levels']['nursery_primary'] * $rates['nursery_primary'] + $roll['levels']['secondary'] * $rates['secondary'];
    $year = Licence::yearName(Licence::yearOf($now['today']));
    $shown = array_filter($roll['levels']) ?: array_intersect_key($roll['levels'], array_flip(\App\Support\LevelContext::options()));
@endphp
<div class="wo">
    <div>
        <h2 class="text-xl font-bold text-gray-800">{{ __('Licence') }}</h2>
        <p class="wo-sub">{{ __('EduTrust is licensed for one school year at a time, for a number of pupils. Pay, then enter the code you are given. No internet is needed.') }}</p>
    </div>

    @if($now['trouble'])<div class="wo-note bad" role="alert">{{ $now['trouble'] }}</div>@endif
    @if($other)<div class="wo-note bad" role="alert">{{ __('This licence was made for :name. Papers printed here say so. If the school has changed its name, ask EduTrust for a new list.', ['name' => $other]) }}</div>@endif
    @if($now['clock'])<div class="wo-note warn" role="alert">{{ __('The date of this computer is wrong: it says :now, but this system has already worked on :seen. Put the date right.', ['now' => $day(now()), 'seen' => $day($now['today'])]) }}</div>@endif

    <div class="wo-card">
        <div class="wo-row" style="justify-content:space-between;margin-bottom:14px">
            <h3 class="wo-h" style="margin:0">{{ $now['book']?->school() ?? $name }}</h3>
            <span class="wo-pill {{ $tone }}">{{ $word }}</span>
        </div>
        <dl class="wo-state">
            <div><dt>{{ __('School year') }}</dt><dd>{{ $now['year'] ?? '—' }}</dd></div>
            @if($now['state'] !== Licence::WAITING)<div><dt>{{ $now['state'] === Licence::TRIAL ? __('Trial ends') : ($now['state'] === Licence::LICENSED ? __('Good until') : __('Ended on')) }}</dt><dd>{{ $day($now['until']) ?? '—' }}</dd></div>@endif
            <div><dt>{{ __('Pupils paid for') }}</dt><dd>{{ $now['pupils'] ?? ($now['state'] === Licence::LICENSED ? __('Any number') : '—') }}</dd></div>
            <div><dt>{{ __('Pupils on the roll') }}</dt><dd>{{ $roll['total'] }}</dd></div>
        </dl>
        @if($now['state'] === Licence::WAITING)
            <p class="wo-small" style="margin:0">{{ __('This version of EduTrust does not ask for a licence yet. The days of trial begin with the update that does.') }}</p>
        @elseif($now['state'] === Licence::OVER)
            <p class="wo-note bad" style="margin:0">{{ __('Everyone can sign in and read everything, and backups go on. Nothing can be added or changed until a new code is entered.') }}</p>
        @elseif($now['state'] === Licence::GRACE)
            <p class="wo-note warn" style="margin:0">{{ __('The school can go on working until :stops. After that everything can only be read.', ['stops' => $day($now['stops'])]) }}</p>
        @elseif($now['pupils'] !== null && $roll['total'] > $now['pupils'])
            <p class="wo-note warn" style="margin:0">{{ __('There are more pupils than were paid for. New pupils can be added up to :most; then a code for more pupils is needed.', ['most' => $licence->most()]) }}</p>
        @endif
        @if($now['apart'])
            <p class="wo-small" style="margin:12px 0 0">
                @foreach($now['apart'] as $item)
                    <span class="wo-pill {{ $licence->has($item) ? 'good' : '' }}">{{ __(config("licence.items.{$item}.name") ?? $item) }}: {{ $licence->has($item) ? __('included') : __('not included') }}</span>
                @endforeach
            </p>
        @endif
    </div>

    @if($may && $now['book'])
    <form class="wo-card" method="post" action="{{ route('admin.licence.enter') }}">
        @csrf
        <label class="wo-h" for="lic-code" style="display:block">{{ __('Enter a code') }}</label>
        <div class="wo-row">
            <input class="wo-in" id="lic-code" name="code" value="{{ old('code') }}" required autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="60" placeholder="XXXX-XXXX-XXXX-XXXX" style="font-family:ui-monospace,Consolas,monospace;font-size:17px;letter-spacing:.06em;width:290px" @error('code') aria-invalid="true" aria-describedby="lic-code-err" @enderror>
            <button class="wo-btn main">{{ __('Use this code') }}</button>
        </div>
        @error('code')<span class="wo-err" id="lic-code-err" role="alert">{{ $message }}</span>@enderror
        <p class="wo-small" style="margin:8px 0 0">{{ __('Capital or small letters, with or without the dashes. O is read as zero, I and L as one.') }}</p>
    </form>
    @endif

    <div class="wo-card">
        <h3 class="wo-h">{{ __('To pay for the year') }} {{ $year }}</h3>
        <p class="wo-sub" style="margin:0 0 12px">{{ __('Take a photo of this part and send it to EduTrust.') }}</p>
        <div class="wo-wrap">
        <table class="wo-table lic-bill">
            <thead><tr><th>{{ __('Level') }}</th><th style="text-align:right">{{ __('Pupils') }}</th><th class="lic-each" style="text-align:right">{{ __('Each') }}</th><th style="text-align:right">{{ __('Amount') }}</th></tr></thead>
            <tbody>
                @foreach($shown as $level => $n)
                <tr><td>{{ $names[$level] }}</td><td style="text-align:right">{{ $n }}</td><td class="lic-each" style="text-align:right">{{ format_currency($rates[$level]) }}</td><td style="text-align:right">{{ format_currency($n * $rates[$level]) }}</td></tr>
                @endforeach
                @if($roll['unplaced'])<tr><td>{{ __('Not in a class yet') }}</td><td style="text-align:right">{{ $roll['unplaced'] }}</td><td class="lic-each"></td><td></td></tr>@endif
                <tr><td><b>{{ __('Total') }}</b></td><td style="text-align:right"><b>{{ $roll['total'] }}</b></td><td class="lic-each"></td><td style="text-align:right"><b>{{ format_currency($sum) }}</b></td></tr>
            </tbody>
        </table>
        </div>
        <dl class="wo-state" style="margin-top:14px;margin-bottom:0">
            <div><dt>{{ __('School') }}</dt><dd>{{ $name }}</dd></div>
            <div><dt>{{ __('Date') }}</dt><dd>{{ $day(now()) }}</dd></div>
            <div><dt>{{ __('In the last 30 days') }}</dt><dd>{{ __(':came added, :left left, :deleted deleted', ['came' => $roll['came'], 'left' => $roll['left'], 'deleted' => $roll['deleted']]) }}</dd></div>
            <div><dt>{{ __('Check letters') }}</dt><dd style="font-family:ui-monospace,Consolas,monospace;letter-spacing:.08em">{{ $check ?? '—' }}</dd></div>
        </dl>
    </div>

    @if($now['codes'])
    <div class="wo-card">
        <h3 class="wo-h">{{ __('Codes entered here') }}</h3>
        <div class="wo-wrap">
        <table class="wo-table">
            <thead><tr><th>{{ __('Code') }}</th><th>{{ __('Opens') }}</th><th>{{ __('Entered') }}</th></tr></thead>
            <tbody>
            @foreach(array_reverse($now['codes']) as $c)
                <tr><td style="font-family:ui-monospace,Consolas,monospace">…{{ substr($c['code'], -4) }}</td><td>{{ $licence->inWords($c) }}</td><td>{{ \Carbon\Carbon::parse($c['at'])->translatedFormat('j F Y H:i') }}@if($c['by'])<small>{{ $c['by'] }}</small>@endif</td></tr>
            @endforeach
            </tbody>
        </table>
        </div>
    </div>
    @endif

    @if($may)
    <div class="wo-card">
        <details @if(! $now['book'] || $errors->has('list')) open @endif>
            <summary>{{ $now['book'] ? __('Load a new list of codes') : __('Load the list of codes of this school') }}</summary>
            <p class="wo-sub" style="margin:10px 0">{{ __('EduTrust gives each school a file with its own list. It is loaded once, when the system is installed, and holds no code that can be read.') }}
                @if($loadedAt){{ __('The one here was loaded on :date.', ['date' => $day(\Carbon\Carbon::parse($loadedAt))]) }}@endif</p>
            <form class="wo-row" method="post" action="{{ route('admin.licence.load') }}" enctype="multipart/form-data">
                @csrf
                <label class="sr-only" for="lic-list">{{ __('The file') }}</label>
                <input class="wo-in" id="lic-list" type="file" name="list" required>
                <button class="wo-btn">{{ __('Load the list') }}</button>
            </form>
            @error('list')<span class="wo-err" role="alert">{{ $message }}</span>@enderror
        </details>
    </div>
    @endif
</div>
@endsection
