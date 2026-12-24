<?php

namespace App\Services\Accounting\Concerns;

use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use App\Models\JournalEntry;

/**
 * Writing a balanced, posted journal entry from a module (supplier bills, bank
 * charges, month controls). One way, so every module files dates the same way.
 */
trait PostsJournalEntries
{
    /**
     * Create and post an entry. $lines: [[account_id, debit, credit, description?], ...]
     *
     * @param  bool  $moveFromClosed  file on today when $date's month is closed (JournalEntry::fileDate);
     *                                false for a person's own entry, which is refused instead
     */
    protected function postEntry(string $date, string $description, ?string $referenceType, ?int $referenceId,
        array $lines, ?int $userId = null, bool $moveFromClosed = true, ?int $reversedEntryId = null): JournalEntry
    {
        if ($moveFromClosed) {
            [$date, $moved] = JournalEntry::fileDate($date);
            if ($moved) {
                $description .= ' '.__('(month closed: filed on :date)', ['date' => format_date($date)]);
            }
        }

        $entry = JournalEntry::create([
            'entry_number' => JournalEntry::generateEntryNumber($date),
            'entry_date' => $date,
            'fiscal_year_id' => FiscalYear::forDate($date)?->id,
            'accounting_period_id' => AccountingPeriod::forDate($date)?->id,
            'journal_type' => 'general',
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'description' => $description,
            'is_system_generated' => $referenceType !== null,
            'reversed_entry_id' => $reversedEntryId,
            'created_by' => $userId,
        ]);

        $n = 1;
        foreach ($lines as $line) {
            [$accountId, $debit, $credit] = $line;
            if (round((float) $debit, 2) == 0.0 && round((float) $credit, 2) == 0.0) {
                continue;
            }
            $entry->lines()->create([
                'account_id' => $accountId,
                'line_number' => $n++,
                'debit' => round((float) $debit, 2),
                'credit' => round((float) $credit, 2),
                'description' => $line[3] ?? $description,
            ]);
        }

        $entry->recalcTotals();
        $entry->post($userId);

        return $entry->fresh('lines');
    }

    /** The mirror of $original, posted on $date; marks the original reversed. */
    protected function postReversal(JournalEntry $original, string $date, string $description, ?int $userId = null, bool $moveFromClosed = true): JournalEntry
    {
        $original->loadMissing('lines');
        $reversal = $this->postEntry($date, $description, $original->reference_type, $original->reference_id,
            $original->lines->map(fn ($l) => [$l->account_id, $l->credit, $l->debit, __('Reversal').': '.$l->description])->all(),
            $userId, $moveFromClosed, $original->id);

        $original->forceFill(['is_reversed' => true])->save();

        return $reversal;
    }
}
