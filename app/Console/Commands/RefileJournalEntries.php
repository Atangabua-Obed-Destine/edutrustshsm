<?php

namespace App\Console\Commands;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Files every journal entry in the fiscal year and period of its own date.
 *
 * Until 2026-11-23 automatic postings took whichever fiscal year was ACTIVE,
 * so a back-dated receipt or a reversal of last year's entry was filed in the
 * wrong exercice (paxhitestbed found 912 such entries in its own data).
 * Amounts and dates are never touched, only the year and period an entry is
 * filed under; the reports read dates, so no figure changes. Year-end
 * checks read the filing, which is what this repairs.
 *
 * Shows what it would change; writes only with --apply.
 */
class RefileJournalEntries extends Command
{
    protected $signature = 'accounting:refile {--apply : Write the changes (otherwise only list them)}';

    protected $description = 'File journal entries in the fiscal year and period of their own date';

    public function handle(): int
    {
        $years = FiscalYear::withoutGlobalScopes()->get();
        $periods = AccountingPeriod::withoutGlobalScopes()->get();
        $changes = [];
        $held = [];
        $id = fn ($v) => $v === null ? null : (int) $v;
        $closedYear = fn ($yid) => $yid !== null && (bool) $years->firstWhere('id', $yid)?->is_closed;
        $closedPeriod = fn ($pid) => $pid !== null && (bool) $periods->firstWhere('id', $pid)?->is_closed;

        JournalEntry::withoutGlobalScopes()->whereNull('deleted_at')->orderBy('id')
            ->chunkById(500, function ($entries) use ($years, $periods, &$changes, &$held, $id, $closedYear, $closedPeriod) {
                foreach ($entries as $entry) {
                    $date = $entry->entry_date?->toDateString();
                    if (! $date) {
                        continue;
                    }
                    // Same branch as the entry (EduTrust runs one branch, but the column is there).
                    $sameBranch = fn ($m) => ! $m->branch_id || ! $entry->branch_id || (int) $m->branch_id === (int) $entry->branch_id;
                    $year = $years->first(fn ($y) => $sameBranch($y) && $y->start_date->toDateString() <= $date && $y->end_date->toDateString() >= $date);
                    $period = $periods->first(fn ($p) => $sameBranch($p) && $p->start_date->toDateString() <= $date && $p->end_date->toDateString() >= $date);

                    $nowYear = $id($entry->fiscal_year_id);
                    $nowPeriod = $id($entry->accounting_period_id);
                    $wantYear = $id($year?->id);
                    // A closing entry belongs to the year as a whole, not a period.
                    $wantPeriod = $entry->journal_type === 'closing' ? $nowPeriod : $id($period?->id);

                    if ($nowYear !== $wantYear || $nowPeriod !== $wantPeriod) {
                        $change = [
                            'entry' => $entry,
                            'year' => [$nowYear, $wantYear],
                            'period' => [$nowPeriod, $wantPeriod],
                            'label' => [$years->firstWhere('id', $nowYear)?->name ?? '-', $year?->name ?? '-'],
                        ];
                        // Moving an entry into or out of a closed year or
                        // period changes books already signed off: listed for
                        // a decision, never moved by this command.
                        if ($closedYear($nowYear) || $closedYear($wantYear) || $closedPeriod($nowPeriod) || $closedPeriod($wantPeriod)) {
                            $held[] = $change;

                            continue;
                        }
                        $changes[] = [
                            'entry' => $entry,
                            'year' => [$entry->fiscal_year_id, $wantYear],
                            'period' => [$entry->accounting_period_id, $wantPeriod],
                            'label' => [$years->firstWhere('id', $entry->fiscal_year_id)?->name ?? '-', $year?->name ?? '-'],
                        ];
                    }
                }
            });

        if ($held !== []) {
            $this->warn(count($held).' entries are misfiled but touch a CLOSED year or period. They are left as they are; reopen the period or decide with the accountant:');
            $this->table(['Entry', 'Date', 'Year now', 'Year by date'], array_map(fn ($c) => [
                $c['entry']->entry_number, $c['entry']->entry_date->format('Y-m-d'), $c['label'][0], $c['label'][1],
            ], $held));
        }

        if ($changes === []) {
            $this->info($held === []
                ? 'Every journal entry is filed in the fiscal year and period of its date.'
                : 'Nothing else to refile.');

            return self::SUCCESS;
        }

        $this->table(['Entry', 'Date', 'Year now', 'Year by date', 'Period changes'], array_map(fn ($c) => [
            $c['entry']->entry_number,
            $c['entry']->entry_date->format('Y-m-d'),
            $c['label'][0],
            $c['label'][1],
            $c['period'][0] === $c['period'][1] ? '' : 'yes',
        ], $changes));

        if (! $this->option('apply')) {
            $this->warn(count($changes).' entries would be refiled. Run again with --apply to write the changes.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes) {
            foreach ($changes as $c) {
                JournalEntry::withoutGlobalScopes()->whereKey($c['entry']->id)->update([
                    'fiscal_year_id' => $c['year'][1],
                    'accounting_period_id' => $c['period'][1],
                ]);
                AuditLog::log('refiled', JournalEntry::class, $c['entry']->id,
                    ['fiscal_year_id' => $c['year'][0], 'accounting_period_id' => $c['period'][0]],
                    ['fiscal_year_id' => $c['year'][1], 'accounting_period_id' => $c['period'][1]]);
            }
        });

        $this->info(count($changes).' entries refiled.');

        return self::SUCCESS;
    }
}
