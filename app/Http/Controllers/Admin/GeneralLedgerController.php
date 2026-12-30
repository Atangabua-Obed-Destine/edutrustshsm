<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\LedgerHealth;
use App\Support\SchoolCsv;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

/**
 * All reports are recomputed by summing POSTED journal lines — never the cached
 * chart_of_accounts.current_balance (guide gotcha #3).
 */
class GeneralLedgerController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'general-ledger';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('general-ledger.view', ['index', 'account', 'trialBalance', 'balanceSheet', 'incomeStatement', 'health']),
            static::can('general-ledger.export', ['export', 'financialReport', 'accountExport']),
        ];
    }

    public function index(Request $request)
    {
        // One page for the reports (review C1): whoever may open Reports goes there.
        if ($request->user()?->can('accounting-report.view')) {
            return redirect()->route('admin.accounting-reports.index', $request->only('choose'));
        }
        $accounts = ChartOfAccount::postable()->orderBy('account_code')->get();
        $fiscalYears = $this->fiscalYears();
        $currentYear = FiscalYear::forDate(now()->toDateString());

        return view('admin.accounting.reports.general-ledger', compact('accounts', 'fiscalYears', 'currentYear'));
    }

    /**
     * The full financial report of a fiscal year, in one PDF to print and
     * sign: summary and notes, income statement, balance sheet and cash flow
     * beside the year before, the detail behind them and the trial balance.
     */
    public function financialReport(Request $request, \App\Services\Accounting\FinancialReport $report)
    {
        $request->validate([
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'to' => ['nullable', 'date'],
        ]);

        $year = $request->filled('fiscal_year_id')
            ? FiscalYear::findOrFail($request->integer('fiscal_year_id'))
            : (FiscalYear::forDate(now()->toDateString()) ?? FiscalYear::orderByDesc('start_date')->first());
        if (! $year) {
            return redirect()->route('admin.accounting-reports.general-ledger')
                ->with('error', __('Create a fiscal year first: the report covers one.'));
        }

        $school = \App\Models\SchoolSetting::current();
        $data = $report->build($year, $request->input('to')) + [
            'school' => $school, 'currency' => $school?->money_name ?? 'FCFA',
        ];

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.accounting.reports.pdf.financial-report', $data)
            ->setPaper('a4', 'portrait')
            ->download('financial-report-'.\Illuminate\Support\Str::slug($year->name).'-'.$data['to'].'.pdf');
    }

    /** Single-account ledger: opening balance + running balance through the period. */
    public function account(Request $request)
    {
        // Reached by picking an account on the general ledger page. Typed
        // directly it used to be a bare 404, which says nothing about what
        // is missing.
        if (! $request->filled('account_id')) {
            // Said on the page, beside the account box, not as an error.
            return redirect()->route('admin.accounting-reports.general-ledger', ['choose' => 1]);
        }

        return view('admin.accounting.reports.account-ledger', $this->ledger($request));
    }

    /** One account's ledger as PDF or CSV: the same figures as its page. */
    public function accountExport(Request $request)
    {
        $request->validate(['account_id' => ['required', 'integer'], 'format' => ['required', 'in:pdf,csv']]);
        $data = $this->ledger($request);
        ['account' => $account, 'rows' => $rows, 'opening' => $opening, 'from' => $from, 'to' => $to] = $data;
        $fmt = fn (?string $d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
        $period = match (true) {
            $from && $to => __(':from to :to', ['from' => $fmt($from), 'to' => $fmt($to)]),
            (bool) $to => __('Up to :date', ['date' => $fmt($to)]),
            (bool) $from => __('From :date', ['date' => $fmt($from)]),
            default => __('All dates'),
        };
        $filename = 'ledger-'.$account->account_code.'-'.($to ?: now()->toDateString());

        if ($request->input('format') === 'pdf') {
            $school = \App\Models\SchoolSetting::current();

            return \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.accounting.reports.pdf.account-ledger', $data + [
                'period' => $period, 'school' => $school, 'currency' => $school?->money_name ?? 'FCFA',
            ])->setPaper('a4', 'portrait')->download($filename.'.pdf');
        }

        $n = fn ($v) => number_format((float) $v, 2, '.', '');

        return response()->streamDownload(function () use ($rows, $opening, $n, $account, $period) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // byte-order mark, so Excel reads the accents
            SchoolCsv::put($out, [$account->account_code.' '.$account->account_name, $period]);
            SchoolCsv::put($out, [__('Date'), __('Entry #'), __('Description'), __('Debit'), __('Credit'), __('Balance')]);
            SchoolCsv::put($out, ['', '', __('Opening Balance'), '', '', $n($opening)]);
            foreach ($rows as $r) {
                SchoolCsv::put($out, [$r->date->format('Y-m-d'), $r->entry_number, $r->description, $n($r->debit), $n($r->credit), $n($r->balance)]);
            }
            SchoolCsv::put($out, ['', '', __('Closing balance'), $n($rows->sum('debit')), $n($rows->sum('credit')), $n($rows->isEmpty() ? $opening : $rows->last()->balance)]);
            fclose($out);
        }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{account: ChartOfAccount, rows: \Illuminate\Support\Collection, opening: string, from: ?string, to: ?string} */
    private function ledger(Request $request): array
    {
        $account = ChartOfAccount::findOrFail($request->account_id);
        $from = $request->start_date;
        $to = $request->end_date;

        // Opening = signed sum of posted lines strictly before $from.
        $opening = '0';
        if ($from) {
            $opening = $this->signedSum($account, null, \Illuminate\Support\Carbon::parse($from)->subDay()->toDateString());
        }

        $lines = JournalEntryLine::with('journalEntry')
            ->where('account_id', $account->id)
            ->whereHas('journalEntry', function ($q) use ($from, $to) {
                $q->where('is_posted', true);
                if ($from) $q->whereDate('entry_date', '>=', $from);
                if ($to) $q->whereDate('entry_date', '<=', $to);
            })
            ->get()
            ->sortBy(fn ($l) => [$l->journalEntry->entry_date->toDateString(), $l->id])
            ->values();

        $running = $opening;
        $rows = $lines->map(function ($l) use (&$running, $account) {
            $delta = $account->normal_balance === 'debit'
                ? bcsub((string) $l->debit, (string) $l->credit, 2)
                : bcsub((string) $l->credit, (string) $l->debit, 2);
            $running = bcadd($running, $delta, 2);
            return (object) [
                'date' => $l->journalEntry->entry_date,
                'entry_number' => $l->journalEntry->entry_number,
                'description' => $l->description ?: $l->journalEntry->description,
                'debit' => $l->debit,
                'credit' => $l->credit,
                'balance' => $running,
            ];
        });

        return compact('account', 'rows', 'opening', 'from', 'to');
    }

    /**
     * Trial balance: per account, period debit/credit and the closing balance
     * in the column of the side it is on. Always balances.
     */
    public function trialBalance(Request $request, FinancialStatements $statements)
    {
        [$from, $to, $choice] = $this->period($request);

        return view('admin.accounting.reports.trial-balance', $statements->trialBalance($from, $to) + compact('from', 'to', 'choice') + ['fiscalYears' => $this->fiscalYears()]);
    }

    /**
     * The period a statement covers. A fiscal year chosen: that year. "All
     * years": everything up to the end date. Dates typed: those. Nothing
     * chosen: the fiscal year the end date (today) falls in, so a new year
     * does not open on last year's result.
     *
     * @return array{0: ?string, 1: string, 2: string} from, to, what was chosen
     */
    private function period(Request $request): array
    {
        $request->validate([
            'start_date' => ['nullable', 'date'],
            // An end before the start gave a silent, empty statement.
            'end_date' => ['nullable', 'date', Rule::when($request->input('fiscal_year_id') === 'dates' || ($request->filled('start_date') && ! $request->filled('fiscal_year_id')), ['after_or_equal:start_date'])],
            'fiscal_year_id' => ['nullable', 'string', 'max:20'],
        ], [
            'end_date.after_or_equal' => __('The end date is before the start date.'),
        ]);
        $choice = (string) $request->input('fiscal_year_id', '');
        $to = $request->input('end_date') ?: now()->toDateString();

        if (ctype_digit($choice) && ($year = FiscalYear::find((int) $choice))) {
            return [$year->start_date->toDateString(), $year->end_date->toDateString(), $choice];
        }
        if ($choice === 'all') {
            return [null, $to, 'all'];
        }
        if ($request->filled('start_date')) {
            return [$request->input('start_date'), $to, 'dates'];
        }

        $year = FiscalYear::forDate($to);

        return $year ? [$year->start_date->toDateString(), $to, (string) $year->id] : [null, $to, 'all'];
    }

    private function fiscalYears()
    {
        return FiscalYear::orderByDesc('start_date')->get(['id', 'name', 'start_date', 'end_date']);
    }

    /** Balance sheet: Assets vs Equity + Liabilities, from posted lines. */
    public function balanceSheet(Request $request, FinancialStatements $statements)
    {
        $to = $request->end_date ?? now()->toDateString();

        return view('admin.accounting.reports.balance-sheet', $statements->balanceSheet($to) + compact('to'));
    }

    /** Income statement (P&L) from posted journal lines: classes 7, 6 and 8 (HAO). */
    public function incomeStatement(Request $request, FinancialStatements $statements)
    {
        [$from, $to, $choice] = $this->period($request);

        return view('admin.accounting.reports.income-statement', $statements->incomeStatement($from, $to) + compact('from', 'to', 'choice') + ['fiscalYears' => $this->fiscalYears()]);
    }

    /** Integrity checks on the ledger (paxhitestbed LedgerHealth parity). Reads only. */
    public function health(LedgerHealth $health)
    {
        return view('admin.accounting.reports.ledger-health', ['checks' => $health->checks()]);
    }

    /**
     * PDF or CSV of the trial balance, balance sheet or income statement.
     * Same filters and the same FinancialStatements call as the screen, so a
     * file can never show different figures from the page it was taken from.
     */
    public function export(Request $request, FinancialStatements $statements, string $report)
    {
        $validated = $request->validate([
            'format' => ['required', 'in:pdf,csv'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
        ]);
        // The same period as the screen it was taken from.
        [$from, $to] = $report === 'balance-sheet' ? [null, $validated['end_date'] ?? null] : $this->period($request);
        $fmt = fn (?string $d) => \Illuminate\Support\Carbon::parse($d ?? now()->toDateString())->format('d/m/Y');

        [$title, $data, $period] = match ($report) {
            'trial-balance' => [__('Trial Balance'), $statements->trialBalance($from, $to),
                $from ? __(':from to :to', ['from' => $fmt($from), 'to' => $fmt($to)]) : __('As of :date', ['date' => $fmt($to)])],
            'balance-sheet' => [__('Balance Sheet'), $statements->balanceSheet($to ?? now()->toDateString()),
                __('As of :date', ['date' => $fmt($to)])],
            'income-statement' => [__('Income Statement'), $statements->incomeStatement($from, $to ?? now()->toDateString()),
                $from ? __(':from to :to', ['from' => $fmt($from), 'to' => $fmt($to)]) : __('Up to :date', ['date' => $fmt($to)])],
        };

        $school = \App\Models\SchoolSetting::current();
        $filename = $report.'-'.($to ?? now()->toDateString());

        if ($validated['format'] === 'pdf') {
            return \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.accounting.reports.pdf.statement', [
                'report' => $report, 'title' => $title, 'period' => $period, 'data' => $data,
                'school' => $school, 'currency' => $school?->money_name ?? 'FCFA',
            ])->setPaper('a4', 'portrait')->download($filename.'.pdf');
        }

        $rows = $this->csvRows($report, $data);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // byte-order mark, so Excel reads the accents
            foreach ($rows as $row) {
                SchoolCsv::put($out, $row);
            }
            fclose($out);
        }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<int, array<int, mixed>> */
    private function csvRows(string $report, array $data): array
    {
        $n = fn ($v) => number_format((float) $v, 2, '.', '');

        if ($report === 'trial-balance') {
            $rows = [[__('Class'), __('Code'), __('Account Name'), __('Opening Debit'), __('Opening Credit'), __('Period Debit'), __('Period Credit'), __('Closing Debit'), __('Closing Credit')]];
            foreach ($data['rows'] as $r) {
                $rows[] = [$r->class, $r->account->account_code, $r->account->account_name, $n($r->opening_debit), $n($r->opening_credit), $n($r->period_debit), $n($r->period_credit), $n($r->closing_debit), $n($r->closing_credit)];
            }
            $t = $data['totals'];
            $rows[] = ['', '', __('Total'), $n($t['opening_debit']), $n($t['opening_credit']), $n($t['debit']), $n($t['credit']), $n($t['closing_debit']), $n($t['closing_credit'])];

            return $rows;
        }

        $rows = [[__('Section'), __('Code'), __('Account Name'), __('Amount')]];
        $add = function (string $section, $list) use (&$rows, $n) {
            foreach ($list as $r) {
                $rows[] = [$section, $r->account->account_code, $r->account->account_name, $n($r->balance)];
            }
        };

        if ($report === 'balance-sheet') {
            foreach (['fixed_assets' => __('Fixed assets (class 2)'), 'stocks' => __('Stocks (class 3)'), 'receivables' => __('Receivables (class 4)'), 'cash' => __('Treasury - assets (class 5)')] as $k => $label) {
                $add($label, $data['sections'][$k]);
            }
            $rows[] = [__('Total Assets'), '', '', $n($data['totalAssets'])];
            $add(__('Equity (class 1)'), $data['sections']['equity']);
            $rows[] = [__('Equity (class 1)'), '', __('Earlier results not yet closed'), $n($data['earlierResult'])];
            $rows[] = [__('Equity (class 1)'), '', __('Result of this fiscal year'), $n($data['currentResult'])];
            foreach (['financial_debts' => __('Financial debts (16-19)'), 'payables' => __('Payables (class 4)'), 'bank_overdrafts' => __('Treasury - liabilities (overdrafts)')] as $k => $label) {
                $add($label, $data['sections'][$k]);
            }
            $rows[] = [__('Total Equity & Liabilities'), '', '', $n($data['totalEquity'] + $data['totalLiab'])];

            return $rows;
        }

        $add(__('Revenue'), $data['revenue']);
        $rows[] = [__('Total Revenue'), '', '', $n($data['totalRevenue'])];
        $add(__('Expenses'), $data['expense']);
        $rows[] = [__('Total Expenses'), '', '', $n($data['totalExpense'])];
        $add(__('Out of ordinary activities (HAO)'), $data['hao']);
        $rows[] = [__('HAO result'), '', '', $n($data['totalHao'])];
        $rows[] = [__('Net Result'), '', '', $n($data['netResult'])];

        return $rows;
    }

    // ── helpers ──
    private function signedSum(ChartOfAccount $a, ?string $from, ?string $to): string
    {
        return $a->postedBalance($from, $to);
    }
}
