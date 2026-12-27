{{-- What the WhatsApp pages of the office have in common. Written here because the
     built stylesheet holds only the classes other pages already use. --}}
<style>
.wo{max-width:1100px}
.wo>*+*{margin-top:20px}
.wo-card{background:#fff;border:1px solid #e5e7eb;border-radius:12px;box-shadow:0 1px 2px rgba(15,23,42,.05);padding:18px 20px}
.wo-h{font-size:16px;font-weight:600;color:#1f2937;margin:0 0 10px}
.wo-sub{font-size:14px;color:#4b5563;line-height:1.5}
.wo-small{font-size:13px;color:#6b7280;line-height:1.45}
.wo-note{border-radius:10px;padding:12px 16px;font-size:14px;line-height:1.5;background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a5f}
.wo-note.bad{background:#fef2f2;border-color:#fecaca;color:#991b1b}
.wo-note.warn{background:#fffbeb;border-color:#fde68a;color:#78450a}
.wo-note a{text-decoration:underline;font-weight:600}
.wo-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:40px;padding:8px 16px;border-radius:8px;border:1px solid #d1d5db;background:#fff;color:#374151;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none}
.wo-btn:hover{background:#f9fafb}
.wo-btn.main{background:#1e293b;border-color:#1e293b;color:#fff}
.wo-btn.main:hover{background:#334155}
.wo-btn.go{background:#0f7a41;border-color:#0f7a41;color:#fff}
.wo-btn.go:hover{background:#0c6335}
.wo-btn.bad{border-color:#fecaca;color:#b91c1c}
.wo-btn:disabled{opacity:.55;cursor:not-allowed}
.wo-pill{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600;background:#f3f4f6;color:#4b5563;white-space:nowrap}
.wo-pill.good{background:#dcfce7;color:#166534}
.wo-pill.bad{background:#fee2e2;color:#991b1b}
.wo-pill.warn{background:#fef3c7;color:#92400e}
.wo-pill.acc{background:#dbeafe;color:#1e40af}
.wo-in{min-height:40px;padding:8px 12px;border:1px solid #d1d5db;border-radius:8px;background:#fff;color:#1f2937;font-size:14px;max-width:100%}
select.wo-in{appearance:auto;-webkit-appearance:menulist}
textarea.wo-in{display:block;width:100%;min-height:64px}
.wo-row{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center}
.wo-sum{display:flex;flex-wrap:wrap;gap:6px 26px;font-size:14px;color:#4b5563}
.wo-sum b{font-size:20px;color:#111827;font-variant-numeric:tabular-nums}
.wo-tabs{display:flex;flex-wrap:wrap;gap:4px}
.wo-tabs a{padding:8px 14px;border-radius:8px;font-size:14px;font-weight:500;color:#4b5563;text-decoration:none}
.wo-tabs a:hover{background:#f3f4f6}
.wo-tabs a[aria-current]{background:#1e293b;color:#fff}
.wo-table{width:100%;font-size:14px;border-collapse:collapse}
.wo-table th{padding:10px 14px;text-align:left;font-size:12px;font-weight:600;color:#6b7280;background:#f9fafb;border-bottom:1px solid #e5e7eb;white-space:nowrap}
.wo-table td{padding:11px 14px;vertical-align:top;border-bottom:1px solid #f1f3f5;color:#374151}
.wo-table tr:last-child td{border-bottom:0}
.wo-table small{display:block;color:#6b7280;font-size:12.5px;margin-top:2px}
.wo-wrap{overflow-x:auto}
.wo-say{white-space:pre-line;overflow-wrap:anywhere;color:#374151}
.wo-bubble{white-space:pre-line;background:#e9f7ee;border-radius:10px;padding:12px 14px;margin-top:8px;font-size:14px;color:#1f2937;max-width:64ch}
.wo details>summary{cursor:pointer;color:#0f766e;font-weight:600;font-size:14px}
.wo-check{display:flex;gap:10px;align-items:flex-start;font-size:14px;color:#374151;cursor:pointer}
.wo-check input,.wo-tick{width:18px;height:18px;flex:none;margin-top:1px;cursor:pointer}
.wo-kind{display:grid;grid-template-columns:minmax(0,1fr) 220px;gap:6px 18px;padding:14px 0;border-top:1px solid #f1f3f5}
.wo-kind details{grid-column:1/-1}
.wo-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(290px,1fr));gap:18px 24px}
.wo-lab{display:block;font-size:14px;font-weight:600;color:#374151;margin-bottom:5px}
.wo-err{display:block;color:#b91c1c;font-size:13px;margin-top:4px}
.wo-steps{list-style:decimal;margin:12px 0 0;padding-left:22px;font-size:14px;line-height:1.55;color:#374151}
.wo-steps li+li{margin-top:10px}
.wo-copy{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:8px}
.wo-copy code{background:#f3f4f6;border-radius:6px;padding:7px 10px;font-size:13px;overflow-wrap:anywhere}
.wo-state{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px 20px;margin:0 0 14px}
.wo-state dt{font-size:12.5px;color:#6b7280}
.wo-state dd{margin:0;font-size:14.5px;font-weight:600;color:#1f2937}
.wo-reply{padding:14px 0;border-top:1px solid #f1f3f5}
.wo-reply:first-child{border-top:0}
.wo-reply blockquote{margin:6px 0 10px;padding:8px 12px;border-left:3px solid #a9dcbf;background:#f6fbf8;white-space:pre-line;overflow-wrap:anywhere;color:#1f2937}
.wo :focus-visible{outline:3px solid #7db7ff;outline-offset:1px}
@media (max-width:640px){
    .wo-kind{grid-template-columns:1fr}
    .wo-in{font-size:16px}
    .wo-table.fold thead{display:none}
    .wo-table.fold tr{display:block;padding:10px 0;border-bottom:1px solid #e5e7eb}
    .wo-table.fold td{display:block;border:0;padding:4px 14px}
}
</style>
