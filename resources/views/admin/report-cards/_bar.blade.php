{{-- The bar over a card on the screen. --}}
@php
    $parent = request()->routeIs('parent.*');
    $title = ($card === 'nursery' ? __('Nursery Progress Report') : __('Report Card Preview')).' — '.$student->full_name;
    $backUrl = $parent ? route('parent.report-cards.index', $student->id)
        : route('admin.report-cards.index', ['class_section_id' => $classSection->id, 'term_id' => $termResult->term_id]);
@endphp
<div class="print-bar no-print">
    <span>{{ $title }}</span>
    {{-- For the office, not for a parent at home. --}}
    @if($paper['colour'] !== 'white' && ! $parent)
    <span class="paper"><i></i>{{ __('Paper: :colour. Put it in the printer first; the colour on this screen is not printed.', ['colour' => \App\Support\ReportPaper::label($paper['colour'])]) }}</span>
    @endif
    <div style="display:flex; gap:10px; align-items:center;">
        <a href="{{ $backUrl }}" style="color:#cbd5e1; text-decoration:none; font-size:12px; white-space:nowrap;">&larr; {{ __('Back to List') }}</a>
        @if(! $parent && auth()->user()?->can('school-settings.edit'))
        <a href="{{ route('admin.report-card-layout.edit', ['scope' => \App\Support\CardLayout::ofLevel($classSection->form), 'card' => $card]) }}" style="color:#cbd5e1; text-decoration:none; font-size:12px; white-space:nowrap;">{{ __('Arrange this card') }}</a>
        @endif
        <button onclick="window.print()">{{ $card === 'nursery' ? __('Print') : __('Print Report Card') }}</button>
    </div>
</div>
<div style="height:56px;" class="no-print"></div>
