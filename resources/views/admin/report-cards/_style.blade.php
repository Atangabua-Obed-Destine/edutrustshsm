{{--
    How every report card is drawn, on the paper the school prints on ($paper,
    from App\Support\ReportPaper::look()) and in the size, spacing and turn of
    its layout ($page). $many: how many lines its table has.

    The colour of the paper is shown on the screen only: printed, it would be
    ink over paper of the same colour. $pdfMode is the file schools download to
    print, made by DomPDF: tables only, no flex or grid, and bold is the only
    weight its font has.
--}}
@php
    $shade = fn (string $colour) => $paper['shaded'] ? "background: {$colour};" : '';
    $space = ['tight' => 0.55, 'normal' => 1, 'roomy' => 1.6][$page['space']];
    // A space between things. ($z, a size of writing, comes with the card.)
    $s = fn (float $px) => round($px * $space, 1).'px';
    // A child with few subjects has room to spare; one with many still gets a single sheet.
    $rowSpace = $card === 'competence' ? 3 : match (true) { $many <= 12 => $card === 'nursery' ? 4 : 5, $many <= 15 => 4, default => 3 };
    $sheet = $page['turn'] === 'landscape' ? ['297mm', '210mm'] : ['210mm', '297mm'];
@endphp
<style>
    @page { size: A4 {{ $page['turn'] }}; margin: 10mm; }
    {{-- Not "*": DomPDF would take the margin of the page itself away. --}}
    div, table, tr, td, th, p, h4, span, img { margin: 0; padding: 0; box-sizing: border-box; }
    body { margin: 0; font-family: {!! $pdfMode ? 'Helvetica, Arial, sans-serif' : "'Segoe UI', Tahoma, Arial, sans-serif" !!}; font-size: {{ $z(11) }}; color: {{ $paper['ink'] }}; line-height: 1.35; @unless($pdfMode) background: #e5e7eb; @endunless }
    @if($pdfMode)
    .page { width: 100%; }
    @else
    .page { position: relative; z-index: 0; width: {{ $sheet[0] }}; min-height: {{ $sheet[1] }}; margin: 0 auto; padding: 10mm; background: {{ $paper['sheet'] }}; }
    {{-- White in a logo is no ink: the paper shows through it. --}}
    .header img, .behind { mix-blend-mode: multiply; }
    .page * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    @media print {
        html, body, .page { background: none !important; }
        .page { margin: 0; padding: 0; width: 100%; min-height: auto; }
        .no-print { display: none !important; }
    }
    @endif
    .behind { position: absolute; top: 260px; left: 50%; margin-left: -150px; width: 300px; height: 300px; opacity: 0.09; z-index: -1; }

    table { border-collapse: collapse; }
    .line { margin-top: {{ $s(8) }}; }
    table.beside { width: 100%; table-layout: fixed; page-break-inside: avoid; }
    table.beside > tbody > tr > td { vertical-align: top; }
    td.gap { width: 1.5%; }
    .box { border: 1px solid {{ $paper['line'] }}; padding: {{ $s(6) }} 9px; }
    h4 { font-size: {{ $z(9) }}; text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 4px; padding-bottom: 3px; border-bottom: 1px solid {{ $paper['line'] }}; }
    .header { text-align: center; }
    .report-title { display: inline-block; font-size: {{ $z(14) }}; font-weight: bold; text-align: center; text-transform: uppercase; letter-spacing: 2px; padding: 4px 20px; {{ $shade('#e2e8f0') }} border: 1px solid {{ $paper['line'] }}; }
    .report-title .under { font-size: {{ $z(10) }}; font-weight: normal; letter-spacing: 0; text-transform: none; }

    .label { font-size: {{ $z(8) }}; text-transform: uppercase; letter-spacing: 0.4px; color: {{ $paper['soft'] }}; }
    .value { font-size: {{ $z(11) }}; font-weight: bold; }
    .soft { color: {{ $paper['soft'] }}; font-weight: normal; }
    .tiny { font-size: {{ $z(8) }}; }
    .words { white-space: pre-line; font-size: {{ $z(10) }}; }

    table.student { width: 100%; }
    table.student > tbody > tr > td { vertical-align: middle; }
    td.photo { width: 80px; text-align: center; }
    td.photo img, .place { width: 68px; height: 80px; margin: 0 auto; }
    .place { border: 1px dashed {{ $paper['line'] }}; padding-top: 30px; font-size: 9px; }
    table.info, table.answers { width: 100%; }
    table.info td { padding: 2px 9px 2px 0; vertical-align: top; }
    table.answers td { vertical-align: top; padding-right: 9px; }

    table.marks { width: 100%; table-layout: fixed; font-size: {{ $z(10) }}; }
    table.marks th, table.marks td { border: 1px solid {{ $paper['line'] }}; padding: {{ $s($rowSpace) }} 4px; text-align: center; word-wrap: break-word; }
    table.marks tr { page-break-inside: avoid; }
    table.marks th { font-size: {{ $z(8) }}; font-weight: bold; text-transform: uppercase; {!! $paper['shaded'] ? 'background: #1e293b; color: #ffffff;' : 'border-top: 2px solid '.$paper['ink'].'; border-bottom: 2px solid '.$paper['ink'].';' !!} }
    table.marks .left { text-align: left; }
    table.marks .name, table.marks .strong { font-weight: bold; }
    table.marks .by { font-size: {{ $z(8) }}; font-weight: normal; }
    table.marks > tbody > tr:nth-child(even) > td { {{ $shade('#f1f5f9') }} }
    table.marks tfoot td { border-top: 2px solid {{ $paper['ink'] }}; border-bottom: 2px solid {{ $paper['ink'] }}; font-weight: bold; font-size: {{ $z(11) }}; {{ $shade('#e2e8f0') }} }
    table.marks .small { font-size: {{ $z(8) }}; }
    table.marks .sign { height: {{ $z(26) }}; vertical-align: top; font-size: {{ $z(9) }}; }
    table.marks td.holds { padding: 0; }
    table.lines { width: 100%; table-layout: fixed; }
    table.marks table.lines td { border: none; border-top: 1px solid {{ $paper['line'] }}; background: none; font-size: {{ $z(9.5) }}; }
    table.marks table.lines tr.first td { border-top: none; }
    table.marks table.lines td.n { border-left: 1px solid {{ $paper['line'] }}; }
    table.areas { width: 100%; margin-top: -{{ $s(6) }}; }
    table.areas > tbody > tr > td { vertical-align: top; padding-top: {{ $s(6) }}; }
    table.areas .was { font-size: {{ $z(8) }}; font-weight: normal; }

    {{-- A failing mark is underlined too: red alone is lost on a black and white printer. --}}
    .fail { color: {{ $paper['fail'] }}; font-weight: bold; text-decoration: underline; }
    .pass { color: {{ $paper['pass'] }}; font-weight: bold; }
    .failed { color: {{ $paper['fail'] }}; font-weight: bold; }
    .acquired { color: {{ $paper['pass'] }}; font-weight: bold; }
    .developing { color: {{ $paper['progress'] }}; font-weight: bold; }
    .not_yet { color: {{ $paper['soft'] }}; font-weight: bold; }

    table.stats { width: 100%; font-size: {{ $z(10) }}; }
    table.stats td { padding: 1px 0; vertical-align: top; }
    table.stats td.n { text-align: right; font-weight: bold; }
    table.stats td.between { width: 12px; }
    .remark { font-size: {{ $z(10) }}; white-space: pre-line; }

    table.scale { width: 100%; table-layout: fixed; font-size: {{ $z(9) }}; }
    table.scale td { border: 1px solid {{ $paper['line'] }}; padding: {{ $s(3) }} 4px; text-align: center; }
    table.scale td div { font-size: {{ $z(8) }}; }
    table.scale td.is { border: 2px solid {{ $paper['ink'] }}; font-weight: bold; {{ $shade('#e2e8f0') }} }

    .decision { padding: {{ $s(6) }} 12px; text-align: center; font-size: {{ $z(12) }}; font-weight: bold; text-transform: uppercase; letter-spacing: 0.6px; border: 2px solid {{ $paper['line'] }}; }
    .decision.yes { color: {{ $paper['pass'] }}; border-color: {{ $paper['pass'] }}; {{ $shade('#dcfce7') }} }
    .decision.no { color: {{ $paper['fail'] }}; border: 3px double {{ $paper['fail'] }}; {{ $shade('#fee2e2') }} }

    table.signatures { width: 100%; }
    table.signatures td { text-align: center; padding: 0 14px; vertical-align: top; }
    .sig-line { border-top: 1px solid {{ $paper['ink'] }}; padding-top: 3px; font-size: {{ $z(9) }}; }

    .key { font-size: {{ $z(9) }}; }
    .key .item { margin-right: 14px; }
    .big { font-size: {{ $z(20) }}; font-weight: bold; line-height: 1; color: {{ $paper['pass'] }}; }
    .bar { height: 8px; margin: 4px 0 5px; font-size: 0; border: 1px solid {{ $paper['line'] }}; }
    .bar span { display: inline-block; height: 7px; }

    @unless($pdfMode)
    .print-bar { position: fixed; top: 0; left: 0; right: 0; background: #1e293b; color: white; padding: 10px 20px; display: flex; align-items: center; justify-content: space-between; gap: 16px; z-index: 9999; }
    .print-bar button { padding: 8px 20px; background: white; color: #1e293b; border: none; border-radius: 6px; font-weight: 700; font-size: 13px; cursor: pointer; }
    .print-bar .paper { display: flex; align-items: center; gap: 8px; font-size: 12px; }
    .print-bar .paper i { width: 22px; height: 16px; flex-shrink: 0; border: 1px solid #ffffff; background: {{ $paper['sheet'] }}; }
    @endunless
</style>
