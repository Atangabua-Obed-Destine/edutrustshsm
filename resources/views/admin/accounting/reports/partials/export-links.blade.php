{{-- PDF / CSV of the statement on screen, with the same filters. --}}
@can('general-ledger.export')
<div class="flex gap-2">
    <a href="{{ route('admin.accounting-reports.statement-export', ['report' => $report] + request()->only(['start_date', 'end_date', 'fiscal_year_id']) + ['format' => 'pdf']) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg text-sm">PDF</a>
    <a href="{{ route('admin.accounting-reports.statement-export', ['report' => $report] + request()->only(['start_date', 'end_date', 'fiscal_year_id']) + ['format' => 'csv']) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg text-sm">CSV</a>
</div>
@endcan
