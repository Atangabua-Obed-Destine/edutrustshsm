<?php

namespace App\Console\Commands;

use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\RunLog;
use App\Services\EdutrustPay\SettingsResolver;
use App\Support\Refusal;
use Illuminate\Console\Command;
use Throwable;

/**
 * Delivers whatever is waiting in the outbox.
 *
 * Runs often, does nothing when there is nothing to send, and is safe to run
 * while the network is down. This is the command that turns "a hotspot for
 * thirty seconds a day" into reliable monthly reporting.
 *
 * It also prepares again, later the same day, what the night could not, and
 * makes the daily check-in where the computer is off when that is due.
 */
class EdutrustPayFlush extends Command
{
    protected $signature = 'edutrustpay:flush
        {--limit= : Deliver at most this many items}
        {--retry-failed : Put permanently-failed items back in the queue after the cause has been fixed}';

    protected $description = 'Deliver queued EdutrustPay reports and heartbeats.';

    public function handle(OutboxService $outbox): int
    {
        if (app(SettingsResolver::class)->configured()->isEmpty()) {
            $this->comment('No branch has EdutrustPay reporting switched on; nothing to do.');

            return self::SUCCESS;
        }

        if ($this->option('retry-failed')) {
            $count = $outbox->retryProblems();

            $this->info("Requeued $count failed item(s).");
        }

        // What is ready goes first: the internet may be there for a minute only.
        $this->deliver($outbox);

        if (! $this->option('limit') && $this->prepareWhatIsLate()) {
            $this->deliver($outbox);
        }

        // After what was late, so that it tells how that went and what still waits.
        if (! $this->option('limit') && $this->checkInWhereItIsLate()) {
            $this->deliver($outbox);
        }

        // A failure that a later version of the same month has since replaced
        // needs nothing doing: the console already holds the newer one.
        $stuck = $outbox->problems();

        if ($stuck->isNotEmpty()) {
            // A permanently-failed report is a month the body will never see,
            // and it looks from their end exactly like this institution going
            // quiet. It must not sit here unnoticed.
            $this->warn($stuck->count()." item(s) have failed permanently and need attention:");

            foreach ($stuck->take(5) as $item) {
                $this->line(sprintf(
                    '  branch %d · %s seq %d — HTTP %s — %s',
                    $item->branch_id,
                    $item->period ?? $item->kind,
                    $item->sequence,
                    $item->last_status_code ?? 'no response',
                    mb_substr((string) $item->last_response, 0, 140)
                ));
            }
        }

        return self::SUCCESS;
    }

    private function deliver(OutboxService $outbox): void
    {
        $result = $outbox->flush($this->option('limit') ? (int) $this->option('limit') : null);

        $this->info($result['attempted'] === 0 ? 'Nothing due.' : sprintf(
            '%d attempted: %d delivered, %d deferred, %d failed.',
            $result['attempted'], $result['delivered'], $result['deferred'], $result['failed']
        ));
    }

    /**
     * Prepare again what could not be prepared last night, or was not because
     * the computer was off. This is the one job that runs all day, so it is the
     * one that notices.
     *
     * @return bool whether anything was prepared
     */
    private function prepareWhatIsLate(): bool
    {
        $due = RunLog::due(app(SettingsResolver::class)->configuredBranchIds());

        foreach ($due as [$branchId, $job]) {
            $this->line("Preparing again: $job, branch $branchId.");

            try {
                $this->call(RunLog::JOBS[$job], RunLog::NIGHTLY + ['--branch' => $branchId]);
            } catch (Throwable $e) {
                // One that cannot start must not stop the others, nor the delivery.
                $this->error(Refusal::says($e));
            }
        }

        return $due !== [];
    }

    /**
     * Without it, a school whose computer is off at half past five never checks
     * in, and only the check-in tells the body what could not be prepared.
     *
     * @return bool whether any branch was late
     */
    private function checkInWhereItIsLate(): bool
    {
        $due = RunLog::checkInsDue(app(SettingsResolver::class)->configuredBranchIds());

        foreach ($due as $branchId) {
            try {
                $this->call('edutrustpay:heartbeat', ['--branch' => $branchId]);
            } catch (Throwable $e) {
                $this->error(Refusal::says($e));
            }
        }

        return $due !== [];
    }
}
