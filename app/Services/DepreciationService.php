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

        $amounts = $asset->method === 'declining'
            ? $this->decliningAmounts($asset, $months, $depreciable)
            : $this->straightLineAmounts($months, $depreciable);

        return DB::transaction(function () use ($asset, $amounts) {
            $asset->schedules()->delete();

            $accumulated = 0.0;
            $start = $asset->acquisition_date->copy()->endOfMonth();

            foreach ($amounts as $index => $amount) {
                $accumulated = round($accumulated + $amount, 2);

                $asset->schedules()->create([
                    'period_number' => $index + 1,
                    'period_date' => $start->copy()->addMonthsNoOverflow($index)->endOfMonth()->toDateString(),
                    'amount' => $amount,
                    'accumulated' => $accumulated,
                    'book_value' => round((float) $asset->cost - $accumulated, 2),
                ]);
            }

            return count($amounts);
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
                __('Reversal of :number', ['number' => $original->entry_number]).': '.$original->description
                    .($reason ? ' ('.trim($reason).')' : ''),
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
                $errors[] = ($schedule->asset?->name ?? '#'.$schedule->id).': '.$e->getMessage();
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
            $asset->schedules()->where('is_posted', false)->delete();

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
