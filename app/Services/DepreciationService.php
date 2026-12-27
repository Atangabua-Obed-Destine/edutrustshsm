<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\DepreciationSchedule;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Services\Accounting\Concerns\PostsJournalEntries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Builds and posts depreciation schedules, and handles disposal.
 *
 * Schedules are generated MONTHLY over the asset's useful life. Two methods:
 *
 *  - straight_line: the depreciable amount spread evenly.
 *  - declining:     a fixed percentage of the REMAINING book value each year,
 *                   split monthly, switching to straight line over the
 *                   remaining life once that gives the larger charge. Pure
 *                   declining balance never reaches zero, so without the switch
 *                   an asset either stays undepreciated or needs an absurd
 *                   catch-up in the final period.
 *
 * Both stop at the salvage value — an asset is never depreciated below what it
 * is expected to be worth at the end, and rounding is absorbed by the final
 * period so the schedule sums to exactly the depreciable amount.
 *
 * Every posting goes through PostsJournalEntries (numbered, in the year and
 * month of its date, posted; a closed month files it on today). A posted
 * period can be reversed and then charged again; both are audited.
 */
class DepreciationService
{
    use PostsJournalEntries;

    /** journal_entries.reference_type for a period's charge (reference_id = schedule). */
    public const REF_DEPRECIATION = 'depreciation';

    /** journal_entries.reference_type for a disposal (reference_id = asset). */
    public const REF_DISPOSAL = 'asset_disposal';

    public function __construct(private PaymentAccountService $accounts)
    {
    }

    /**
     * (Re)build an asset's schedule.
     *
     * Refuses once any period has been posted: rebuilding then would silently
     * contradict entries already in the ledger.
     *
     * @return int number of periods generated
     */
    public function generateSchedule(FixedAsset $asset): int
    {
        if ($asset->schedules()->where('is_posted', true)->exists()) {
            throw new RuntimeException(__('Depreciation has already been posted for this asset; its schedule cannot be rebuilt.'));
        }

        $months = max(1, $asset->useful_life_years * 12);
        $depreciable = $asset->depreciableAmount();

        if ($depreciable <= 0) {
            throw new RuntimeException(__('This asset has nothing to depreciate: its salvage value is not below its cost.'));
        }

        $start = $asset->acquisition_date->copy()->endOfMonth();
        $booksStart = self::booksStart();
        $beforeBooks = $booksStart !== null && $asset->acquisition_date->lt($booksStart);
        $before = $asset->depreciation_before !== null ? round((float) $asset->depreciation_before, 2) : null;

        if ($before !== null && $before > 0 && ! $beforeBooks) {
            throw new RuntimeException($booksStart === null
                ? __('Open the first fiscal year before saying what was charged before: it is where these books begin.')
                : __('This asset was bought after these books began (:date), so nothing was charged on it before them. Leave "Depreciation already charged" empty.', ['date' => format_date($booksStart)]));
        }
        if ($before !== null && $before - $depreciable > 0.005) {
            throw new RuntimeException(__('The depreciation already charged (:before) is more than the cost less the salvage value (:most).', [
                'before' => format_amount($before), 'most' => format_amount($depreciable),
            ]));
        }

        // Each row: [date, amount, before the books?]
        $rows = [];
        if ($beforeBooks && $before !== null) {
            // What the old books charged is one line; only what is left is
            // spread over the months of life that remain from where these
            // books begin (all at once if the life is already over).
            $gone = 0;
            while ($gone < $months && $start->copy()->addMonthsNoOverflow($gone)->endOfMonth()->lt($booksStart)) {
                $gone++;
            }
            if ($before > 0) {
                $rows[] = [$booksStart->copy()->subDay()->toDateString(), $before, true];
            }
            $rest = round($depreciable - $before, 2);
            if ($rest > 0) {
                $left = max(1, $months - $gone);
                $amounts = $asset->method === 'declining'
                    ? $this->decliningAmounts($asset, $left, $rest)
                    : $this->straightLineAmounts($left, $rest);
                $first = $booksStart->copy()->endOfMonth();
                foreach ($amounts as $i => $amount) {
                    $rows[] = [$first->copy()->addMonthsNoOverflow($i)->endOfMonth()->toDateString(), $amount, false];
                }
            }
        } else {
            $amounts = $asset->method === 'declining'
                ? $this->decliningAmounts($asset, $months, $depreciable)
                : $this->straightLineAmounts($months, $depreciable);
            foreach ($amounts as $i => $amount) {
                $date = $start->copy()->addMonthsNoOverflow($i)->endOfMonth();
                // A month before these books began was charged in the old
                // ones: it counts, but it is never posted here.
                $rows[] = [$date->toDateString(), $amount, $booksStart !== null && $date->lt($booksStart)];
            }
        }

        return DB::transaction(function () use ($asset, $rows) {
            $asset->schedules()->delete();

            $accumulated = 0.0;
            foreach ($rows as $index => [$date, $amount, $old]) {
                $accumulated = round($accumulated + $amount, 2);

                $asset->schedules()->create([
                    'period_number' => $index + 1,
                    'period_date' => $date,
                    'amount' => $amount,
                    'accumulated' => $accumulated,
                    'book_value' => round((float) $asset->cost - $accumulated, 2),
                    'before_books' => $old,
                ]);
            }

            return count($rows);
        });
    }

    /**
     * The day these books begin: the start of the first fiscal year. Null
     * while no fiscal year exists.
     */
    public static function booksStart(): ?Carbon
    {
        $start = \App\Models\FiscalYear::min('start_date');

        return $start ? Carbon::parse($start)->startOfDay() : null;
    }

    /**
     * Mark again which pending months fall before these books began: for
     * assets registered before months were marked, and when an earlier fiscal
     * year is added (or the first removed). Posted months are not touched,
     * nor assets whose earlier depreciation was given as one figure: that
     * line is what the old books charged, wherever the books begin.
     *
     * @return int rows whose mark changed
     */
    public static function reflagBeforeBooks(): int
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('depreciation_schedules', 'before_books')) {
            return 0;
        }
        $start = self::booksStart()?->toDateString();

        // A draft asset entry was worked out from where the books began: if
        // that moved, its date, kind and figure are old. It goes, to be
        // prepared again.
        $entries = fn () => JournalEntry::withoutGlobalScopes()
            ->where('reference_type', self::REF_ASSET_ENTRY)->where('is_reversed', false);
        foreach ($entries()->where('is_posted', false)->get() as $draft) {
            $asset = FixedAsset::withoutGlobalScopes()->find($draft->reference_id);
            $opening = $asset && $start && $asset->acquisition_date && $asset->acquisition_date->toDateString() < $start;
            $date = $opening ? $start : $asset?->acquisition_date?->toDateString();
            if (! $asset || $draft->journal_type !== ($opening ? 'opening' : 'purchase') || $draft->entry_date->toDateString() !== $date) {
                $draft->lines()->delete();
                $draft->delete();
            }
        }

        // An asset whose entry is posted carries in it the depreciation of
        // the months before the books. Unmarking those months would charge
        // them a second time.
        $entered = $entries()->where('is_posted', true)->pluck('reference_id');

        $rows = fn () => DepreciationSchedule::where('is_posted', false)
            ->whereNotIn('fixed_asset_id', $entered)
            ->whereIn('fixed_asset_id', FixedAsset::withoutGlobalScopes()->whereNull('depreciation_before')->select('id'));

        $on = $start ? $rows()->where('before_books', false)->whereDate('period_date', '<', $start)->update(['before_books' => true]) : 0;
        $off = $rows()->where('before_books', true)->when($start, fn ($q) => $q->whereDate('period_date', '>=', $start))->update(['before_books' => false]);

        return $on + $off;
    }

    /**
     * Undo every posted period of an asset, the latest first: for a batch
     * that went in wrong. Each period goes back to pending.
     *
     * @return int periods reversed
     */
    public function reverseAll(FixedAsset $asset, string $reason, ?int $userId = null): int
    {
        if ($asset->isDisposed()) {
            throw new RuntimeException(__('This asset has been disposed of. Its depreciation can no longer be reversed.'));
        }

        return DB::transaction(function () use ($asset, $reason, $userId) {
            $posted = $asset->schedules()->where('is_posted', true)->reorder('period_date', 'desc')->get();
            if ($posted->isEmpty()) {
                throw new RuntimeException(__('Nothing has been posted for this asset, so there is nothing to reverse.'));
            }
            foreach ($posted as $schedule) {
                $this->reverse($schedule, $reason, $userId);
            }

            return $posted->count();
        });
    }

    /** journal_entries.reference_type for the asset's own entry (draft prepared here). */
    public const REF_ASSET_ENTRY = 'asset_entry';

    /**
     * Why an asset's posted entry may not be un-posted or reversed, or null.
     * The disposal took the cost out of the ledger: taking the entry back as
     * well would leave the asset account below zero.
     */
    public static function entryLockedRefusal(JournalEntry $entry): ?string
    {
        if ($entry->reference_type !== self::REF_ASSET_ENTRY || ! $entry->reference_id) {
            return null;
        }
        $asset = FixedAsset::withoutGlobalScopes()->find($entry->reference_id);

        return $asset && $asset->isDisposed()
            ? __('This entry put :asset in the books, and the asset has since been disposed of. It can no longer be un-posted or reversed.', ['asset' => $asset->name])
            : null;
    }

    /**
     * Registering an asset does not put its cost in the books. This prepares
     * the entry that does, as a draft for the accountant to check and post:
     *
     *  - bought before these books began: an opening entry, DR the asset at
     *    cost, CR accumulated depreciation with what was charged before, the
     *    rest CR opening capital (12, else 10);
     *  - bought since: DR the asset at cost, CR the supplier (481, else 40).
     *
     * One per asset: an entry already prepared and not reversed is returned.
     */
    public function prepareEntry(FixedAsset $asset, ?int $userId = null): JournalEntry
    {
        $existing = JournalEntry::where('reference_type', self::REF_ASSET_ENTRY)
            ->where('reference_id', $asset->id)->where('is_reversed', false)->first();
        if ($existing) {
            return $existing;
        }

        $category = $asset->category;
        if (! $category?->assetAccount || ! $category?->accumulatedAccount) {
            throw new RuntimeException(__('This asset category has no asset and accumulated-depreciation accounts configured.'));
        }

        $booksStart = self::booksStart();
        $opening = $asset->boughtBeforeBooks();
        $date = $opening ? $booksStart->toDateString() : $asset->acquisition_date->toDateString();
        $cost = round((float) $asset->cost, 2);
        $before = $opening ? $asset->depreciationBeforeBooks() : 0.0;

        $lines = [[$category->assetAccount->id, $cost, 0, __('Asset at cost')]];
        if ($before > 0) {
            $lines[] = [$category->accumulatedAccount->id, 0, $before, __('Depreciation charged before these books')];
        }
        $other = $opening
            ? $this->accountLike(['121', '12', '101', '10'], __('Capital'))
            : $this->accountLike(['481', '404', '401', '40'], __('Suppliers'));
        if (round($cost - $before, 2) > 0) {
            $lines[] = [$other->id, 0, round($cost - $before, 2), $opening ? __('Opening balance') : __('Owed for the asset')];
        }

        return DB::transaction(function () use ($asset, $date, $opening, $lines, $userId) {
            $entry = JournalEntry::create([
                'entry_number' => JournalEntry::generateEntryNumber($date),
                'entry_date' => $date,
                'fiscal_year_id' => \App\Models\FiscalYear::forDate($date)?->id,
                'accounting_period_id' => \App\Models\AccountingPeriod::forDate($date)?->id,
                'journal_type' => $opening ? 'opening' : 'purchase',
                'reference_type' => self::REF_ASSET_ENTRY,
                'reference_id' => $asset->id,
                'description' => $opening
                    ? __('Opening entry for :asset', ['asset' => $asset->name])
                    : __('Purchase of :asset', ['asset' => $asset->name]),
                'is_posted' => false,
                'is_system_generated' => false,
                'created_by' => $userId ?? auth()->id(),
            ]);
            $n = 1;
            foreach ($lines as [$account, $debit, $credit, $words]) {
                $entry->lines()->create([
                    'account_id' => $account, 'line_number' => $n++,
                    'debit' => $debit, 'credit' => $credit, 'description' => $words,
                ]);
            }
            $entry->recalcTotals();

            AuditLog::log('asset_entry_prepared', FixedAsset::class, $asset->id, null, ['entry' => $entry->entry_number]);

            return $entry->fresh('lines');
        });
    }

    /**
     * Post one period's depreciation to the ledger.
     *
     * DR depreciation expense / CR accumulated depreciation, through the shared
     * posting helper: numbered, in the year and month of its date, posted. A
     * period whose month is already closed is filed on today instead
     * (JournalEntry::fileDate), the treatment every system posting gets.
     */
    public function post(DepreciationSchedule $schedule, ?int $userId = null): JournalEntry
    {
        return DB::transaction(function () use ($schedule, $userId) {
            // Locked, so two clicks (or the button and the nightly run) cannot
            // charge the same month twice.
            $schedule = DepreciationSchedule::whereKey($schedule->id)->lockForUpdate()->firstOrFail();

            if ($schedule->is_posted) {
                throw new RuntimeException(__('That period has already been posted.'));
            }
            // Those years are not in these books: what was charged then
            // reaches the ledger in the asset's opening entry.
            $booksStart = self::booksStart();
            if ($schedule->before_books || ($booksStart && $schedule->period_date->lt($booksStart))) {
                throw new RuntimeException(__('This period is before these books began. It is not posted here: it goes into the asset\'s opening entry.'));
            }

            $asset = $schedule->asset;
            if (! $asset || $asset->isDisposed()) {
                throw new RuntimeException(__('This asset has been disposed of, so it is no longer depreciated.'));
            }

            $category = $asset->category;
            $expense = $category?->depreciationAccount;
            $accumulated = $category?->accumulatedAccount;

            if (! $expense || ! $accumulated) {
                throw new RuntimeException(__('This asset category has no depreciation and accumulated-depreciation accounts configured.'));
            }

            $amount = round((float) $schedule->amount, 2);
            $entry = $this->postEntry(
                $schedule->period_date->toDateString(),
                __('Depreciation :period — :asset', [
                    'period' => $schedule->period_date->format('m/Y'),
                    'asset' => $asset->name,
                ]),
                self::REF_DEPRECIATION,
                $schedule->id,
                [
                    [$expense->id, $amount, 0, __('Depreciation expense')],
                    [$accumulated->id, 0, $amount, __('Accumulated depreciation')],
                ],
                $userId ?? auth()->id(),
            );

            $schedule->update(['is_posted' => true, 'journal_entry_id' => $entry->id]);

            AuditLog::log('depreciation_posted', DepreciationSchedule::class, $schedule->id, null, [
                'asset' => $asset->code, 'period' => $schedule->period_date->toDateString(),
                'amount' => $amount, 'entry' => $entry->entry_number,
            ]);

            return $entry;
        });
    }

    /**
     * Undo one posted period: post the mirror of its entry and put the period
     * back to pending, so it can be charged again (by itself or with the rest
     * of what is due).
     *
     * The reversal carries the original's date, so the month it charged is
     * the month it is taken out of; if that month is closed it is filed on
     * today instead. Refused once the asset is disposed of: the disposal was
     * worked out on the depreciation posted at the time.
     */
    public function reverse(DepreciationSchedule $schedule, ?string $reason = null, ?int $userId = null): JournalEntry
    {
        return DB::transaction(function () use ($schedule, $reason, $userId) {
            $schedule = DepreciationSchedule::whereKey($schedule->id)->lockForUpdate()->firstOrFail();

            if (! $schedule->is_posted) {
                throw new RuntimeException(__('That period is not posted, so there is nothing to reverse.'));
            }
            if ($schedule->asset?->isDisposed()) {
                throw new RuntimeException(__('This asset has been disposed of. Its depreciation can no longer be reversed.'));
            }

            $original = JournalEntry::with('lines')->whereKey($schedule->journal_entry_id)->lockForUpdate()->first();
            if (! $original) {
                throw new RuntimeException(__('The entry for this period is missing from the ledger.'));
            }
            if ($original->is_reversed) {
                throw new RuntimeException(__('This entry has already been reversed.'));
            }

            $reversal = $this->postReversal(
                $original,
                $original->entry_date->toDateString(),
                $this->reversalWords($original, $reason),
                $userId ?? auth()->id(),
            );

            $schedule->update(['is_posted' => false, 'journal_entry_id' => null]);

            AuditLog::log('depreciation_reversed', DepreciationSchedule::class, $schedule->id,
                ['is_posted' => true, 'entry' => $original->entry_number],
                ['is_posted' => false, 'reversal' => $reversal->entry_number, 'reason' => $reason]);

            return $reversal;
        });
    }

    /**
     * Post every period that has come due across all active assets.
     *
     * @return array{posted: int, errors: array<int, string>}
     */
    public function postDue(?string $asOf = null): array
    {
        $posted = 0;
        $errors = [];

        $due = DepreciationSchedule::due($asOf)
            ->whereHas('asset', fn ($q) => $q->where('status', 'active'))
            ->with('asset.category')
            ->orderBy('period_date')
            ->get();

        foreach ($due as $schedule) {
            try {
                $this->post($schedule);
                $posted++;
            } catch (RuntimeException $e) {
                $errors[] = ($schedule->asset?->name ?? '#'.$schedule->id).': '.\App\Support\Refusal::says($e);
            }
        }

        return ['posted' => $posted, 'errors' => $errors];
    }

    /**
     * Dispose of an asset, booking the gain or loss against book value.
     *
     * Proceeds above book value are a gain, below it a loss. Book value here is
     * net of POSTED depreciation only, so the entry agrees with the ledger
     * rather than with a schedule that may run ahead of it.
     *
     * Proceeds are paid into a cash box or bank: its book takes the money in
     * and the ledger debits the account it is linked to, so the book and the
     * ledger move together.
     */
    public function dispose(FixedAsset $asset, float $proceeds, string $date, ?string $note = null, ?int $paymentAccountId = null): JournalEntry
    {
        if ($asset->isDisposed()) {
            throw new RuntimeException(__('This asset has already been disposed of.'));
        }

        $date = Carbon::parse($date)->toDateString();
        $proceeds = round($proceeds, 2);

        if ($date < $asset->acquisition_date->toDateString()) {
            throw new RuntimeException(__('An asset cannot be disposed of before it was acquired (:date).', ['date' => format_date($asset->acquisition_date)]));
        }

        // Depreciation posted for a month after the disposal would be in the
        // book value the gain or loss is worked out on.
        $lastPosted = $asset->schedules()->where('is_posted', true)->max('period_date');
        if ($lastPosted && Carbon::parse($lastPosted)->gt(Carbon::parse($date)->endOfMonth())) {
            throw new RuntimeException(__('Depreciation is posted up to :date, after the disposal date. Reverse those months first, or date the disposal later.', ['date' => format_date($lastPosted)]));
        }

        $category = $asset->category;
        $assetAccount = $category?->assetAccount;
        $accumulatedAccount = $category?->accumulatedAccount;

        if (! $assetAccount || ! $accumulatedAccount) {
            throw new RuntimeException(__('This asset category has no asset and accumulated-depreciation accounts configured.'));
        }

        // The disposal takes the cost and the depreciation out of the ledger:
        // they must be there. An asset registered but never entered would
        // leave both accounts showing money the school never booked.
        // The asset's own posted entry settles it. Without one (an entry typed
        // by hand), the account must hold its cost beyond what the other
        // assets entered there account for: one bus never entered must not
        // be disposed of against another bus's cost.
        $ownEntry = JournalEntry::where('reference_type', self::REF_ASSET_ENTRY)->where('reference_id', $asset->id)
            ->where('is_reversed', false)->where('is_posted', true)->exists();
        $others = $ownEntry ? 0.0 : (float) FixedAsset::where('id', '!=', $asset->id)
            ->whereNotIn('status', ['disposed', 'written_off'])
            ->whereHas('category', fn ($q) => $q->where('asset_account_id', $assetAccount->id))
            ->whereIn('id', JournalEntry::where('reference_type', self::REF_ASSET_ENTRY)
                ->where('is_reversed', false)->where('is_posted', true)->select('reference_id'))
            ->sum('cost');
        $held = round((float) $assetAccount->postedBalance(null, $date) - $others, 2);
        if (! $ownEntry && $held + 0.005 < (float) $asset->cost) {
            throw new RuntimeException($others > 0
                ? __('The ledger\'s :account holds :held beyond the other assets entered there, less than this asset\'s cost (:cost). Post the asset\'s entry first (Prepare the entry, on its page), then dispose of it.', [
                    'account' => $assetAccount->account_code.' '.$assetAccount->account_name,
                    'held' => format_amount(max($held, 0)), 'cost' => format_amount((float) $asset->cost),
                ])
                : __('The ledger\'s :account holds :held, less than this asset\'s cost (:cost). Post the asset\'s entry first (Prepare the entry, on its page), then dispose of it.', [
                    'account' => $assetAccount->account_code.' '.$assetAccount->account_name,
                    'held' => format_amount($held), 'cost' => format_amount((float) $asset->cost),
                ]));
        }

        $bank = $paymentAccountId ? PaymentAccount::whereKey($paymentAccountId)->first() : null;
        if ($paymentAccountId && ! $bank) {
            throw new RuntimeException(__('That cash or bank account does not exist.'));
        }

        return DB::transaction(function () use ($asset, $proceeds, $date, $note, $assetAccount, $accumulatedAccount, $bank) {
            $asset = FixedAsset::whereKey($asset->id)->lockForUpdate()->firstOrFail();
            if ($asset->isDisposed()) {
                throw new RuntimeException(__('This asset has already been disposed of.'));
            }

            $accumulated = $asset->accumulatedDepreciation();
            $bookValue = $asset->bookValue();
            $result = round($proceeds - $bookValue, 2);

            // Clear the asset off the books at cost, along with what has been
            // depreciated against it; the proceeds come in; the difference is
            // the gain or loss.
            $lines = [];
            if ($accumulated > 0) {
                $lines[] = [$accumulatedAccount->id, $accumulated, 0, __('Accumulated depreciation removed')];
            }
            if ($proceeds > 0) {
                $cashId = PaymentAccount::ledgerAccountIdFor($bank?->id) ?? $this->proceedsAccount()->id;
                $lines[] = [$cashId, $proceeds, 0, __('Disposal proceeds')];
            }
            $lines[] = [$assetAccount->id, 0, round((float) $asset->cost, 2), __('Asset cost removed')];
            if (abs($result) >= 0.01) {
                $lines[] = $result > 0
                    ? [$this->gainAccount()->id, 0, $result, __('Gain on disposal')]
                    : [$this->lossAccount()->id, abs($result), 0, __('Loss on disposal')];
            }

            $entry = $this->postEntry($date, __('Disposal of :asset', ['asset' => $asset->name]),
                self::REF_DISPOSAL, $asset->id, $lines, auth()->id());

            if ($proceeds > 0 && $bank) {
                $this->accounts->credit(PaymentAccount::whereKey($bank->id)->lockForUpdate()->firstOrFail(), $proceeds, [
                    'transaction_date' => $date,
                    'title' => __('Disposal of :asset', ['asset' => $asset->name]),
                    'description' => $note,
                    'reference_type' => PaymentAccountTransaction::REF_ASSET_DISPOSAL,
                    'reference_id' => $asset->id,
                ]);
            }

            $asset->update([
                'status' => 'disposed',
                'disposal_date' => $date,
                'disposal_amount' => $proceeds,
                'disposal_note' => $note,
            ]);

            // Future periods are void once the asset is gone.
            $asset->schedules()->where('is_posted', false)->where('before_books', false)->delete();

            return $entry;
        });
    }

    /**
     * Straight line: the depreciable amount spread evenly, with rounding
     * absorbed by the final period so the total is exact.
     *
     * @return array<int, float>
     */
    private function straightLineAmounts(int $months, float $depreciable): array
    {
        $perMonth = floor($depreciable / $months * 100) / 100;
        $amounts = array_fill(0, $months, $perMonth);
        $amounts[$months - 1] = round($depreciable - $perMonth * ($months - 1), 2);

        return $amounts;
    }

    /**
     * Declining balance, switching to straight line when that becomes larger.
     *
     * Pure declining balance never reaches zero — it takes a percentage of an
     * ever-smaller base — so it would either leave the asset undepreciated or
     * need a huge catch-up charge in the final period, which is neither
     * front-loaded nor defensible. The standard treatment is to switch to
     * straight line over the REMAINING life once that gives the bigger charge.
     * The result stays front-loaded and still sums exactly to the depreciable
     * amount.
     *
     * @return array<int, float>
     */
    private function decliningAmounts(FixedAsset $asset, int $months, float $depreciable): array
    {
        $rate = (float) ($asset->declining_rate ?: (200 / max(1, $asset->useful_life_years)));
        $remaining = $depreciable;
        $amounts = [];

        for ($month = 0; $month < $months; $month++) {
            $monthsLeft = $months - $month;

            $declining = $remaining * ($rate / 100) / 12;
            $straightLine = $remaining / $monthsLeft;

            $amount = round(max($declining, $straightLine), 2);

            // Never take the asset below its salvage value, and let the final
            // period absorb whatever rounding has left behind.
            $amount = $monthsLeft === 1 ? round($remaining, 2) : min($amount, round($remaining, 2));

            $amounts[] = max(0, $amount);
            $remaining = round($remaining - $amount, 2);
        }

        return $amounts;
    }

    /** Where proceeds go when no cash box or bank is named (older callers). */
    private function proceedsAccount(): ChartOfAccount
    {
        return $this->accountLike(['571', '57', '521', '52'], __('Cash'));
    }

    /**
     * A gain on disposal: SYSCOHADA 82 (disposal proceeds, HAO) or 754 when
     * the chart has them, otherwise miscellaneous income.
     */
    private function gainAccount(): ChartOfAccount
    {
        return $this->accountLike(['82', '754', '758', '75'], __('Other Income'));
    }

    /**
     * A loss on disposal: SYSCOHADA 81 (book value of disposals, HAO) or 654
     * when the chart has them, otherwise miscellaneous expenses. Not the
     * depreciation expense account, which would overstate the year's
     * depreciation.
     */
    private function lossAccount(): ChartOfAccount
    {
        return $this->accountLike(['81', '654', '658', '65'], __('Miscellaneous Expenses'));
    }

    /**
     * The first active detail account whose code starts with one of $prefixes,
     * in the order given. Never a heading: money on a heading is invisible to
     * the reports that read detail accounts.
     *
     * @param  array<int, string>  $prefixes
     */
    private function accountLike(array $prefixes, string $label): ChartOfAccount
    {
        foreach ($prefixes as $prefix) {
            $account = ChartOfAccount::postable()
                ->where('account_code', 'like', $prefix.'%')
                ->orderBy('account_code')
                ->first();
            if ($account) {
                return $account;
            }
        }

        throw new RuntimeException(__('The :account account is missing from the chart of accounts.', ['account' => $label]));
    }
}
