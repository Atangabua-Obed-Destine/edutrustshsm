{{--
    How every report card is drawn, ordinary or nursery, on the paper the
    school prints on ($paper, from App\Support\ReportPaper::look()).

    The colour of the paper is shown on the screen only: printed, it would be
    ink over paper of the same colour. $pdfMode is the file schools download to
    print, made by DomPDF: tables only, no flex or grid, and bold is the only
    weight its font has.
--}}
@php
    $pdf = (bool) ($pdfMode ?? false);
    $shade = fn (string $colour) => $paper['shaded'] ? "background: {$colour};" : '';
@endphp
<style>
    @page { size: A4; margin: 10mm; }
    {{-- Not "*": DomPDF would take the margin of the page itself away. --}}
    div, table, tr, td, th, p, h4, span, img { margin: 0; padding: 0; box-sizing: border-box; }
    body { margin: 0; font-family: {!! $pdf ? 'Helvetica, Arial, sans-serif' : "'Segoe UI', Tahoma, Arial, sans-serif" !!}; font-size: 11px; color: {{ $paper['ink'] }}; line-height: 1.35; @unless($pdf) background: #e5e7eb; @endunless }
    @if($pdf)
    .page { width: 100%; }
    @else
    .page { width: 210mm; min-height: 297mm; margin: 0 auto; padding: 10mm; background: {{ $paper['sheet'] }}; }
    {{-- White in a logo is no ink: the paper shows through it. --}}
    .header img { mix-blend-mode: multiply; }
    .page * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    @media print {
        html, body, .page { background: none !important; }
        .page { margin: 0; padding: 0; width: 100%; min-height: auto; }
        .no-print { display: none !important; }
    }
    @endif

    table { border-collapse: collapse; }
    .header { text-align: center; }
    .report-title { display: inline-block; font-size: 14px; font-weight: bold; text-transform: uppercase; letter-spacing: 2px; padding: 4px 20px; {{ $shade('#e2e8f0') }} border: 1px solid {{ $paper['line'] }}; }

    .label { font-size: 8px; text-transform: uppercase; letter-spacing: 0.4px; color: {{ $paper['soft'] }}; }
    .value { font-size: 11px; font-weight: bold; }
    .soft { color: {{ $paper['soft'] }}; font-weight: normal; }

    table.info { width: 100%; margin: 9px 0; border: 1px solid {{ $paper['line'] }}; {{ $shade('#f8fafc') }} }
    table.info td { padding: 5px 9px; vertical-align: top; }

    table.marks { width: 100%; font-size: 10px; }
    table.marks th, table.marks td { border: 1px solid {{ $paper['line'] }}; padding: {{ $rowSpace ?? 3 }}px 5px; text-align: center; }
    table.marks th { font-size: 8px; font-weight: bold; text-transform: uppercase; {!! $paper['shaded'] ? 'background: #1e293b; color: #ffffff;' : 'border-top: 2px solid '.$paper['ink'].'; border-bottom: 2px solid '.$paper['ink'].';' !!} }
    table.marks .left { text-align: left; }
    table.marks tbody tr:nth-child(even) td { {{ $shade('#f1f5f9') }} }
    table.marks tfoot td { border-top: 2px solid {{ $paper['ink'] }}; border-bottom: 2px solid {{ $paper['ink'] }}; font-weight: bold; font-size: 11px; {{ $shade('#e2e8f0') }} }
    table.marks .small { font-size: 8px; }

    {{-- A failing mark is underlined too: red alone is lost on a black and white printer. --}}
    .fail { color: {{ $paper['fail'] }}; font-weight: bold; text-decoration: underline; }
    .pass { color: {{ $paper['pass'] }}; font-weight: bold; }
    .failed { color: {{ $paper['fail'] }}; font-weight: bold; }

    table.pair { width: 100%; margin-top: 8px; }
    table.pair > tbody > tr > td { vertical-align: top; }
    .box { border: 1px solid {{ $paper['line'] }}; padding: 6px 9px; }
    .box h4 { font-size: 9px; text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 4px; padding-bottom: 3px; border-bottom: 1px solid {{ $paper['line'] }}; }
    table.stats { width: 100%; font-size: 10px; }
    table.stats td { padding: 1px 0; }
    table.stats td.n { text-align: right; font-weight: bold; white-space: nowrap; }
    .remark { font-size: 10px; min-height: 30px; white-space: pre-line; }

    .decision { margin-top: 8px; padding: 6px 12px; text-align: center; font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.6px; border: 2px solid {{ $paper['line'] }}; }
    .decision.yes { color: {{ $paper['pass'] }}; border-color: {{ $paper['pass'] }}; {{ $shade('#dcfce7') }} }
    .decision.no { color: {{ $paper['fail'] }}; border: 3px double {{ $paper['fail'] }}; {{ $shade('#fee2e2') }} }

    table.signatures { width: 100%; margin-top: 14px; }
    table.signatures td { text-align: center; padding: 0 14px; }
    .sig-line { border-top: 1px solid {{ $paper['ink'] }}; margin-top: 30px; padding-top: 3px; font-size: 9px; }

    @unless($pdf)
    .print-bar { position: fixed; top: 0; left: 0; right: 0; background: #1e293b; color: white; padding: 10px 20px; display: flex; align-items: center; justify-content: space-between; gap: 16px; z-index: 9999; }
    .print-bar button { padding: 8px 20px; background: white; color: #1e293b; border: none; border-radius: 6px; font-weight: 700; font-size: 13px; cursor: pointer; }
    .print-bar .paper { display: flex; align-items: center; gap: 8px; font-size: 12px; }
    .print-bar .paper i { width: 22px; height: 16px; flex-shrink: 0; border: 1px solid #ffffff; background: {{ $paper['sheet'] }}; }
    @endunless
</style>
