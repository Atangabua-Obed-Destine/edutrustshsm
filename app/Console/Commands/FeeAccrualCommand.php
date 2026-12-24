<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\Accounting\FeeAccrual;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Switch fees to accrual, or back: what pupils owe goes on 411.
 *
 *   php artisan fees:accrual --status    what --enable would change (nothing is written)
 *   php artisan fees:accrual --enable    switch on (asks first; take a database backup)
 *   php artisan fees:accrual --disable   switch off and put everything back
 *
 * Enabling, in one transaction, so the ledger is never half-switched:
 *   1. every billable fee is billed: Dr 411 / Cr its category's fee income,
 *      dated on the day the fee was assigned (today when that month is closed);
 *   2. every receipt and credit used already posted on a billed fee is
 *      reversed and posted again to settle 411 instead of crediting income
 *      (TransactionAutoMapService; nothing is deleted, the cash side stays);
 *   3. 411 is checked against what the billed fees still ask.
 * Disabling reverses the billings and moves those postings back to income.
 *
 * Both are idempotent: run again, they find nothing left to do. If any fee
 * cannot be billed (its category has no fee income account mapped) nothing
 * is changed, and the fees are listed.
 */
class FeeAccrualCommand extends Command
{
    protected $signature = 'fees:accrual
        {--status : Show what --enable would change, without changing anything (the default)}
        {--enable : Switch fees to accrual and bring every fee and receipt into line}
        {--disable : Switch accrual off: reverse the billings and repost receipts to income}
        {--force : Do not ask for confirmation}';

    protected $description = 'Fees on accrual: bill fees to 411 when assigned, and let receipts settle 411.';

    public function handle(FeeAccrual $accrual): int
    {
        if ($this->option('enable') && $this->option('disable')) {
            $this->error('Choose --enable or --disable, not both.');

            return self::INVALID;
        }

        $was = FeeAccrual::enabled();
        $target = ! $this->option('disable');
        $write = $this->option('enable') || $this->option('disable');

        $this->line(sprintf('Fees on accrual are %s.', $was ? 'ON' : 'OFF'));

        if ($write && ! $this->option('force')
            && ! $this->confirm(($target ? 'Switch fees to accrual' : 'Switch accrual off').' and repost every receipt on a billed fee? Take a database backup first.')) {
            $this->line('Nothing was changed.');

            return self::SUCCESS;
        }

        DB::beginTransaction();
        try {
            $result = $this->switchTo($accrual, $target);
        } catch (\Throwable $e) {
            DB::rollBack();
            Setting::forget();
            $this->error('Stopped, nothing was changed: '.$e->getMessage());

            return self::FAILURE;
        }

        $problems = array_merge($result['billing']['problems'], $result['settle']['problems']);
        $refused = $write && $problems !== [];

        if ($write && ! $refused) {
            AuditLog::log($target ? 'fee_accrual_enabled' : 'fee_accrual_disabled', 'fee_accrual', null, ['enabled' => $was], [
                'enabled' => $target,
                'billing' => array_diff_key($result['billing'], ['problems' => 1]),
                'reposted' => $result['settle']['reposted'],
                'tie_out' => $result['tie']['difference'],
            ]);
            DB::commit();
        } else {
            DB::rollBack();
        }
        Setting::forget();

        $this->report($result, $target);

        foreach ($problems as $problem) {
            $this->warn('  '.$problem);
        }

        if ($refused) {
            $this->error('Stopped, nothing was changed: map an income account for these fee categories (Account mappings), then run it again.');

            return self::FAILURE;
        }

        $this->info(match (true) {
            ! $write => sprintf('Dry run: nothing was changed. Run with --%s to do it.', $target ? 'enable' : 'disable'),
            $target => 'Fees are on accrual.',
            default => 'Fees are no longer on accrual.',
        });

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function switchTo(FeeAccrual $accrual, bool $on): array
    {
        $before = ['income' => $this->income(), 'receivable' => $accrual->tieOut()['total_ledger']];

        FeeAccrual::setEnabled($on);

        // On: bill first, then move receipts onto 411. Off: the same, which
        // moves receipts back to income and reverses every billing.
        $billing = $accrual->syncAll();
        $settle = $accrual->resettle();

        return [
            'billing' => $billing,
            'settle' => $settle,
            'billed' => round((float) DB::table('fee_billing_postings')->where('status', 'active')->sum('amount'), 2),
            'live' => (int) DB::table('fee_billing_postings')->where('status', 'active')->count(),
            'tie' => $accrual->tieOut(),
            'income_change' => round($this->income() - $before['income'], 2),
            'receivable_before' => $before['receivable'],
        ];
    }

    private function report(array $r, bool $on): void
    {
        $n = fn (float $v) => number_format($v, 0, ',', ' ');
        $b = $r['billing'];
        $tie = $r['tie'];

        $this->table(['Step', 'Result'], [
            ['Fees billed to 411', sprintf('%d billed, %d re-billed, %d reversed, %d unchanged', $b['posted'], $b['reposted'], $b['reversed'], $b['unchanged'])],
            ['Live billings', sprintf('%d fees, %s', $r['live'], $n($r['billed']))],
            [$on ? 'Receipts and credit used moved to settle 411' : 'Receipts and credit used moved back to income', sprintf('%d (%s)', $r['settle']['reposted'], $n($r['settle']['amount']))],
            ['Income recognised (class 7), change', ($r['income_change'] > 0 ? '+' : '').$n($r['income_change'])],
            ['411 balance', sprintf('%s before, %s after', $n($r['receivable_before']), $n($tie['total_ledger']))],
            ['411 from billing, receipts and credit used', $on
                ? sprintf('%s in the books, %s owed on billed fees (%s billed - %s settled): %s', $n($tie['ledger']), $n($tie['expected']), $n($tie['billed']), $n($tie['settled']),
                    $tie['agrees'] ? 'AGREE' : 'DIFFER by '.$n($tie['difference']))
                : sprintf('%s in the books (should be 0 with accrual off)', $n($tie['ledger']))],
            ['411 otherwise (opening entry, arrears)', sprintf('%s in the books, %s still owed from recorded past years: %s', $n($tie['arrears']['ledger']), $n($tie['arrears']['expected']),
                $tie['arrears']['agrees'] ? 'agree' : 'differ by '.$n($tie['arrears']['difference']).' (the opening entry is typed by hand: check it)')],
        ]);
    }

    /** Income recognised in the books: class 7, credit minus debit. */
    private function income(): float
    {
        return round((float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')->where('a.account_code', 'like', '7%')
            ->selectRaw('COALESCE(SUM(l.credit) - SUM(l.debit), 0) as n')->value('n'), 2);
    }
}
