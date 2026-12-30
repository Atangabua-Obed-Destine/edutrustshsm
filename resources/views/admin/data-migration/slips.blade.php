<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('Parent slips') }}</title>
<style>
    body { font-family: Arial, Helvetica, sans-serif; margin: 0; color: #111827; }
    .bar { padding: 12px 16px; background: #f3f4f6; display: flex; gap: 12px; align-items: center; }
    .sheet { display: grid; grid-template-columns: 1fr 1fr; gap: 0; padding: 8mm; }
    .slip { border: 1px dashed #9ca3af; padding: 5mm; display: flex; gap: 4mm; page-break-inside: avoid; break-inside: avoid; min-height: 62mm; box-sizing: border-box; }
    .slip img { width: 32mm; height: 32mm; }
    .school { font-weight: bold; font-size: 13px; }
    .small { font-size: 11px; color: #374151; }
    .link { font-family: monospace; font-size: 9px; word-break: break-all; }
    @media print { .bar { display: none; } .sheet { padding: 0; } }
</style>
</head>
<body>
<div class="bar">
    <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    <span>{{ trans_choice('{0} No slips: every parent has signed in already.|{1} 1 slip.|[2,*] :count slips.', $slips->count(), ['count' => $slips->count()]) }}</span>
</div>
<div class="sheet">
@foreach($slips as $slip)
    <div class="slip" data-slip>
        <img src="{{ \App\Support\QrCode::pngDataUri($slip['link'], 3) }}" alt="">
        <div>
            <div class="school">{{ $school?->school_name ?? config('app.name') }}</div>
            <div class="small" style="margin-top:2mm">{{ __('Parent portal for :name', ['name' => $slip['guardian']->display_name]) }}</div>
            <div class="small">{{ __('Children: :names', ['names' => $slip['guardian']->students->map(fn ($s) => $s->full_name)->implode(', ')]) }}</div>
            <div class="small" style="margin-top:2mm">{{ __('Scan the code with your phone, or type the link. Choose your email and a password: you will sign in with them from then on. The link works until :date.', ['date' => $slip['guardian']->invite_expires_at?->format('d/m/Y')]) }}</div>
            <div class="link" style="margin-top:2mm">{{ $slip['link'] }}</div>
        </div>
    </div>
@endforeach
</div>
</body>
</html>
