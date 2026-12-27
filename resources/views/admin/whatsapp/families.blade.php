@extends('layouts.admin')
@section('title', __('Who agreed to WhatsApp'))
@section('breadcrumb', __('WhatsApp messages') . ' > ' . __('Who agreed to WhatsApp'))

@section('content')
@include('admin.whatsapp._style')
@php
    use App\Models\WhatsAppConsent;
    use App\Support\WhatsAppNumber;
    $may = auth()->user()->can('whatsapp.send');
    $how = ['portal' => __('on their own page'), 'form' => __('on the registration form'), 'office' => __('at the office'), 'reply' => __('by a reply on WhatsApp')];
    $opens = \App\Support\ScreenAccess::may(auth()->user(), 'admin.parent-portal.show');
@endphp
<div class="wo">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold text-gray-800">{{ __('Who agreed to WhatsApp') }}</h2>
            <p class="wo-sub">{{ __('WhatsApp requires that people agree first. Parents answer on their own page; those who answered on paper or at the desk are written down here.') }}</p>
        </div>
        <a class="wo-btn" href="{{ route('admin.whatsapp.index') }}">{{ __('All messages') }}</a>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <nav class="wo-tabs" aria-label="{{ __('Show') }}">
            @foreach(['open' => [__('No answer yet'), $counts['open']], 'yes' => [__('Said yes'), $counts['yes']], 'no' => [__('Said no'), $counts['no']], 'all' => [__('All'), $counts['all']]] as $key => [$label, $n])
            <a href="{{ route('admin.whatsapp.families', array_filter(['show' => $key, 'q' => $word, 'class' => $class])) }}" @if($show === $key) aria-current="page" @endif>{{ $label }} ({{ $n }})</a>
            @endforeach
        </nav>
        <form method="get" action="{{ route('admin.whatsapp.families') }}" class="wo-row">
            <input type="hidden" name="show" value="{{ $show }}">
            <select class="wo-in" name="class" aria-label="{{ __('Class') }}" onchange="this.form.submit()">
                <option value="">{{ __('All classes') }}</option>
                @foreach($classes as $c)<option value="{{ $c->id }}" @selected($class === $c->id)>{{ $c->name }}</option>@endforeach
            </select>
            <input class="wo-in" type="search" name="q" value="{{ $word }}" placeholder="{{ __('Name of parent or child') }}" aria-label="{{ __('Name of parent or child') }}">
            <button class="wo-btn">{{ __('Search') }}</button>
        </form>
    </div>

    @if($errors->any())<div class="wo-note bad" role="alert">{{ $errors->first() }}</div>@endif

    <form method="post" action="{{ route('admin.whatsapp.families.record') }}" id="woFamilies">
        @csrf
        <div class="wo-card" style="padding:0">
            <div class="wo-wrap">
                <table class="wo-table fold">
                    <thead><tr>
                        @if($may)<th style="width:46px"><input class="wo-tick" type="checkbox" id="woAll" aria-label="{{ __('Tick everybody') }}"></th>@endif
                        <th>{{ __('Parent') }}</th><th>{{ __('Children') }}</th><th>{{ __('Number') }}</th><th>{{ __('Language') }}</th><th>{{ __('Answer') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse($parents as $p)
                    @php
                        $answer = $answers->get($p->id);
                        $numbers = WhatsAppConsent::numbers($p);
                        $theirs = (string) $answer?->number;
                        if ($theirs !== '') {
                            $numbers[$theirs] ??= __('they gave it themselves');
                        }
                    @endphp
                        <tr>
                            @if($may)<td><input class="wo-tick wo-one" type="checkbox" name="people[]" value="{{ $p->id }}" id="p{{ $p->id }}" @checked(in_array($p->id, array_map('intval', (array) old('people')), true)) @disabled($numbers === [] && ! $answer)></td>@endif
                            <td>
                                <label for="p{{ $p->id }}" class="font-semibold text-gray-800">{{ WhatsAppConsent::name($p) }}</label>
                                @if($opens)<small><a class="text-teal-700" href="{{ route('admin.parent-portal.show', $p) }}">{{ __('Open the parent\'s page') }}</a></small>@endif
                            </td>
                            <td>{{ $p->students->map(fn ($c) => $c->full_name)->implode(', ') ?: '—' }}</td>
                            <td>
                                @if($numbers === [])
                                    <span class="wo-small">{{ __('No mobile number that WhatsApp can use.') }}</span>
                                @elseif($may)
                                    <select class="wo-in" name="numbers[{{ $p->id }}]" aria-label="{{ __('Number of :name', ['name' => WhatsAppConsent::name($p)]) }}" style="max-width:290px">
                                        @foreach($numbers as $n => $whose)<option value="{{ $n }}" @selected((string) $n === $theirs)>{{ WhatsAppNumber::show((string) $n) }} ({{ $whose }})</option>@endforeach
                                    </select>
                                @else
                                    {{ WhatsAppNumber::show($theirs !== '' ? $theirs : (string) array_key_first($numbers)) }}
                                @endif
                            </td>
                            <td>
                                @if($may)
                                <select class="wo-in" name="languages[{{ $p->id }}]" aria-label="{{ __('Language of :name', ['name' => WhatsAppConsent::name($p)]) }}">
                                    <option value="en" @selected(($answer?->language ?? app()->getLocale()) === 'en')>English</option><option value="fr" @selected(($answer?->language ?? app()->getLocale()) === 'fr')>Français</option>
                                </select>
                                @else {{ $answer ? ['en' => 'English', 'fr' => 'Français'][$answer->language] ?? '' : '—' }} @endif
                            </td>
                            <td>
                                @if($answer)
                                    <span class="wo-pill {{ $answer->agreed ? 'good' : 'bad' }}">{{ $answer->agreed ? __('Said yes') : __('Said no') }}</span>
                                    <small>{{ format_date($answer->answered_at) }}, {{ $how[$answer->how] ?? $answer->how }}@if($answer->recorder) ({{ $answer->recorder->full_name }})@endif</small>
                                @else <span class="wo-pill">{{ __('No answer yet') }}</span> @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center" style="padding:32px;color:#6b7280">{{ __('Nobody here.') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @if($may && $parents->isNotEmpty())
            <div style="padding:14px 18px;border-top:1px solid #e5e7eb">
                <label class="wo-check mb-3"><input type="checkbox" name="heard" value="1" @checked(old('heard'))> {{ __('I have the answer of each parent I ticked: on paper, or I heard it from them.') }}</label>
                <div class="wo-row">
                    <button class="wo-btn go" name="answer" value="yes">{{ __('They said yes') }}</button>
                    <button class="wo-btn" name="answer" value="no" formnovalidate>{{ __('They said no') }}</button>
                    <span class="wo-small" id="woTicked"></span>
                </div>
            </div>
            @endif
        </div>
    </form>
    @if($parents->hasPages())<div>{{ $parents->links() }}</div>@endif
</div>
@endsection

@push('scripts')
<script>
(function () {
    var all = document.getElementById('woAll'), said = document.getElementById('woTicked');
    if (!all || !said) { return; }
    var ones = [].slice.call(document.querySelectorAll('.wo-one:not(:disabled)')), WORDS = @js(__(':n ticked'));
    function count() {
        var n = ones.filter(function (o) { return o.checked; }).length;
        said.textContent = n ? WORDS.replace(':n', n) : '';
        all.checked = n > 0 && n === ones.length;
        all.indeterminate = n > 0 && n < ones.length;
    }
    all.addEventListener('change', function () { ones.forEach(function (o) { o.checked = all.checked; }); count(); });
    ones.forEach(function (o) { o.addEventListener('change', count); });
    count();
})();
</script>
@endpush
