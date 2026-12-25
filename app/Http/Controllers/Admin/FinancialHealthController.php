<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\Budget;
use App\Models\FiscalYear;
use App\Models\SchoolSetting;
use App\Services\Accounting\FinancialHealth;
use App\Services\BudgetReconciliationService;
use App\Support\SchoolCsv;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;

/**
 * Financial health and the budget sheet against the ledger. Both pages only
 * read; each can be taken away as CSV (?export=csv).
 */
class FinancialHealthController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'accounting-report';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('accounting-report.view', ['index']),
            static::can('accounting-report.view', ['budgetReconciliation']),
        ];
    }

    public function index(Request $request, FinancialHealth $health)
    {
        $data = $request->validate([
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'as_of' => ['nullable', 'date'],
            'cover' => ['nullable', 'integer', 'in:'.implode(',', FinancialHealth::COVER_WINDOWS)],
        ]);

        $year = ! empty($data['fiscal_year_id']) ? FiscalYear::find($data['fiscal_year_id']) : null;
        $summary = $health->summary($year, $data['as_of'] ?? null, (int) ($data['cover'] ?? FinancialHealth::COVER_WINDOWS[0]));

        if ($request->query('export') === 'csv') {
            return $this->healthCsv($summary);
        }

        return view('admin.accounting.health.index', $summary + [
            'years' => FiscalYear::orderByDesc('start_date')->get(),
            'currency' => SchoolSetting::current()->money_name ?? 'FCFA',
        ]);
    }

    public function budgetReconciliation(Request $request, BudgetReconciliationService $service)
    {
        $data = $request->validate([
            'budget_id' => ['nullable', 'integer', 'exists:budgets,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $sheets = Budget::where('is_institutional', true)->orderByDesc('start_date')->get();
        [$budget, $from, $to] = $this->period($sheets, $data);
        $result = $service->reconcile($from, $to);

        if ($request->query('export') === 'csv') {
            return $this->reconciliationCsv($result);
        }

        return view('admin.accounting.health.budget-reconciliation', $result + [
            'sheets' => $sheets,
            'budget' => $budget,
            'currency' => SchoolSetting::current()->money_name ?? 'FCFA',
        ]);
    }

    /**
     * The chosen sheet's period, or dates typed in; by default the sheet
     * covering today, the latest sheet, or the active fiscal year.
     *
     * @return array{0: ?Budget, 1: string, 2: string}
     */
    private function period($sheets, array $data): array
    {
        if (! empty($data['from']) && ! empty($data['to']) && empty($data['budget_id'])) {
            return [null, Carbon::parse($data['from'])->toDateString(), Carbon::parse($data['to'])->toDateString()];
        }

        $today = now()->toDateString();
        $budget = ! empty($data['budget_id'])
            ? $sheets->firstWhere('id', (int) $data['budget_id'])
            : ($sheets->first(fn ($b) => $b->start_date->toDateString() <= $today && $b->end_date->toDateString() >= $today) ?? $sheets->first());

        if ($budget) {
            return [$budget, $budget->start_date->toDateString(), $budget->end_date->toDateString()];
        }

        $year = FiscalYear::active() ?? FiscalYear::forDate($today);

        return [null, $year?->start_date?->toDateString() ?? now()->startOfYear()->toDateString(), $year?->end_date?->toDateString() ?? now()->endOfYear()->toDateString()];
    }

    private function healthCsv(array $s)
    {
        $rows = [[__('Financial health'), format_date($s['as_of'])], [], [__('Figure'), __('Value'), __('Signal'), __('Reason')]];
        foreach ($s['signals'] as $signal) {
            $rows[] = [$signal['label'], $signal['value'] === null ? '' : $signal['value'], $signal['tone'], $signal['reason']];
        }
        $rows[] = [];
        $rows[] = [__('Month'), __('Income'), __('Expenses'), __('Surplus or deficit'), __('Cash at month end')];
        foreach ($s['trend']['months'] as $m) {
            $rows[] = [$m['label'], $m['income'], $m['expenses'], $m['result'], $m['cash']];
        }
        $rows[] = [];
        $rows[] = ['', __('This year'), __('Last year'), __('Change')];
        foreach ($s['comparison']['rows'] as $r) {
            $rows[] = [$r['label'], $r['this'], $r['last'], $r['change']];
        }

        return $this->csv($rows, 'financial-health-'.$s['as_of'].'.csv');
    }

    private function reconciliationCsv(array $r)
    {
        $rows = [[__('Budget sheet against the ledger'), format_date($r['from']), format_date($r['to'])], []];
        foreach ($r['sections'] as $section) {
            $rows[] = [$section['section'] === 'income' ? __('Income (class 7)') : __('Expenditure (class 6)'), __('Records'), __('Amount')];
            $rows[] = [__('Sheet total'), '', $section['sheet']];
            $rows[] = [__('Ledger total'), '', $section['ledger']];
            $rows[] = [__('Difference'), '', $section['difference']];
            foreach ($section['explained'] as $item) {
                $rows[] = [$item['label'], $item['count'], $item['amount']];
            }
            $rows[] = [__('Unexplained'), '', $section['unexplained']];
            $rows[] = [];
        }

        return $this->csv($rows, 'budget-ledger-reconciliation-'.$r['from'].'-'.$r['to'].'.csv');
    }

    private function csv(array $rows, string $filename)
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            SchoolCsv::put($out, $row);
        }
        rewind($out);
        $content = stream_get_contents($out);
        fclose($out);

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
