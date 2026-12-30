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
    /** What a reversal says: its number, the old description cut to leave room, and the whole of the reason. */
    protected function reversalWords(JournalEntry $entry, ?string $reason): string
    {
        $head = __('Reversal of :number', ['number' => $entry->entry_number]).': ';
        $why = trim((string) $reason) !== '' ? ' ('.trim((string) $reason).')' : '';

        // 50: "(month closed: filed on ...)" may still follow.
        return $head.mb_substr((string) $entry->description, 0, max(0, 205 - mb_strlen($head.$why))).$why;
    }

    /**
     * Create and post an entry. $lines: [[account_id, debit, credit, description?], ...]
     *
     * @param  bool  $moveFromClosed  file on today when $date's month is closed (JournalEntry::fileDate);
     *                                false for a person's own entry, which is refused instead
     */
    protected function postEntry(string $date, string $description, ?string $referenceType, ?int $referenceId,
        array $lines, ?int $userId = null, bool $moveFromClosed = true, ?int $reversedEntryId = null): JournalEntry
    {
        $filed = '';
        if ($moveFromClosed) {
            [$date, $moved] = JournalEntry::fileDate($date);
            $filed = $moved ? ' '.__('(month closed: filed on :date)', ['date' => format_date($date)]) : '';
        }
        // The column holds 255 characters; a long reason stays whole on its own record.
        $description = mb_substr($description, 0, 255 - mb_strlen($filed)).$filed;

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
                'description' => mb_substr((string) ($line[3] ?? $description), 0, 255),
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

        // An opening balance taken back is still an opening balance: with the
        // same type the two cancel wherever opening entries are set apart
        // (the cash flow statement).
        if ($original->journal_type === 'opening') {
            $reversal->forceFill(['journal_type' => 'opening'])->save();
        }
        $original->forceFill(['is_reversed' => true])->save();

        return $reversal;
    }
}
