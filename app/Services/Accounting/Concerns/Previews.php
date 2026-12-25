<?php

namespace App\Services\Accounting\Concerns;

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What an action will do, shown before it is done (paxhitestbed parity,
 * 2026-11-24).
 *
 * A preview runs the REAL action, the same code with the same checks, inside a
 * database transaction, reads what it wrote, and rolls it back. There is no
 * second copy of the rules that could drift from what confirming does. A
 * refusal comes back as a problem, and the dialog withholds Confirm.
 *
 * Every preview has one shape, rendered by admin/accounting/partials/preview:
 *   ok        false when the action would be refused
 *   problems  why it would be refused (blocks confirming)
 *   warnings  worth a second look, does not block
 *   summary   [label, value] pairs
 *   entries   the journal entries it would post, line by line
 *   effects   [title, headers, rows] tables of what changes elsewhere
 *   notes     plain sentences under it all
 *
 * Only actions whose effects are all in the database may be previewed this
 * way: a mail sent or a file written would not be rolled back.
 */
trait Previews
{
    protected function blankPreview(string $title = ''): array
    {
        return ['title' => $title, 'ok' => true, 'problems' => [], 'warnings' => [], 'summary' => [],
            'entries' => [], 'effects' => [], 'notes' => []];
    }

    /** Run $action for real and roll it back; a refusal becomes a problem. */
    protected function dryRun(array &$p, callable $action): void
    {
        DB::beginTransaction();
        try {
            $action();
        } catch (ValidationException $e) {
            $p['ok'] = false;
            array_push($p['problems'], ...collect($e->errors())->flatten()->all());
            $p['entries'] = [];
        } catch (\Throwable $e) {
            $p['ok'] = false;
            $p['problems'][] = \App\Support\Refusal::says($e);
            $p['entries'] = [];
        } finally {
            DB::rollBack();
        }
    }

    /** A journal entry as the dialog shows it: date, month, each line. */
    protected function describeEntry(?JournalEntry $entry, string $title): ?array
    {
        if (! $entry) {
            return null;
        }
        $entry->loadMissing('lines', 'accountingPeriod');
        $accounts = ChartOfAccount::whereIn('id', $entry->lines->pluck('account_id'))->get()->keyBy('id');

        return [
            'title' => $title,
            'number' => $entry->entry_number,
            'date' => format_date($entry->entry_date),
            'period' => $entry->accountingPeriod?->name,
            'description' => $entry->description,
            'lines' => $entry->lines->map(fn ($l) => [
                'account' => trim(($accounts[$l->account_id]->account_code ?? '').' '.($accounts[$l->account_id]->account_name ?? '')),
                'description' => $l->description,
                'debit' => (float) $l->debit,
                'credit' => (float) $l->credit,
            ])->all(),
            'debit' => (float) $entry->lines->sum('debit'),
            'credit' => (float) $entry->lines->sum('credit'),
        ];
    }
}
