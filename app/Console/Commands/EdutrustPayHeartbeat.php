<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\EdutrustPayOutbox;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\RunLog;
use App\Services\EdutrustPay\SettingsResolver;
use Illuminate\Console\Command;

/**
 * Says "still here" for each branch when there is nothing to report.
 *
 * Without this, a quiet month and a dead school office look identical from the
 * console — and only one of them needs somebody to drive out and look. This is
 * what makes silence mean something.
 */
class EdutrustPayHeartbeat extends Command
{
    protected $signature = 'edutrustpay:heartbeat
        {--branch= : Only this branch id}
        {--send : Deliver immediately rather than queueing}';

    protected $description = 'Tell EdutrustPay each branch is alive.';

    public function handle(OutboxService $outbox): int
    {
        $configured = app(SettingsResolver::class)->configuredBranchIds();

        if ($configured === []) {
            $this->comment('No branch has EdutrustPay reporting switched on; nothing to do.');

            return self::SUCCESS;
        }

        $branches = Branch::whereIn('id', $configured)
            ->when($this->option('branch'), fn ($q) => $q->where('id', (int) $this->option('branch')))
            ->get();

        foreach ($branches as $branch) {
            $pending = EdutrustPayOutbox::where('branch_id', $branch->id)
                ->where('status', EdutrustPayOutbox::PENDING)->count();

            // Refused, and not replaced since by a version that went through:
            // the same count as on the settings page. The check-in itself is
            // about to be written again, so an old one does not count.
            $failed = $outbox->problems((int) $branch->id)->where('kind', '!=', 'heartbeat')->count();

            $item = $outbox->enqueue((int) $branch->id, [
                // Reporting the outbox state, and what could not be prepared, lets
                // the body tell the difference between a school that has stopped
                // and one that is trying and failing.
                'note' => RunLog::note((int) $branch->id, $failed),
                'pending_reports' => $pending,
                'failed_reports' => $failed,
                'client_version' => \EdutrustPay\Contract\ContractVersion::CURRENT,
                // How the school's backups stand, for the list of all schools.
                'backup' => rescue(fn () => app(\App\Services\Backup\CloudCopy::class)->report(), null, false),
                'period' => null,
                'sequence' => 1,
            ], 'heartbeat');
            RunLog::checkedIn((int) $branch->id);

            $outcome = $this->option('send') ? $outbox->deliver($item) : 'queued';

            $this->line("{$branch->name}: heartbeat $outcome.");
        }

        return self::SUCCESS;
    }
}
