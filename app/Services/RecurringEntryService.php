<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\RecurringJournalEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Turns recurring templates into real journal entries.
 *
 * Generation is idempotent per run date: a template that has already produced
 * an entry for a given date will not produce a second one, so re-running the
 * scheduler after a failure is safe.
 */
class RecurringEntryService
{
    /**
     * Generate every template that is due.
     *
     * @return array{generated: int, skipped: int, errors: array<int, string>}
     */
    public function runDue(?string $asOf = null): array
    {
        $asOf = $asOf ?: now()->toDateString();

        $generated = 0;
        $skipped = 0;
        $errors = [];

        foreach (RecurringJournalEntry::due($asOf)->with('lines')->get() as $template) {
            try {
                $entry = $this->generate($template, $asOf);
                $entry ? $generated++ : $skipped++;
            } catch (RuntimeException $e) {
                $errors[] = $template->title.': '.\App\Support\Refusal::says($e);
            }
        }

        return ['generated' => $generated, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * Generate one entry from a template and advance its schedule.
     *
     * The entry is the person's own entry on a schedule they set, not one the
     * system writes for a receipt or a payslip (paxhitestbed parity,
     * 2026-11-25). So, like a journal entry typed by hand:
     *
     *  - it is dated on its run day, numbered, in the fiscal year and month
     *    of that day, with its totals;
     *  - a run whose month or year is closed is refused rather than moved to
     *    another month: the template stays on that run until it is skipped or
     *    the month reopened, so nothing lands in a month nobody chose;
     *  - once posted it is corrected by reversing it from Journal Entries,
     *    which is reviewed and audited.
     *
     * Posted when the template says so, otherwise left as a draft to check.
     * Returns null when the run is not due, or its entry already exists.
     */
    public function generate(RecurringJournalEntry $template, ?string $asOf = null): ?JournalEntry
    {
        $asOf = $asOf ? Carbon::parse($asOf) : now();

        return DB::transaction(function () use ($template, $asOf) {
            // Locked and read again, so two runs at once (the button and the
            // nightly job) cannot both generate the same run.
            $template = RecurringJournalEntry::with('lines')->whereKey($template->id)->lockForUpdate()->firstOrFail();
            $runDate = $template->next_run_date->copy();

            if ($runDate->gt($asOf)) {
                return null;
            }

            if (! $template->is_active) {
                throw new RuntimeException(__('This template is paused. Resume it to run it.'));
            }

            if ($template->lines->isEmpty()) {
                throw new RuntimeException(__('This template has no lines.'));
            }

            if (! $template->isBalanced()) {
                throw new RuntimeException(__('This template does not balance: debits must equal credits.'));
            }

            // Idempotence: one entry per template per run date.
            $already = JournalEntry::where('reference_type', 'recurring_entry')
                ->where('reference_id', $template->id)
                ->whereDate('entry_date', $runDate)
                ->exists();

            if ($already) {
                $this->advance($template, $runDate);

                return null;
            }

            $date = $runDate->toDateString();
            $year = FiscalYear::forDate($date);
            $period = AccountingPeriod::forDate($date);

            if (! $year) {
                throw new RuntimeException(__('No fiscal year covers :date. Create it, then run this entry.', ['date' => format_date($date)]));
            }
            if ($year->is_closed) {
                throw new RuntimeException(__('The fiscal year that contains :date is closed. Skip this run or reopen the year.', ['date' => format_date($date)]));
            }
            if ($period && $period->is_closed) {
                throw new RuntimeException(__('The month that contains :date is closed. Skip this run or reopen the month.', ['date' => format_date($date)]));
            }

            $entry = JournalEntry::create([
                'branch_id' => $template->branch_id,
                'entry_number' => JournalEntry::generateEntryNumber($date),
                'entry_date' => $date,
                'fiscal_year_id' => $year->id,
                'accounting_period_id' => $period?->id,
                'journal_type' => 'general',
                'reference_type' => 'recurring_entry',
                'reference_id' => $template->id,
                'description' => $template->description ?: $template->title,
                'is_system_generated' => false,
                'created_by' => auth()->id() ?? $template->created_by,
            ]);

            $n = 1;
            foreach ($template->lines as $line) {
                $entry->lines()->create([
                    'account_id' => $line->account_id,
                    'line_number' => $n++,
                    'debit' => $line->debit,
                    'credit' => $line->credit,
                    'description' => $line->description ?: $template->title,
                ]);
            }

            // Totals for a draft too: the journal list shows them.
            $entry->recalcTotals();

            if ($template->auto_post) {
                $entry->post(auth()->id() ?? $template->created_by);
            }

            $this->advance($template, $runDate);

            return $entry->fresh('lines');
        });
    }

    /** Stop a template generating anything until it is resumed. */
    public function pause(RecurringJournalEntry $template): RecurringJournalEntry
    {
        $template->update(['is_active' => false]);

        return $template->refresh();
    }

    /**
     * Start a paused template again.
     *
     * A template paused for three months would otherwise wake up owing three
     * runs and generate them all at once. Its next run is moved to the date
     * given, or to today, whichever the operator intends — never left in the
     * past.
     */
    public function resume(RecurringJournalEntry $template, ?string $nextRunDate = null): RecurringJournalEntry
    {
        $next = $nextRunDate ? Carbon::parse($nextRunDate)->startOfDay() : $template->next_run_date->copy();

        if ($next->lt(now()->startOfDay())) {
            $next = now()->startOfDay();
        }

        if ($template->end_date && $next->gt($template->end_date)) {
            throw new RuntimeException(__('That date is after this template ends, so there is nothing left to resume.'));
        }

        $template->update(['is_active' => true, 'next_run_date' => $next->toDateString()]);

        return $template->refresh();
    }

    /** Move past the next run without generating it. */
    public function skipNext(RecurringJournalEntry $template): RecurringJournalEntry
    {
        $template->update([
            'next_run_date' => $template->advanceFrom($template->next_run_date)->toDateString(),
        ]);

        if ($template->fresh()->hasFinished()) {
            $template->update(['is_active' => false]);
        }

        return $template->refresh();
    }

    /**
     * Copy a template, lines and all. The copy starts paused with no history,
     * so it cannot run until someone has checked its dates.
     */
    public function duplicate(RecurringJournalEntry $template): RecurringJournalEntry
    {
        return DB::transaction(function () use ($template) {
            $copy = $template->replicate(['last_run_date', 'runs_generated']);
            $copy->title = __(':title (copy)', ['title' => mb_substr($template->title, 0, 135)]);
            $copy->next_run_date = $template->start_date;
            $copy->runs_generated = 0;
            $copy->is_active = false;
            $copy->created_by = auth()->id();
            $copy->save();

            foreach ($template->lines as $line) {
                $copy->lines()->create($line->only(['account_id', 'line_number', 'debit', 'credit', 'description']));
            }

            return $copy;
        });
    }

    /**
     * Every run due in the next few days, across active templates.
     *
     * @return \Illuminate\Support\Collection<int, object{template: RecurringJournalEntry, date: Carbon}>
     */
    public function upcoming(int $days = 30): \Illuminate\Support\Collection
    {
        $until = now()->addDays($days)->endOfDay();

        return RecurringJournalEntry::active()
            ->whereDate('next_run_date', '<=', $until)
            ->get()
            ->flatMap(fn ($template) => $this->upcomingFor($template, 60, $until)
                ->map(fn ($date) => (object) ['template' => $template, 'date' => $date]))
            ->sortBy('date')
            ->values();
    }

    /**
     * The next run dates for one template.
     *
     * @return \Illuminate\Support\Collection<int, Carbon>
     */
    public function upcomingFor(RecurringJournalEntry $template, int $limit = 6, ?Carbon $until = null): \Illuminate\Support\Collection
    {
        $dates = collect();

        if (! $template->is_active) {
            return $dates;
        }

        $date = $template->next_run_date->copy();

        while ($dates->count() < $limit
            && (! $template->end_date || $date->lte($template->end_date))
            && (! $until || $date->lte($until))) {
            $dates->push($date->copy());
            $date = $template->advanceFrom($date);
        }

        return $dates;
    }

    /** Move the template on to its next occurrence. */
    private function advance(RecurringJournalEntry $template, Carbon $runDate): void
    {
        $template->update([
            'last_run_date' => $runDate->toDateString(),
            'next_run_date' => $template->advanceFrom($runDate)->toDateString(),
            'runs_generated' => $template->runs_generated + 1,
        ]);

        // A template past its end date stops rather than piling up work.
        if ($template->fresh()->hasFinished()) {
            $template->update(['is_active' => false]);
        }
    }
}
