<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class JournalEntry extends Model
{
    use Auditable, SoftDeletes;

    use BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'entry_number', 'entry_date', 'fiscal_year_id', 'accounting_period_id',
        'journal_type', 'reference_type', 'reference_id', 'description',
        'total_debit', 'total_credit', 'is_posted', 'is_system_generated',
        'is_reversed', 'reversed_entry_id', 'posted_by', 'posted_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'total_debit' => 'decimal:2',
            'total_credit' => 'decimal:2',
            'is_posted' => 'boolean',
            'is_system_generated' => 'boolean',
            'is_reversed' => 'boolean',
            'posted_at' => 'datetime',
        ];
    }

    public function lines()
    {
        return $this->hasMany(JournalEntryLine::class)->orderBy('line_number');
    }

    public function fiscalYear()
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function accountingPeriod()
    {
        return $this->belongsTo(AccountingPeriod::class);
    }

    public function postedBy()
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversedEntry()
    {
        return $this->belongsTo(JournalEntry::class, 'reversed_entry_id');
    }

    /**
     * Where a posting the system makes on someone's behalf belongs in time.
     *
     * The record's own date, unless that month or that year is closed: then
     * today, the standard correcting-entry treatment. The auto-poster used to
     * build the entry on the closed date and let post() refuse it, which threw
     * away the cashier's receipt with it (paxhitestbed parity, 2026-11-24).
     * A person's own journal entry is still refused instead.
     *
     * @return array{0: string, 1: bool} the date to file on, and whether it moved
     */
    public static function fileDate(string $date): array
    {
        $date = \Carbon\Carbon::parse($date)->toDateString();
        $period = AccountingPeriod::forDate($date);
        $year = FiscalYear::forDate($date);

        if (($period && $period->is_closed) || ($year && $year->is_closed)) {
            return [now()->toDateString(), true];
        }

        return [$date, false];
    }

    /** Unified entry number: JE-YYYY-NNNN everywhere (guide gotcha #7). */
    public static function generateEntryNumber(?string $date = null): string
    {
        $prefix = 'JE-' . ($date ? \Carbon\Carbon::parse($date)->year : now()->year) . '-';

        // The highest number by value, not by string: "JE-2026-9999" sorts
        // above "JE-2026-10000" as text, so entry 10,001 repeated 10,000,
        // hit the unique index, and every receipt after it failed to save.
        // Unique across the whole table, so counted across every branch.
        $next = \App\Support\NextNumber::take("entry:$prefix", fn () => \App\Support\NextNumber::newest(static::withoutGlobalScopes(), 'entry_number', $prefix));

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Drafts still waiting to be posted. A closing entry undone by reopening
     * the year is un-posted AND marked reversed: it is history, not a draft,
     * and must not stop the year being closed again.
     */
    public function scopeDraft($query)
    {
        return $query->where('is_posted', false)->where('is_reversed', false);
    }

    public function isBalanced(): bool
    {
        $debit = (string) $this->lines()->sum('debit');
        $credit = (string) $this->lines()->sum('credit');

        return abs((float) bcsub($debit, $credit, 2)) <= 0.01;
    }

    public function recalcTotals(): void
    {
        $this->total_debit = $this->lines()->sum('debit');
        $this->total_credit = $this->lines()->sum('credit');
        $this->save();
    }

    /**
     * The single posting chokepoint: atomic, validates balance, refuses
     * closed period / fiscal year, and updates cached account balances.
     */
    public function post(?int $userId = null): bool
    {
        if ($this->is_posted) {
            return false;
        }
        if ($this->is_reversed) {
            // An undone year-end closing: posting it again would close the
            // year's result a second time.
            throw new RuntimeException(__('This entry was reversed and cannot be posted again.'));
        }
        if (! $this->isBalanced()) {
            throw new RuntimeException('Cannot post: journal entry is not balanced (debits ≠ credits).');
        }
        if ($this->accountingPeriod && $this->accountingPeriod->is_closed) {
            throw new \App\Exceptions\ClosedPeriodException(__('Nothing was saved: :month is closed, so nothing can be posted into it. An administrator can reopen it from Fiscal Years → Months, with a reason.', ['month' => $this->accountingPeriod->name]));
        }
        if ($this->fiscalYear && $this->fiscalYear->is_closed) {
            throw new \App\Exceptions\ClosedPeriodException(__('Nothing was saved: the fiscal year :year is closed, so nothing can be posted into it.', ['year' => $this->fiscalYear->name]));
        }

        DB::transaction(function () use ($userId) {
            $this->recalcTotals();
            $this->is_posted = true;
            $this->posted_by = $userId ?? auth()->id();
            $this->posted_at = now();
            $this->save();

            foreach ($this->lines as $line) {
                $this->applyToBalance($line, 1);
            }
        });

        return true;
    }

    /**
     * Take a posted entry back to draft.
     *
     * Only for entries typed in by hand. An entry the system wrote for a
     * receipt, expense, payroll or depreciation is corrected through that
     * source (edit, reverse, un-pay), which writes a reversing entry; un-posting
     * it here would leave the source saying one thing and the ledger another.
     * $bySystem is for the code that owns the entry (year-end reopen).
     */
    public function unpost(bool $bySystem = false): bool
    {
        if (! $this->is_posted) {
            return false;
        }
        if ($this->is_system_generated && ! $bySystem) {
            throw new RuntimeException(__('This entry was written by the system for a receipt, expense, payroll or other record. Correct it through that record; it cannot be un-posted by hand.'));
        }
        if (! $bySystem && ($why = \App\Services\DepreciationService::entryLockedRefusal($this))) {
            throw new RuntimeException($why);
        }
        if ($this->accountingPeriod && $this->accountingPeriod->is_closed) {
            throw new RuntimeException(__('Cannot un-post in a closed accounting period.'));
        }
        if ($this->fiscalYear && $this->fiscalYear->is_closed) {
            throw new RuntimeException(__('Cannot un-post in a closed fiscal year.'));
        }

        DB::transaction(function () {
            foreach ($this->lines as $line) {
                $this->applyToBalance($line, -1);
            }
            $this->is_posted = false;
            $this->posted_by = null;
            $this->posted_at = null;
            $this->save();
        });

        return true;
    }

    private function applyToBalance(JournalEntryLine $line, int $sign): void
    {
        $account = $line->account;
        if (! $account) {
            return;
        }
        $delta = $account->normal_balance === 'debit'
            ? bcsub((string) $line->debit, (string) $line->credit, 2)
            : bcsub((string) $line->credit, (string) $line->debit, 2);

        $account->current_balance = bcadd((string) $account->current_balance, bcmul($delta, (string) $sign, 2), 2);
        $account->save();
    }
}
