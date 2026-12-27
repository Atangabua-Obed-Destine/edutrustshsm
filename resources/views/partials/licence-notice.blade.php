{{--
    How the licence stands, on every page, for as long as somebody has to know.

    $for    staff | family
    $item   the part of the system these pages belong to, for families
--}}
@php
    $lcService = app(\App\Services\Licence::class);
    $lc = rescue(fn () => $lcService->now(), null, false);
    $lcOver = $lc && $lc['state'] === \App\Services\Licence::OVER;
    $lcDate = fn ($day) => $day?->translatedFormat('j F Y');
    $lcMay = $for === 'staff' && auth()->user()?->can('licence.view');
    // The part of the system this page belongs to, when the licence is without it.
    $lcPart = $lc && $for === 'staff' ? collect((array) config('licence.items'))->first(fn ($part, $key) => request()->routeIs(...$part['routes']) && ! $lcService->has($key)) : null;
    $lcSays = match (true) {
        ! $lc => null,
        $for === 'family' => $lcOver || ! $lcService->has($item) ? __('Nothing can be sent to the school from here at the moment. You can still read everything. Please contact the school.') : null,
        $lcOver => __('The licence of this school has run out. Everything can be read, but nothing can be added or changed until a new code is entered.'),
        (bool) $lcPart => __('":part" is not in the licence of this school, so it can only be read. Ask EduTrust to add it.', ['part' => __($lcPart['name'])]),
        ! $lcMay => null,
        $lc['state'] === \App\Services\Licence::GRACE => __('The licence ended on :end. The school can go on working until :stops; after that everything can only be read.', ['end' => $lcDate($lc['until']), 'stops' => $lcDate($lc['stops'])]),
        $lc['state'] === \App\Services\Licence::TRIAL => __('This school is trying EduTrust until :end. After that a licence code is needed to go on working.', ['end' => $lcDate($lc['until'])]),
        $lc['left'] <= (int) config('licence.remind_days') => trans_choice('{0} The licence ends today.|{1} The licence ends tomorrow, on :end.|[2,*] The licence ends in :count days, on :end.', $lc['left'], ['count' => $lc['left'], 'end' => $lcDate($lc['until'])]),
        $lc['clock'] => __('The date of this computer is wrong: it says :now, but this system has already worked on :seen. Put the date right.', ['now' => $lcDate(now()), 'seen' => $lcDate($lc['today'])]),
        default => null,
    };
    $lcBad = $lcOver || ($lc && $lc['state'] === \App\Services\Licence::GRACE);
@endphp
@if($lcSays && ! request()->routeIs('admin.licence.show'))
<div class="no-print" role="status" style="display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;margin:0 0 16px;padding:10px 16px;border-radius:10px;font-size:14px;line-height:1.5;{{ $lcBad ? 'background:#fef2f2;border:1px solid #fecaca;color:#991b1b' : 'background:#fffbeb;border:1px solid #fde68a;color:#78450a' }}">
    <span style="flex:1 1 320px">{{ $lcSays }}</span>
    @if($lcMay)<a href="{{ route('admin.licence.show') }}" style="font-weight:600;text-decoration:underline;white-space:nowrap">{{ __('Open the Licence page') }}</a>@endif
</div>
@endif
