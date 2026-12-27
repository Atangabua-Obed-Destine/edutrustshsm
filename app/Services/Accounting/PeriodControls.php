<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Month-end controls an accountant needs every month (paxhitestbed parity,
 * 2026-11-24):
 *
 *   closeMonth / reopenMonth   lock a month once its books are checked. Months
 *                              close in order and reopen newest first, and a
 *                              reopen needs a reason, kept on the month.
 *   reverseEntry               undo a posted manual entry with its mirror on a
 *                              chosen date: an accrual reversed on the first of
 *                              the next month, a mistake corrected.
 *
 * Once a month is closed, nothing posts into it: a receipt or expense recorded
 * later with a date in it is filed on the day it is recorded
 * (JournalEntry::fileDate). A person's own journal entry is refused instead.
 *
 * Each action has a preview that runs it for real and rolls it back.
 */
class PeriodControls
{
    use Concerns\PostsJournalEntries;
    use Concerns\Previews;

    public function closeMonth(AccountingPeriod $period, ?int $userId, ?string $note = null): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $userId, $note) {
            $period = AccountingPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
            $year = FiscalYear::find($period->fiscal_year_id);

            if ($period->is_closed) {
                throw new RuntimeException(__(':month is already closed.', ['month' => $period->label]));
            }
            if ($year && $year->is_closed) {
                throw new RuntimeException(__('The fiscal year is closed.'));
            }
            // A month still running cannot be closed: every receipt taken
            // until it ends would have nowhere to go (paxhitestbed round 4, U10).
            if (\Illuminate\Support\Carbon::parse($period->end_date)->toDateString() >= now()->toDateString()) {
                throw new RuntimeException(__(':month is still running until :date. It can be closed from :next.', [
                    'month' => $period->label,
                    'date' => format_date($period->end_date),
                    'next' => format_date(\Illuminate\Support\Carbon::parse($period->end_date)->addDay()),
                ]));
            }

            $earlierOpen = AccountingPeriod::where('fiscal_year_id', $period->fiscal_year_id)
                ->whereDate('start_date', '<', $period->start_date)
                ->where('is_closed', false)
                ->orderBy('start_date')
                ->pluck('name');
            if ($earlierOpen->isNotEmpty()) {
                throw new RuntimeException(__('Months close in order. Close :months first.', ['months' => $earlierOpen->implode(', ')]));
            }

            $drafts = $this->entriesIn($period)->draft()->count();
            if ($drafts > 0) {
                throw new RuntimeException(trans_choice('{1} One journal entry in this month is not posted. Post or delete it first.|[2,*] :count journal entries in this month are not posted. Post or delete them first.', $drafts, ['count' => $drafts]));
            }

            $old = ['is_closed' => false];
            $period->forceFill([
                'is_closed' => true,
                'closed_by' => $userId,
                'closed_at' => now(),
                'closing_note' => $this->appendNote($period->closing_note, __('Closed :when by :who', [
                    'when' => now()->format('d/m/Y H:i'), 'who' => $this->userName($userId),
                ]).($note ? ': '.trim($note) : '')),
            ])->save();

            AuditLog::log('period_closed', AccountingPeriod::class, $period->id, $old, ['is_closed' => true, 'note' => $note]);

            return $period;
        });
    }

    public function reopenMonth(AccountingPeriod $period, ?int $userId, string $reason): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $userId, $reason) {
            $period = AccountingPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
            $year = FiscalYear::find($period->fiscal_year_id);

            if (! $period->is_closed) {
                throw new RuntimeException(__(':month is not closed.', ['month' => $period->label]));
            }
            if ($year && $year->is_closed) {
                throw new RuntimeException(__('The fiscal year is closed. Reopen the year first.'));
            }
            if (trim($reason) === '') {
                throw new RuntimeException(__('Give a reason for reopening the month.'));
            }

            $laterClosed = AccountingPeriod::where('fiscal_year_id', $period->fiscal_year_id)
                ->whereDate('start_date', '>', $period->start_date)
                ->where('is_closed', true)
                ->orderBy('start_date')
                ->pluck('name');
            if ($laterClosed->isNotEmpty()) {
                throw new RuntimeException(__('Reopen the later months first: :months.', ['months' => $laterClosed->implode(', ')]));
            }

            $period->forceFill([
                'is_closed' => false,
                'closed_by' => null,
                'closed_at' => null,
                'closing_note' => $this->appendNote($period->closing_note, __('Reopened :when by :who: :reason', [
                    'when' => now()->format('d/m/Y H:i'), 'who' => $this->userName($userId), 'reason' => trim($reason),
                ])),
            ])->save();

            AuditLog::log('period_reopened', AccountingPeriod::class, $period->id, ['is_closed' => true], ['is_closed' => false, 'reason' => trim($reason)]);

            return $period;
        });
    }

    /**
     * Post the mirror image of a manual entry on $date.
     *
     * Only an entry a person typed: one the system wrote for a receipt, an
     * expense or a payslip is corrected through that record, so the record
     * and the books stay together.
     */
    public function reverseEntry(JournalEntry $entry, string $date, ?int $userId, ?string $reason = null): JournalEntry
    {
        return DB::transaction(function () use ($entry, $date, $userId, $reason) {
            $entry = JournalEntry::with('lines')->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if (! $entry->is_posted) {
                throw new RuntimeException(__('Only a posted entry can be reversed. An unposted one can be deleted.'));
            }
            if ($entry->is_reversed) {
                throw new RuntimeException(__('This entry has already been reversed.'));
            }
            if ($entry->reversed_entry_id) {
                throw new RuntimeException(__('This entry is itself a reversal. Post a new entry instead.'));
            }
            if ($entry->is_system_generated) {
                throw new RuntimeException(__('This entry was written by the system for a receipt, expense, payroll or other record. Correct it through that record.'));
            }
            if ($why = \App\Services\DepreciationService::entryLockedRefusal($entry)) {
                throw new RuntimeException($why);
            }

            $date = Carbon::parse($date)->toDateString();
            if ($date < $entry->entry_date->toDateString()) {
                throw new RuntimeException(__('A reversal cannot be dated before the entry it reverses (:date).', ['date' => format_date($entry->entry_date)]));
            }

            // A person chose this date, so a closed month refuses it rather
            // than moving it.
            $reversal = $this->postReversal($entry, $date,
                $this->reversalWords($entry, $reason), $userId, moveFromClosed: false);
            // Typed by a person, so it stays a person's entry.
            $reversal->forceFill(['is_system_generated' => false, 'reference_type' => 'journal_entry_reversal', 'reference_id' => $entry->id])->save();

            AuditLog::log('journal_entry_reversed', JournalEntry::class, $entry->id, null, ['reversal' => $reversal->entry_number, 'date' => $date, 'reason' => $reason]);

            return $reversal;
        });
    }

    /* ----------------------------------------------------------------
     |  Previews
     |----------------------------------------------------------------*/

    public function previewClose(AccountingPeriod $period, ?int $userId): array
    {
        $p = $this->blankPreview(__('Close :month', ['month' => $period->label]));
        $p['summary'] = $this->monthSummary($period);
        $this->dryRun($p, fn () => $this->closeMonth($period, $userId));
        array_push($p['warnings'], ...$this->monthWarnings($period));
        $p['notes'][] = __('Once closed, nothing can be posted into :month. Anything recorded later with a date in it is posted on the day it is recorded instead. A month can be reopened, with a reason, while the year is open.', ['month' => $period->label]);

        return $p;
    }

    public function previewReopen(AccountingPeriod $period, ?int $userId): array
    {
        $p = $this->blankPreview(__('Reopen :month', ['month' => $period->label]));
        $p['summary'] = $this->monthSummary($period);
        $this->dryRun($p, fn () => $this->reopenMonth($period, $userId, 'preview'));
        $p['notes'][] = __('Reopening lets entries be posted into :month again, so its reported figures may change. The reason is kept on the month.', ['month' => $period->label]);

        return $p;
    }

    public function previewReverse(JournalEntry $entry, string $date, ?int $userId): array
    {
        $p = $this->blankPreview(__('Reverse :number', ['number' => $entry->entry_number]));
        $p['summary'] = [
            [__('Entry'), $entry->entry_number.' · '.format_date($entry->entry_date)],
            [__('Description'), $entry->description],
            [__('Amount'), format_amount($entry->total_debit)],
            [__('Reversal dated'), format_date($date)],
        ];
        $this->dryRun($p, function () use ($entry, $date, $userId, &$p) {
            $p['entries'][] = $this->describeEntry($this->reverseEntry($entry, $date, $userId), __('Reversing entry to be posted'));
        });
        $p['notes'][] = __('The original entry stays in the books, marked as reversed; the reversing entry cancels it from its own date. Nothing is deleted.');

        return $p;
    }

    /* ----------------------------------------------------------------
     |  Helpers
     |----------------------------------------------------------------*/

    private function entriesIn(AccountingPeriod $period)
    {
        return JournalEntry::query()->where(fn ($q) => $q->where('accounting_period_id', $period->id)
            ->orWhere(fn ($q) => $q->whereDate('entry_date', '>=', $period->start_date)->whereDate('entry_date', '<=', $period->end_date)));
    }

    /** What the month holds, by class, from posted lines. */
    public function monthSummary(AccountingPeriod $period): array
    {
        $ids = $this->entriesIn($period)->where('is_posted', true)->pluck('id');
        $byClass = DB::table('journal_entry_lines as l')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('l.journal_entry_id', $ids)
            ->selectRaw('SUBSTR(a.account_code, 1, 1) as cls, SUM(l.debit) as d, SUM(l.credit) as c')
            ->groupBy('cls')->get()->keyBy('cls');

        $income = (float) (($byClass['7']->c ?? 0) - ($byClass['7']->d ?? 0));
        $expenses = (float) (($byClass['6']->d ?? 0) - ($byClass['6']->c ?? 0));
        $cash = (float) (($byClass['5']->d ?? 0) - ($byClass['5']->c ?? 0));

        return [
            [__('Month'), $period->label.' ('.format_date($period->start_date).' – '.format_date($period->end_date).')'],
            [__('Posted entries'), number_format($ids->count())],
            [__('Income (class 7)'), format_amount($income)],
            [__('Expenses (class 6)'), format_amount($expenses)],
            [__('Result for the month'), format_amount($income - $expenses)],
            [__('Net cash and bank movement (class 5)'), format_amount($cash)],
        ];
    }

    /** Worth checking before a month is locked; none of them blocks it. */
    public function monthWarnings(AccountingPeriod $period): array
    {
        $from = Carbon::parse($period->start_date)->toDateString();
        $to = Carbon::parse($period->end_date)->toDateString();
        $warnings = [];

        $unposted = fn (string $table, string $type) => DB::table($table.' as t')
            ->whereDate('t.date', '>=', $from)->whereDate('t.date', '<=', $to)
            ->whereNotExists(fn ($q) => $q->from('transaction_mappings as tm')
                ->whereColumn('tm.transaction_id', 't.id')->where('tm.transaction_type', $type))
            ->count();
        $expenses = $unposted('expenses', 'expense');
        $incomes = $unposted('incomes', 'income');
        if ($expenses + $incomes > 0) {
            $warnings[] = __(':expenses expense(s) and :incomes income(s) dated in this month are not in the ledger. See Ledger Health before closing.', ['expenses' => $expenses, 'incomes' => $incomes]);
        }

        $drafts = DB::table('supplier_bills')->where('status', 'draft')
            ->whereDate('bill_date', '>=', $from)->whereDate('bill_date', '<=', $to)->count();
        if ($drafts > 0) {
            $warnings[] = __(':count supplier bill(s) dated in this month are still drafts and not in the books.', ['count' => $drafts]);
        }

        // Every bank account used this month should be reconciled to its end.
        $banks = ChartOfAccount::where('account_code', 'like', '52%')->where('account_category', 'detail')->pluck('id');
        $used = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->whereIn('l.account_id', $banks)->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->whereDate('e.entry_date', '>=', $from)->whereDate('e.entry_date', '<=', $to)
            ->distinct()->pluck('l.account_id');
        $reconciled = DB::table('bank_reconciliations')->whereIn('chart_of_account_id', $used)
            ->where('status', 'completed')->whereDate('statement_date', '>=', $to)
            ->distinct()->pluck('chart_of_account_id');
        $missing = $used->diff($reconciled);
        if ($missing->isNotEmpty()) {
            $warnings[] = __('No completed bank reconciliation to the end of the month for: :accounts.', [
                'accounts' => ChartOfAccount::whereIn('id', $missing)->get()->map(fn ($a) => $a->account_code.' '.$a->account_name)->implode(', '),
            ]);
        }

        return $warnings;
    }

    private function appendNote(?string $notes, string $line): string
    {
        return trim(($notes ? $notes."\n" : '').$line);
    }

    private function userName(?int $userId): string
    {
        $user = $userId ? \App\Models\User::find($userId) : null;

        return $user?->full_name ?? $user?->name ?? '—';
    }
}
