<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Concerns\RequiresReview;
use App\Http\Controllers\Controller;
use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Services\Accounting\PeriodControls;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use RuntimeException;

/**
 * The months of a fiscal year, closed and reopened through the review dialog,
 * and the reversal of a manual journal entry on a chosen date.
 */
class AccountingPeriodController extends Controller implements HasMiddleware
{
    use AuthorizesModule;
    use RequiresReview;

    protected static string $access = 'fiscal-year';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('fiscal-year.view', ['index']),
            static::can('fiscal-year.close', ['previewClose', 'close', 'previewReopen', 'reopen']),
            static::can('journal-entry.reverse', ['previewReverse', 'reverse']),
        ];
    }

    public function __construct(private PeriodControls $controls)
    {
    }

    public function index(FiscalYear $fiscalYear)
    {
        $periods = AccountingPeriod::with('closedBy')
            ->where('fiscal_year_id', $fiscalYear->id)
            ->orderBy('start_date')
            ->get();

        // The next month to close and the last one to reopen: the only two
        // actions the ordering rules allow, so the only two buttons shown.
        $nextToClose = $periods->firstWhere('is_closed', false);
        $lastClosed = $periods->where('is_closed', true)->last();

        return view('admin.accounting.fiscal-years.months', compact('fiscalYear', 'periods', 'nextToClose', 'lastClosed'));
    }

    public function previewClose(AccountingPeriod $period)
    {
        return $this->previewResponse($this->controls->previewClose($period, auth()->id()));
    }

    public function close(Request $request, AccountingPeriod $period)
    {
        $this->requireReview($request);
        $data = $request->validate(['note' => 'nullable|string|max:1000']);

        try {
            $this->controls->closeMonth($period, auth()->id(), $data['note'] ?? null);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __(':month is closed.', ['month' => $period->label]));
    }

    public function previewReopen(AccountingPeriod $period)
    {
        return $this->previewResponse($this->controls->previewReopen($period, auth()->id()));
    }

    public function reopen(Request $request, AccountingPeriod $period)
    {
        $this->requireReview($request);
        $data = $request->validate(['reason' => 'required|string|max:1000']);

        try {
            $this->controls->reopenMonth($period, auth()->id(), $data['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __(':month is open again.', ['month' => $period->label]));
    }

    public function previewReverse(Request $request, JournalEntry $journal_entry)
    {
        $data = $request->validate(['date' => 'required|date']);

        return $this->previewResponse($this->controls->previewReverse($journal_entry, $data['date'], auth()->id()));
    }

    public function reverse(Request $request, JournalEntry $journal_entry)
    {
        $this->requireReview($request);
        $data = $request->validate(['date' => 'required|date', 'reason' => 'nullable|string|max:200']);

        try {
            $reversal = $this->controls->reverseEntry($journal_entry, $data['date'], auth()->id(), $data['reason'] ?? null);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.journal-entries.show', $reversal)
            ->with('success', __('Reversed by :number.', ['number' => $reversal->entry_number]));
    }
}
