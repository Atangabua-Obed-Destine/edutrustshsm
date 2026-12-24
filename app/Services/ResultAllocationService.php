<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * "Affectation du résultat": moving a closed year's result out of 13.
 *
 * SYSCOHADA, the school's choice (2026-11-23). The closing books the year's
 * result to 131 (profit) or 139 (loss). Once the year's accounts are
 * approved, the next year decides where it goes:
 *
 *   profit  DR 131  ->  CR 111 / 118 (reserves)  and  CR 121 (carried forward)
 *   loss    DR 129 (losses carried forward)  ->  CR 139
 *
 * One balanced entry, posted through JournalEntry::post(), dated in an open
 * year after the closed one, referenced to the closed year so it can be
 * found, undone (by a mirror entry) and checked before the year is reopened.
 * It moves no cash, so the cash flow statement leaves it out.
 */
class ResultAllocationService
{
    public const REFERENCE = 'result_allocation';

    /**
     * The closed year's result still sitting in 13: its closing line less
     * what has been allocated since (credit-positive: negative is a loss).
     */
    public function unallocated(FiscalYear $year): float
    {
        $closing = JournalEntry::where('fiscal_year_id', $year->id)
            ->where('journal_type', 'closing')->where('is_posted', true)->where('is_reversed', false)
            ->latest('id')->first();
        if (! $closing) {
            return 0.0;
        }

        $resultIds = $this->resultAccountIds();
        $closed = (float) $closing->lines()->reorder()->whereIn('account_id', $resultIds)->selectRaw('COALESCE(SUM(credit) - SUM(debit), 0) as n')->value('n');

        $allocated = (float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.reference_type', self::REFERENCE)->where('e.reference_id', $year->id)
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->whereIn('l.account_id', $resultIds)
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) as n')->value('n');

        return round($closed - $allocated, 2);
    }

    /** The allocation entry currently standing for the year, if any. */
    public function liveAllocation(FiscalYear $year): ?JournalEntry
    {
        return JournalEntry::where('reference_type', self::REFERENCE)->where('reference_id', $year->id)
            ->whereNull('reversed_entry_id')->where('is_posted', true)->where('is_reversed', false)
            ->latest('id')->first();
    }

    /**
     * Allocate the whole result. A profit is split: $toReserves to the chosen
     * reserve account, the rest carried forward. A loss is carried forward.
     */
    public function allocate(FiscalYear $year, string $date, float $toReserves = 0.0, ?int $reserveAccountId = null): JournalEntry
    {
        if (! $year->is_closed) {
            throw new RuntimeException(__('Only a closed year\'s result can be allocated.'));
        }
        if ($date <= $year->end_date->toDateString()) {
            throw new RuntimeException(__('The allocation is dated after the closed year, in the year it is decided.'));
        }
        $target = FiscalYear::forDate($date);
        if (! $target || $target->is_closed) {
            throw new RuntimeException(__('No open fiscal year covers :date.', ['date' => \Illuminate\Support\Carbon::parse($date)->format('d/m/Y')]));
        }

        $result = $this->unallocated($year);
        if (abs($result) < 0.01) {
            throw new RuntimeException(__('There is no result left to allocate for :year.', ['year' => $year->name]));
        }
        $toReserves = round($toReserves, 2);
        if ($toReserves < 0 || ($result > 0 && $toReserves - $result > 0.005) || ($result < 0 && $toReserves > 0)) {
            throw new RuntimeException(__('The amount put to reserves must be between 0 and the profit.'));
        }

        $profit = $this->account(YearEndClosingService::RESULT_PROFIT);
        $loss = $this->account(YearEndClosingService::RESULT_LOSS);
        $carriedCredit = $this->account(['121', '12']);
        $carriedDebit = $this->account(['129', '12']);
        $reserve = $reserveAccountId
            ? ChartOfAccount::postable()->where('id', $reserveAccountId)->where('account_code', 'like', '11%')->first()
            : $this->account(['111', '118', '11']);

        if (! $profit || ! $loss || ! $carriedCredit || ! $carriedDebit || ($toReserves > 0 && ! $reserve)) {
            throw new RuntimeException(__('The result accounts (131, 139, 111, 121, 129) are missing from the chart of accounts.'));
        }

        return DB::transaction(function () use ($year, $date, $target, $result, $toReserves, $profit, $loss, $carriedCredit, $carriedDebit, $reserve) {
            $entry = $this->entry($year, $date, $target, __('Allocation of the :year result', ['year' => $year->name]));
            $n = 1;
            if ($result > 0) {
                $entry->lines()->create(['account_id' => $profit->id, 'line_number' => $n++, 'debit' => $result, 'credit' => 0, 'description' => __('Result of :year', ['year' => $year->name])]);
                if ($toReserves > 0) {
                    $entry->lines()->create(['account_id' => $reserve->id, 'line_number' => $n++, 'debit' => 0, 'credit' => $toReserves, 'description' => __('To reserves')]);
                }
                $rest = round($result - $toReserves, 2);
                if ($rest > 0) {
                    $entry->lines()->create(['account_id' => $carriedCredit->id, 'line_number' => $n++, 'debit' => 0, 'credit' => $rest, 'description' => __('Carried forward')]);
                }
            } else {
                $amount = abs($result);
                $entry->lines()->create(['account_id' => $carriedDebit->id, 'line_number' => $n++, 'debit' => $amount, 'credit' => 0, 'description' => __('Loss carried forward')]);
                $entry->lines()->create(['account_id' => $loss->id, 'line_number' => $n++, 'debit' => 0, 'credit' => $amount, 'description' => __('Result of :year', ['year' => $year->name])]);
            }
            $entry->post();

            return $entry->fresh('lines');
        });
    }

    /** Undo the standing allocation with a mirror entry dated today (or in its own period while open). */
    public function undo(FiscalYear $year): JournalEntry
    {
        $original = $this->liveAllocation($year);
        if (! $original) {
            throw new RuntimeException(__('The result of :year has not been allocated.', ['year' => $year->name]));
        }

        $date = $original->entry_date->toDateString();
        $period = AccountingPeriod::forDate($date);
        if (($period && $period->is_closed) || $original->fiscalYear?->is_closed) {
            $date = now()->toDateString();
        }
        $target = FiscalYear::forDate($date);

        return DB::transaction(function () use ($year, $original, $date, $target) {
            $mirror = $this->entry($year, $date, $target, __('Reversal of :n', ['n' => $original->entry_number]), $original->id);
            foreach ($original->lines as $i => $line) {
                $mirror->lines()->create(['account_id' => $line->account_id, 'line_number' => $i + 1, 'debit' => $line->credit, 'credit' => $line->debit, 'description' => $line->description]);
            }
            $mirror->post();
            $original->update(['is_reversed' => true]);

            return $mirror;
        });
    }

    private function entry(FiscalYear $year, string $date, ?FiscalYear $target, string $description, ?int $reverses = null): JournalEntry
    {
        return JournalEntry::create([
            'branch_id' => $year->branch_id,
            'entry_number' => JournalEntry::generateEntryNumber($date),
            'entry_date' => $date,
            'fiscal_year_id' => $target?->id,
            'accounting_period_id' => AccountingPeriod::forDate($date)?->id,
            'journal_type' => 'adjustment',
            'reference_type' => self::REFERENCE,
            'reference_id' => $year->id,
            'description' => $description,
            'is_system_generated' => true,
            'reversed_entry_id' => $reverses,
            'created_by' => auth()->id(),
        ]);
    }

    /** @return array<int, int> */
    private function resultAccountIds(): array
    {
        return ChartOfAccount::withTrashed()->where('account_code', 'like', '13%')->pluck('id')->all();
    }

    /** @param array<int, string> $codes */
    private function account(array $codes): ?ChartOfAccount
    {
        foreach ($codes as $code) {
            $a = ChartOfAccount::postable()->where('account_code', $code)->first();
            if ($a) {
                return $a;
            }
        }

        return null;
    }
}
