<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class JournalEntryController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'journal-entry';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('journal-entry.post', ['post']),
            static::can('journal-entry.unpost', ['unpost']),
            // No right of its own: whoever may write an entry may correct a draft.
            static::can('journal-entry.create', ['edit', 'update']),
        ];
    }

    public function index(Request $request)
    {
        $query = JournalEntry::with('fiscalYear')
            ->when($request->fiscal_year_id, fn ($q, $v) => $q->where('fiscal_year_id', $v))
            ->when($request->journal_type, fn ($q, $v) => $q->where('journal_type', $v))
            ->when($request->status === 'posted', fn ($q) => $q->where('is_posted', true))
            ->when($request->status === 'draft', fn ($q) => $q->where('is_posted', false))
            ->when($request->start_date, fn ($q, $v) => $q->whereDate('entry_date', '>=', $v))
            ->when($request->end_date, fn ($q, $v) => $q->whereDate('entry_date', '<=', $v));

        $fiscalYears = FiscalYear::orderByDesc('start_date')->get();

        $list = new \App\Support\Listing($request, 'journal-entries', __('Journal Entries'), [
            'entry_number' => ['label' => __('Entry #'), 'sort' => 'journal_entries.entry_number', 'value' => fn ($e) => $e->entry_number],
            'date' => ['label' => __('Date'), 'sort' => 'journal_entries.entry_date', 'value' => fn ($e) => $e->entry_date],
            'type' => ['label' => __('Type'), 'sort' => 'journal_entries.journal_type', 'value' => fn ($e) => __(ucfirst((string) $e->journal_type))],
            'description' => ['label' => __('Description'), 'sort' => 'journal_entries.description', 'value' => fn ($e) => $e->description],
            'total_debit' => ['label' => __('Total Debit'), 'sort' => 'journal_entries.total_debit', 'money' => true, 'value' => fn ($e) => $e->total_debit],
            'total_credit' => ['label' => __('Total Credit'), 'sort' => 'journal_entries.total_credit', 'money' => true, 'value' => fn ($e) => $e->total_credit],
            'status' => ['label' => __('Status'), 'sort' => 'journal_entries.is_posted', 'value' => fn ($e) => $e->is_posted ? __('Posted') : __('Draft')],
        ], default: 'date', defaultDir: 'desc');

        $list->filters([
            __('Fiscal Year') => $request->fiscal_year_id ? $fiscalYears->firstWhere('id', (int) $request->fiscal_year_id)?->name : null,
            __('Type') => $request->journal_type ? __(ucfirst((string) $request->journal_type)) : null,
            __('Status') => match ($request->status) { 'posted' => __('Posted'), 'draft' => __('Draft'), default => null },
            __('Start Date') => $request->start_date,
            __('End Date') => $request->end_date,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $entries = $list->paginate($query);

        return view('admin.accounting.journal.index', compact('entries', 'fiscalYears', 'list'));
    }

    public function create(Request $request)
    {
        // Duplicate: a new draft from an entry's lines.
        $copy = $request->filled('copy') ? JournalEntry::with('lines')->find((int) $request->input('copy')) : null;

        return view('admin.accounting.journal.create', $this->formData() + ['entry' => null, 'copy' => $copy]);
    }

    public function store(Request $request)
    {
        $checked = $this->checked($request);
        if (! is_array($checked)) {
            return $checked;
        }
        [$validated, $fy, $period, $totalDebit, $totalCredit] = $checked;

        $entry = DB::transaction(function () use ($validated, $fy, $period, $totalDebit, $totalCredit) {
            $entry = JournalEntry::create([
                'entry_number' => JournalEntry::generateEntryNumber($validated['entry_date']),
                'entry_date' => $validated['entry_date'],
                'fiscal_year_id' => $fy?->id,
                'accounting_period_id' => $period?->id,
                'journal_type' => $validated['journal_type'],
                'description' => $validated['description'] ?? null,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'created_by' => auth()->id(),
            ]);
            $this->writeLines($entry, $validated['lines']);

            return $entry;
        });

        return $this->postIfAsked($request, $entry) ?? redirect()->route('admin.journal-entries.show', $entry)->with('success', __('Journal entry created.'));
    }

    /**
     * "Save and post": the entry is saved, then posted at once, for whoever
     * may post. It went through the review dialog like Post does
     * (config/review.php, only when post_now is sent). If the posting is
     * refused, the draft stays, with the reason.
     */
    private function postIfAsked(Request $request, JournalEntry $entry): ?\Illuminate\Http\RedirectResponse
    {
        // Exactly '1', as the review gate checks it (config/review.php):
        // "true", "on" or "yes" must not post without the review.
        $asked = $request->input('post_now');
        if (! is_scalar($asked) || (string) $asked !== '1') {
            return null;
        }
        $show = redirect()->route('admin.journal-entries.show', $entry);
        if (! $request->user()?->can('journal-entry.post')) {
            return $show->with('error', __('Saved as a draft. You may not post entries: someone who may will post it.'));
        }
        try {
            $entry->fresh()->post(auth()->id());
        } catch (RuntimeException $e) {
            // The draft was saved: drop a leading "Nothing was saved:" from the reason.
            $why = preg_replace('/^(Nothing was saved|Rien n\'a été enregistré)\s*:\s*/u', '', \App\Support\Refusal::says($e));
            $why = mb_strtoupper(mb_substr($why, 0, 1)).mb_substr($why, 1);

            return $show->with('error', __('Saved as a draft. It could not be posted: :why', ['why' => $why]));
        }
        AuditLog::log('posted', JournalEntry::class, $entry->id, null, null);

        return $show->with('success', __('Journal entry saved and posted.'));
    }

    /** A draft can be corrected; a posted entry is un-posted first, or reversed. */
    public function edit(JournalEntry $journal_entry)
    {
        if ($refusal = $this->notEditable($journal_entry)) {
            return redirect()->route('admin.journal-entries.show', $journal_entry)->with('error', $refusal);
        }

        return view('admin.accounting.journal.create', $this->formData() + ['entry' => $journal_entry->load('lines'), 'copy' => null]);
    }

    public function update(Request $request, JournalEntry $journal_entry)
    {
        if ($refusal = $this->notEditable($journal_entry)) {
            return redirect()->route('admin.journal-entries.show', $journal_entry)->with('error', $refusal);
        }
        $checked = $this->checked($request);
        if (! is_array($checked)) {
            return $checked;
        }
        [$validated, $fy, $period, $totalDebit, $totalCredit] = $checked;

        DB::transaction(function () use ($journal_entry, $validated, $fy, $period, $totalDebit, $totalCredit) {
            $entry = JournalEntry::whereKey($journal_entry->id)->lockForUpdate()->firstOrFail();
            if ($entry->is_posted) {
                throw new RuntimeException(__('This entry has been posted meanwhile. Un-post it first.'));
            }
            $old = $entry->load('lines')->toArray();
            // A plain date: toArray() gives it as a UTC time, a day early here.
            $oldDate = $entry->entry_date?->toDateString();
            $sameYear = $entry->entry_date->year === \Illuminate\Support\Carbon::parse($validated['entry_date'])->year;
            $entry->update([
                // The number carries the year of the date.
                'entry_number' => $sameYear ? $entry->entry_number : JournalEntry::generateEntryNumber($validated['entry_date']),
                'entry_date' => $validated['entry_date'],
                'fiscal_year_id' => $fy?->id,
                'accounting_period_id' => $period?->id,
                'journal_type' => $validated['journal_type'],
                'description' => $validated['description'] ?? null,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
            ]);
            $entry->lines()->delete();
            $this->writeLines($entry, $validated['lines']);
            // Every line before and after: an account or an amount changed
            // with the total unchanged is still on the trail.
            $codes = \App\Models\ChartOfAccount::withTrashed()
                ->whereIn('id', collect($old['lines'] ?? [])->pluck('account_id')->merge(collect($validated['lines'])->pluck('account_id')))
                ->pluck('account_code', 'id');
            $said = fn (array $lines) => collect($lines)->values()->map(fn ($l) => [
                'account' => $codes[$l['account_id']] ?? $l['account_id'],
                'debit' => round((float) ($l['debit'] ?? 0), 2),
                'credit' => round((float) ($l['credit'] ?? 0), 2),
            ])->all();
            AuditLog::log('draft_edited', JournalEntry::class, $entry->id,
                ['entry_date' => $oldDate, 'journal_type' => $old['journal_type'] ?? null, 'description' => $old['description'] ?? null, 'lines' => $said($old['lines'] ?? [])],
                ['entry_date' => $validated['entry_date'], 'journal_type' => $validated['journal_type'], 'description' => $validated['description'] ?? null, 'lines' => $said($validated['lines'])]);
        });

        return $this->postIfAsked($request, $journal_entry) ?? redirect()->route('admin.journal-entries.show', $journal_entry)->with('success', __('Draft entry saved.'));
    }

    private function notEditable(JournalEntry $entry): ?string
    {
        if ($entry->is_posted) {
            return __('A posted entry cannot be edited. Un-post it first, or reverse it.');
        }
        if ($entry->is_system_generated) {
            return __('This entry was made by the system from its record. Correct the record instead.');
        }

        return null;
    }

    /** What the entry form needs: the accounts, and which belong to a cash box or bank. */
    private function formData(): array
    {
        return [
            'accounts' => ChartOfAccount::postable()->orderBy('account_code')->get(),
            // Money in or out of these is recorded on their own screens; an
            // entry typed here does not reach their account book.
            'boxes' => \App\Models\PaymentAccount::whereNotNull('chart_of_account_id')->get(['title', 'chart_of_account_id'])
                ->groupBy('chart_of_account_id')->map(fn ($g) => $g->pluck('title')->join(', ')),
        ];
    }

    /**
     * The form, checked: balanced, every line one side only, in an open year.
     *
     * @return array{0: array, 1: ?FiscalYear, 2: ?AccountingPeriod, 3: float, 4: float}|\Illuminate\Http\RedirectResponse
     */
    private function checked(Request $request)
    {
        $validated = $request->validate([
            'entry_date' => ['required', 'date'],
            // Never "closing": that entry is posted by closing the year. One
            // typed by hand fell out of the income statement but stayed on
            // the balance sheet, and reopening the year could take it.
            'journal_type' => ['required', 'in:general,sales,purchase,cash,bank,adjustment,opening'],
            'description' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2'],
            // Only detail accounts take postings. A heading (10, 41, 52...)
            // is a total of its children; money posted on it disappears from
            // every report that reads the detail accounts.
            'lines.*.account_id' => ['required', ChartOfAccount::postableRule()],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            // Without its rule, what was typed beside a line was thrown away.
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ], [
            'journal_type.in' => __('A closing entry is posted by closing the fiscal year, not typed. Choose another type.'),
        ]);

        // Each line must be debit XOR credit; debits must equal credits.
        $totalDebit = 0;
        $totalCredit = 0;
        foreach ($validated['lines'] as $line) {
            $d = (float) ($line['debit'] ?? 0);
            $c = (float) ($line['credit'] ?? 0);
            if (($d > 0 && $c > 0) || ($d == 0 && $c == 0)) {
                return back()->withInput()->with('error', __('Each line must have either a debit or a credit, not both or neither.'));
            }
            $totalDebit += $d;
            $totalCredit += $c;
        }
        if (abs($totalDebit - $totalCredit) > 0.01) {
            return back()->withInput()->with('error', __('Entry is not balanced: debits (:d) must equal credits (:c).', ['d' => number_format($totalDebit, 2), 'c' => number_format($totalCredit, 2)]));
        }

        // Filed in the year its date falls in, not whichever year is active.
        $fy = FiscalYear::forDate($validated['entry_date']);
        if (! $fy && FiscalYear::exists()) {
            return back()->withInput()->with('error', __('No fiscal year covers :date. Create that year first, or check the date.', ['date' => \Illuminate\Support\Carbon::parse($validated['entry_date'])->format('d/m/Y')]));
        }
        if ($fy?->is_closed) {
            return back()->withInput()->with('error', __('The fiscal year :year is closed. Entries can no longer be added to it.', ['year' => $fy->name]));
        }

        return [$validated, $fy, AccountingPeriod::forDate($validated['entry_date']), $totalDebit, $totalCredit];
    }

    private function writeLines(JournalEntry $entry, array $lines): void
    {
        $n = 1;
        foreach ($lines as $line) {
            $entry->lines()->create([
                'account_id' => $line['account_id'],
                'line_number' => $n++,
                'debit' => $line['debit'] ?? 0,
                'credit' => $line['credit'] ?? 0,
                'description' => $line['description'] ?? null,
            ]);
        }
    }

    public function show(JournalEntry $journal_entry)
    {
        $journal_entry->load(['lines.account', 'fiscalYear', 'accountingPeriod', 'postedBy', 'createdBy']);
        return view('admin.accounting.journal.show', ['entry' => $journal_entry]);
    }

    public function post(JournalEntry $journal_entry)
    {
        try {
            $journal_entry->post(auth()->id());
            AuditLog::log('posted', JournalEntry::class, $journal_entry->id, null, null);
            return back()->with('success', __('Journal entry posted.'));
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }
    }

    public function unpost(JournalEntry $journal_entry)
    {
        try {
            $journal_entry->unpost();
            AuditLog::log('unposted', JournalEntry::class, $journal_entry->id, null, null);
            return back()->with('success', __('Journal entry un-posted.'));
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }
    }

    public function destroy(JournalEntry $journal_entry)
    {
        if ($journal_entry->is_posted) {
            return back()->with('error', __('Posted entries cannot be deleted. Un-post it first.'));
        }
        if ($journal_entry->is_system_generated) {
            return back()->with('error', __('System-generated entries cannot be deleted.'));
        }

        $old = $journal_entry->toArray();
        $journal_entry->delete();

        return redirect()->route('admin.journal-entries.index')->with('success', __('Journal entry deleted.'));
    }
}
