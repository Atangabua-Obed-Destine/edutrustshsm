<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\SettingsResolver;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\EdutrustPay\ReportingMonths;
use Carbon\Carbon;
use App\Models\EdutrustPayOutbox;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Fingerprint;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\Validator;
use Illuminate\Console\Command;

/**
 * Builds each branch's monthly report and queues it for delivery.
 *
 * One report per branch, because a branch is a separate school with its own
 * credentials on the platform. Reporting them together would combine separate
 * schools' money into a figure that describes neither.
 */
class EdutrustPayReport extends Command
{
    protected $signature = 'edutrustpay:report
        {period? : Calendar month YYYY-MM. Defaults to last month.}
        {--branch= : Only this branch id}
        {--months= : The last N complete months, oldest first}
        {--sequence= : Force a sequence. Normally worked out: unchanged months are skipped, changed ones refiled}
        {--status= : Force provisional or final}
        {--to-date : Also the month in progress, up to today, filed provisional and refiled as it changes}
        {--dry-run : Build and show the figures without queueing}
        {--send : Attempt delivery immediately}';

    protected $description = 'Build the monthly EdutrustPay report for each branch and queue it.';

    public function handle(PeriodReportBuilder $builder, OutboxService $outbox, Validator $validator): int
    {
        if (! $this->option('dry-run') && app(SettingsResolver::class)->configured()->isEmpty()) {
            $this->error('No branch has EdutrustPay reporting switched on. Configure one under Settings → EdutrustPay Reporting.');

            return self::FAILURE;
        }

        $branches = $this->branches();

        if ($branches->isEmpty()) {
            $this->error('No branch has EdutrustPay credentials. Each branch is a separate institution — see config/edutrustpay.php.');

            return self::FAILURE;
        }

        $rows = [];
        $failed = 0;

        foreach ($branches as $branch) {
            foreach ($this->periods() as $period) {
                try {
                    $forced = $this->option('sequence') ? (int) $this->option('sequence') : null;
                    $latest = $forced ? null : $outbox->latestFor((int) $branch->id, $period);
                    $payload = $builder->build((int) $branch->id, $period, $forced ?? $latest?->sequence ?? 1, $this->option('status') ?: null);

                    // A month already delivered is refiled only if it changed.
                    if ($latest?->status === EdutrustPayOutbox::DELIVERED) {
                        if (! Fingerprint::needsRefiling($latest->payload, $payload)) {
                            $rows[] = [$branch->name, $period, $payload['status'], '—', '—', '—', '—', 'unchanged'];

                            continue;
                        }

                        $payload = $builder->build((int) $branch->id, $period, $latest->sequence + 1, $this->option('status') ?: null);
                    }
                } catch (\Throwable $e) {
                    $this->error("  {$branch->name} $period — ".\App\Support\Refusal::says($e));
                    $failed++;

                    continue;
                }

                // Validate before queueing: a malformed report found here is a
                // line on this screen, found at the far end it is a round trip
                // over a hotspot and a rejection nobody here sees.
                $result = $validator->validate($payload);

                if (! $result['valid']) {
                    $this->error("  {$branch->name} $period is not valid: ".implode('; ', $result['errors']));
                    $failed++;

                    continue;
                }

                $queued = $this->option('dry-run') ? null : $outbox->enqueue((int) $branch->id, $payload);

                if ($queued && $this->option('send')) {
                    $outbox->deliver($queued);
                    $queued = $outbox->latestFor((int) $branch->id, $period);
                }

                $operational = $payload['operational'] ?? [];

                $rows[] = [
                    $branch->name,
                    $period,
                    $payload['status'],
                    $operational['enrolment'] ?? '—',
                    isset($operational['expected_fees']) ? $this->amount($operational['expected_fees']) : '—',
                    isset($operational['collected']) ? $this->amount($operational['collected']) : '—',
                    isset($operational['collection_rate']) ? round((float) $operational['collection_rate'] * 100).'%' : '—',
                    $queued?->status ?? 'not queued',
                ];
            }
        }

        $this->table(
            ['Branch', 'Period', 'Status', 'Students', 'Billed', 'Collected', 'Rate', 'Outbox'],
            $rows
        );

        $this->reportWhatIsMissing();

        if ($this->option('dry-run')) {
            $this->comment('Nothing was queued.');
        } elseif (! $this->option('send')) {
            $this->comment('Queued. Delivery happens on the next `edutrustpay:flush`.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return \Illuminate\Support\Collection<int, Branch>
     */
    private function branches()
    {
        $configured = app(SettingsResolver::class)->configuredBranchIds();

        return Branch::query()
            ->whereIn('id', $configured)
            ->when($this->option('branch'), fn ($q) => $q->where('id', (int) $this->option('branch')))
            ->get();
    }

    /**
     * @return array<int, string>
     */
    private function periods(): array
    {
        if ($period = $this->argument('period')) {
            return [$period];
        }

        // Ends at the last COMPLETE month unless --to-date asks for the one in
        // progress too. That month goes out provisional, and a change refiles
        // it at the next sequence (a 409 from the console is refiled the same
        // way), so a half-finished month no longer conflicts when it ends.
        return ReportingMonths::recent((int) ($this->option('months') ?: 1), (bool) $this->option('to-date'));
    }

    private function amount(string $value): string
    {
        return number_format((float) Money::of($value)->value(), 0, '.', ' ');
    }

    /**
     * Say plainly what is not being reported and why.
     *
     * Somebody looking at the console will see "not yet reporting" against these
     * and should be able to find out why from this end without guessing.
     */
    private function reportWhatIsMissing(): void
    {
        $missing = array_diff(Capability::all(), (array) config('edutrustpay.capabilities', []));

        if ($missing === []) {
            return;
        }

        $this->newLine();
        $this->line('<comment>Not declared:</comment> '.implode(', ', $missing));
        $this->line('These show on the console as "doesn\'t send this" rather than as zero, which is the intent.');

        if (in_array('ledger', $missing, true)) {
            $this->line('  ledger, integrity — journal_entries is empty here. The chart of accounts is seeded');
            $this->line('    and the observers are wired, but nothing has been posted, so there is no ledger');
            $this->line('    to summarise. This is the largest gap and the one worth closing first.');
        }
    }
}
