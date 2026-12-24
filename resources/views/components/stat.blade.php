{{--
    One figure at the top of a screen: a quiet white card, a small label, the
    number large, an optional line under it. The tone is a thin accent on the
    left edge only, so a row of figures reads as one family instead of a
    rainbow of gradient tiles.

    <x-stat :label="$label" :value="$n" tone="green" :hint="$line" />
    Tones: slate (default), blue, green, red, amber, indigo.
--}}
@props(['label', 'value', 'hint' => null, 'tone' => 'slate'])
@php
    $accent = [
        'slate' => 'border-l-slate-400', 'blue' => 'border-l-blue-500', 'green' => 'border-l-emerald-500',
        'red' => 'border-l-red-500', 'amber' => 'border-l-amber-500', 'indigo' => 'border-l-indigo-500',
    ][$tone] ?? 'border-l-slate-400';
@endphp
<div {{ $attributes->merge(['class' => "bg-white rounded-lg border border-gray-200 border-l-4 {$accent} px-4 py-3"]) }}>
    <p class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ $label }}</p>
    <p class="mt-1 text-2xl font-semibold text-gray-900 tabular-nums">{{ $value }}</p>
    @if($hint)<p class="mt-0.5 text-xs text-gray-500">{{ $hint }}</p>@endif
    {{ $slot }}
</div>
