{{-- The arranging screen's look, shared by report cards and transcripts. --}}
<style>
    .cl-grid { display: grid; grid-template-columns: minmax(340px, 440px) minmax(0, 1fr); gap: 20px; align-items: start; }
    @media (max-width: 1000px) { .cl-grid { grid-template-columns: minmax(0, 1fr); } }
    .cl-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 16px; margin-bottom: 14px; }
    .cl-card h3 { font-size: 13px; font-weight: 600; color: #374151; margin-bottom: 8px; }
    .cl-part { border: 1px solid #e5e7eb; border-radius: 8px; background: #fff; margin-top: 6px; }
    .cl-part.beside { margin-left: 22px; }
    .cl-part.open { border-color: #1e293b; box-shadow: 0 0 0 1px #1e293b; }
    .cl-part.over, .cl-item.over { border-top: 3px solid #2563eb; }
    .cl-part.drag, .cl-item.drag { opacity: .4; }
    .cl-row { display: flex; align-items: center; gap: 6px; padding: 7px 8px; }
    .cl-grip { cursor: grab; color: #9ca3af; font-size: 15px; line-height: 1; padding: 4px 2px; user-select: none; }
    .cl-name { flex: 1; min-width: 0; text-align: left; font-size: 13px; color: #111827; background: none; border: 0; cursor: pointer; padding: 3px 0; }
    .cl-name small { display: block; color: #6b7280; font-size: 11px; }
    .cl-btn { width: 28px; height: 28px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; color: #374151; font-size: 13px; line-height: 1; cursor: pointer; flex-shrink: 0; }
    .cl-btn:hover { background: #f3f4f6; }
    .cl-btn:disabled { opacity: .3; cursor: default; }
    .cl-part select, .cl-item select, .cl-pick select, .cl-part input[type=text], .cl-part textarea { border: 1px solid #d1d5db; border-radius: 6px; font-size: 12px; padding: 4px 6px; background: #fff; }
    .cl-panel { border-top: 1px solid #e5e7eb; padding: 10px; background: #f9fafb; border-radius: 0 0 8px 8px; font-size: 12px; color: #374151; }
    .cl-panel > * + * { margin-top: 9px; }
    .cl-panel label { display: flex; align-items: center; gap: 7px; }
    .cl-pick { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 12px; color: #374151; }
    .cl-pick + .cl-pick { margin-top: 8px; }
    .cl-pick select { max-width: 60%; }
    .cl-item { display: flex; align-items: center; gap: 6px; background: #fff; border: 1px solid #e5e7eb; border-radius: 6px; padding: 4px 6px; margin-top: 4px; }
    .cl-item.off { background: none; border-style: dashed; }
    .cl-item input[type=text] { flex: 1; min-width: 0; }
    .cl-item .cl-what { flex: 1; min-width: 0; }
    .cl-item .cl-btn { width: 24px; height: 24px; }
    .cl-view { position: sticky; top: 12px; }
    .cl-sheet { background: #e5e7eb; border: 1px solid #d1d5db; border-radius: 12px; overflow: auto; max-height: calc(100vh - 170px); min-height: 420px; padding: 12px; }
    .cl-sheet iframe { border: 0; background: #fff; transform-origin: 0 0; display: block; }
    .cl-sheet.busy iframe { opacity: .45; transition: opacity .3s .3s; }
    #cl-undo:disabled { opacity: .4; }
    .cl-foot { position: sticky; bottom: 0; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 12px 16px; display: flex; flex-wrap: wrap; gap: 10px; align-items: center; z-index: 5; }
</style>
