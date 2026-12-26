{{-- The bar over a card on the screen: $title, $print, $backUrl, $paper. --}}
<div class="print-bar no-print">
    <span>{{ $title }}</span>
    {{-- For the office, not for a parent at home. --}}
    @if($paper['colour'] !== 'white' && ! request()->routeIs('parent.*'))
    <span class="paper"><i></i>{{ __('Paper: :colour. Put it in the printer first; the colour on this screen is not printed.', ['colour' => \App\Support\ReportPaper::label($paper['colour'])]) }}</span>
    @endif
    <div style="display:flex; gap:10px; align-items:center;">
        <a href="{{ $backUrl }}" style="color:#cbd5e1; text-decoration:none; font-size:12px; white-space:nowrap;">&larr; {{ __('Back to List') }}</a>
        <button onclick="window.print()">{{ $print }}</button>
    </div>
</div>
<div style="height:56px;" class="no-print"></div>
