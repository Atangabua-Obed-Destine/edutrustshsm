{{--
    "May the school write to you on WhatsApp?", on the person's own page.

    $person   the parent, applicant or member of staff
    $action   where the answer goes
    $always   true: stays after the answer, to change it
--}}
@php
    $waAsks = \App\Models\WhatsAppAccount::asks();
    $waAnswer = rescue(fn () => \App\Models\WhatsAppConsent::of($person), null, false);
    $waShow = ($always ?? false) ? ($waAsks || $waAnswer) : ($waAsks && ! $waAnswer);
@endphp
@if($waShow)
@php
    $waYes = (bool) $waAnswer?->agreed;
    $waOwn = array_map(fn ($n) => \App\Support\WhatsAppNumber::show((string) $n), array_keys(\App\Models\WhatsAppConsent::numbers($person)));
    $waNumber = old('wa_number', $waAnswer?->number ? \App\Support\WhatsAppNumber::show($waAnswer->number) : ($waOwn[0] ?? ''));
    $waLanguage = old('wa_language', $waAnswer?->language ?? app()->getLocale());
    $waSchool = \App\Models\WhatsAppAccount::school();
@endphp
@once
<style>
.wa-ask{display:flex;gap:12px 16px;align-items:flex-start;margin:0 0 20px;padding:16px;border:1px solid #a9dcbf;border-radius:12px;background:#f1faf4;color:#1f2a44;font-size:14.5px;line-height:1.5}
.wa-ask>.wa-ico{flex:none;color:#0f7a41;font-size:26px;margin-top:2px}
.wa-ask>div{flex:1 1 200px;min-width:0}
.wa-ask h3{margin:0 0 3px;font-size:16px;font-weight:600;color:#12331f}
.wa-ask p{margin:0 0 4px}
.wa-ask small{display:block;color:#4d5b72;font-size:13px}
.wa-ask form{margin-top:12px}
.wa-ask .wa-row{display:flex;flex-wrap:wrap;gap:10px 14px;align-items:flex-end}
.wa-ask label{display:block;font-size:13px;font-weight:600;color:#33415c}
.wa-ask input,.wa-ask select{display:block;margin-top:4px;min-height:44px;padding:8px 12px;border:1px solid #b9c5d6;border-radius:9px;background:#fff;color:#1f2a44;font-size:16px;font-weight:400;max-width:100%;width:210px}
.wa-ask select{appearance:auto;-webkit-appearance:menulist;width:150px}
.wa-ask .wa-go{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
.wa-ask button{min-height:44px;padding:8px 18px;border-radius:9px;border:1px solid #b9c5d6;background:#fff;color:#1f2a44;font-size:15px;font-weight:600;cursor:pointer}
.wa-ask button.yes{background:#0f7a41;border-color:#0f7a41;color:#fff}
.wa-ask .wa-bad{color:#a01c1c;font-size:13.5px;margin:6px 0 0}
.wa-ask :focus-visible{outline:3px solid #7db7ff;outline-offset:1px}
@media (max-width:480px){.wa-ask>.wa-ico{display:none}.wa-ask input,.wa-ask select{width:100%}.wa-ask label{flex:1 1 100%}.wa-ask button{flex:1 1 auto}}
@media print{.wa-ask{display:none}}
</style>
@endonce
@include('partials.whatsapp-symbol')
<section class="wa-ask" id="whatsapp" aria-labelledby="waAskTitle">
    @include('partials.whatsapp-icon')
    <div>
        <h3 id="waAskTitle">
            @if($waAnswer)
                {{ $waYes ? __('We may write to you on WhatsApp') : __('We do not write to you on WhatsApp') }}
            @else
                {{ __('May :school write to you on WhatsApp?', ['school' => $waSchool]) }}
            @endif
        </h3>
        <p>
            @if($person instanceof \App\Models\User)
                {{ __('Only short reminders when a marks deadline is near.') }}
            @elseif($person instanceof \App\Models\Applicant)
                {{ __('Only short messages when there is news about an application. Never your password.') }}
            @else
                {{ __('Short messages about your children\'s fees, your payments and when a report card is ready. Never marks, never your password.') }}
            @endif
        </p>
        <small>{{ __('You can change your answer at any time, or reply STOP.') }}</small>

        <form method="post" action="{{ $action }}">
            @csrf
            <div class="wa-row">
                <label>{{ __('Your WhatsApp number') }}
                    <input type="tel" name="wa_number" value="{{ $waNumber }}" maxlength="30" autocomplete="tel" placeholder="677 12 34 56" @if(count($waOwn) > 1) list="waOwn" @endif>
                </label>
                @if(count($waOwn) > 1)<datalist id="waOwn">@foreach($waOwn as $n)<option value="{{ $n }}">@endforeach</datalist>@endif
                <label>{{ __('Language') }}
                    <select name="wa_language"><option value="en" @selected($waLanguage === 'en')>English</option><option value="fr" @selected($waLanguage === 'fr')>Français</option></select>
                </label>
            </div>
            @error('wa_number')<p class="wa-bad" role="alert">{{ $message }}</p>@enderror
            <div class="wa-go">
                <button class="yes" name="wa_answer" value="yes">{{ $waYes ? __('Save') : __('Yes, you may') }}</button>
                @if(! $waAnswer || $waYes)
                <button name="wa_answer" value="no">{{ $waYes ? __('Stop the messages') : __('No, thank you') }}</button>
                @endif
            </div>
        </form>
    </div>
</section>
@endif
