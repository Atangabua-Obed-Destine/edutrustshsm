{{--
    THE letterhead for every printed document, so they all read as one school.
    The school's name, logo, motto and contacts come only from School
    Settings; never type them into a document view (paxhitestbed parity).

    Options:
      $school   SchoolSetting (defaults to the current one)
      $forPdf   true (default) for DomPDF, which needs a file path for the
                logo; false for a page printed from the browser, which needs a URL
      $compact  true for small documents (receipts): smaller type, no rule

    Tables only, no flex or grid: DomPDF does not lay those out.
--}}
@php
    $school = $school ?? \App\Models\SchoolSetting::current();
    $forPdf = $forPdf ?? true;
    $compact = $compact ?? false;
    $logoFile = $school?->logo ? public_path('storage/'.$school->logo) : null;
    $logoSrc = $logoFile && file_exists($logoFile) ? ($forPdf ? $logoFile : asset('storage/'.$school->logo)) : null;
    $stateBlock = (bool) setting('letterhead.state_block', false);
    // A school that runs both levels answers to two ministries: a paper about
    // a nursery or primary pupil carries the one for basic education.
    $ofPrimary = \App\Support\LevelContext::ofPage() === 'nursery_primary';
    $state = fn (string $line) => ($ofPrimary ? setting('letterhead.primary_'.$line) : null) ?: setting('letterhead.'.$line);
    // The orders that authorise one level are never printed for the other.
    $orders = setting($ofPrimary ? 'letterhead.primary_orders' : 'letterhead.orders');
    // Paper of a school that uses another school's licence says whose it is.
    $licensedTo = rescue(fn () => app(\App\Services\Licence::class)->otherName($school?->school_name), null, false);
@endphp

@if($stateBlock)
<table style="width:100%; border-collapse:collapse; margin-bottom:4px; font-size:{{ $compact ? '7.5px' : '8.5px' }}; line-height:1.25;">
    <tr>
        <td style="width:45%; text-align:center; vertical-align:top;">
            <div style="font-weight:bold;">RÉPUBLIQUE DU CAMEROUN</div>
            <div style="font-style:italic;">Paix – Travail – Patrie</div>
            <div>*****</div>
            @if($state('ministry_fr'))<div style="font-weight:bold; text-transform:uppercase;">{{ $state('ministry_fr') }}</div>@endif
            @if($state('delegation_fr'))<div style="text-transform:uppercase;">{{ $state('delegation_fr') }}</div>@endif
        </td>
        <td style="width:10%;"></td>
        <td style="width:45%; text-align:center; vertical-align:top;">
            <div style="font-weight:bold;">REPUBLIC OF CAMEROON</div>
            <div style="font-style:italic;">Peace – Work – Fatherland</div>
            <div>*****</div>
            @if($state('ministry_en'))<div style="font-weight:bold; text-transform:uppercase;">{{ $state('ministry_en') }}</div>@endif
            @if($state('delegation_en'))<div style="text-transform:uppercase;">{{ $state('delegation_en') }}</div>@endif
        </td>
    </tr>
</table>
@endif

<table style="width:100%; border-collapse:collapse; margin-bottom:{{ $compact ? '3px' : '6px' }};">
    <tr>
        <td style="width:{{ $compact ? '48px' : '70px' }}; vertical-align:middle;">
            @if($logoSrc)
                <img src="{{ $logoSrc }}" alt="" style="width:{{ $compact ? '42px' : '62px' }}; height:{{ $compact ? '42px' : '62px' }}; object-fit:contain;">
            @endif
        </td>
        <td style="text-align:center; vertical-align:middle;">
            <div style="font-size:{{ $compact ? '13px' : '16px' }}; font-weight:bold; text-transform:uppercase; letter-spacing:0.5px;">
                {{ $school?->school_name ?? config('app.name') }}
            </div>
            @if($school?->motto)
                <div style="font-size:9px; font-style:italic; color:#555; margin-top:1px;">{{ $school->motto }}</div>
            @endif
            <div style="font-size:9px; color:#444; margin-top:3px;">
                {{ collect([$school?->address, $school?->city, $school?->region])->filter()->join(', ') }}
                @if($school?->po_box) — {{ __('P.O. Box') }} {{ $school->po_box }} @endif
            </div>
            <div style="font-size:9px; color:#444;">
                {{ collect([$school?->phone, $school?->email])->filter()->join(' · ') }}
            </div>
            @if($licensedTo)<div style="font-size:7.5px; color:#444; margin-top:2px;">{{ __('EduTrust licensed to :name', ['name' => $licensedTo]) }}</div>@endif
            @if(! $compact && $orders)<div style="font-size:7.5px; color:#444; margin-top:2px;">{{ $orders }}</div>@endif
        </td>
        <td style="width:{{ $compact ? '48px' : '70px' }};"></td>
    </tr>
</table>

@unless($compact)
<div style="border-bottom:2px solid #1f2937; margin-bottom:14px;"></div>
@endunless
