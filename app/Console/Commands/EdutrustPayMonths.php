<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\EdutrustPayOutbox;
use App\Services\EdutrustPay\CannotSend;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\EdutrustPay\ReceiptsTypedAgain;
use App\Services\EdutrustPay\RecordsBehind;
use App\Services\EdutrustPay\ReportingMonths;
use App\Services\EdutrustPay\RunLog;
use App\Services\EdutrustPay\SettingsResolver;
use App\Support\Refusal;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * What the three nightly jobs do alike: for each branch, prepare each month,
 * compare it with what the console already has, and queue it if it changed.
 *
 *   - A month already delivered goes again only when its content changed, at the
 *     next sequence, where the console keeps both versions.
 *   - A month whose records are no longer here is left as it was sent.
 *   - How it went is kept for the settings page and the check-in (RunLog).
 */
abstract class EdutrustPayMonths extends Command
{
    protected OutboxService $outbox;

    /** 'report', 'daybook' or 'budget_sheet', as in the outbox. */
    abstract protected function kind(): string;

    /** @return array<string, mixed>|null the document for the month, null when there is none to send */
    abstract protected function document(int $branchId, string $period): ?array;

    /** @param  array<string, mixed>  $document */
    abstract protected function changed(EdutrustPayOutbox $sent, array $document): bool;

    /** @return array<int, string> why the console would not accept it */
    abstract protected function errorsIn(array $document): array;

    /** @return array<int, string> */
    abstract protected function headings(): array;

    /** @return array<int, string|int> the document in the columns of headings(), after branch and month */
    abstract protected function figures(array $document): array;

    public function handle(OutboxService $outbox): int
    {
        $this->outbox = $outbox;
        $branches = $this->branches();

        if ($branches->isEmpty()) {
            $this->error('No branch has EdutrustPay reporting switched on. Configure one under Settings → EdutrustPay Reporting.');

            return self::FAILURE;
        }

        $rows = [];
        $failed = false;

        foreach ($branches as $branch) {
            // A single month asked for by hand says nothing about the nightly job.
            $run = $this->argument('period') || $this->option('dry-run') ? null : RunLog::start((int) $branch->id, $this->kind());
            $problems = [];
            $quiet = ['unchanged' => [], 'none' => []];
            ReceiptsTypedAgain::keep();

            try {
                foreach ($this->months((int) $branch->id) as $period) {
                    try {
                        [$state, $document] = $this->month($branch, $period);
                    } catch (Throwable $e) {
                        $this->error("  {$branch->name} $period: ".Refusal::says($e));
                        $problems[] = ['period' => $period, 'reason' => RunLog::reason($e), 'detail' => Refusal::says($e)];

                        // The same for every month, so said once.
                        if ($e instanceof CannotSend && $e->reason === 'several_branches') {
                            break;
                        }

                        continue;
                    }

                    if (isset($quiet[$state])) {
                        $quiet[$state][] = $period;
                    } else {
                        $rows[] = [$branch->name, $period, ...$this->figures($document), $state];
                    }
                }
            } catch (Throwable $e) {
                $this->error("  {$branch->name}: ".Refusal::says($e));
                $problems[] = ['period' => null, 'reason' => RunLog::reason($e), 'detail' => Refusal::says($e)];
            } finally {
                ReceiptsTypedAgain::forget();
            }

            if ($run) {
                RunLog::finish($run, $problems);
            }

            $failed = $failed || $problems !== [];
            $this->sayQuiet($branch, $quiet);
        }

        if ($rows !== []) {
            $this->table(['Branch', 'Month', ...$this->headings(), 'Outbox'], $rows);
        }

        $this->afterwards();

        if ($this->option('dry-run')) {
            $this->comment('Nothing was queued.');
        } elseif ($rows !== [] && ! $this->option('send')) {
            $this->comment('Queued. Delivery happens on the next `edutrustpay:flush`.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{string, ?array<string, mixed>} what became of the month, and the document
     */
    private function month(Branch $branch, string $period): array
    {
        $branchId = (int) $branch->id;
        $forced = $this->hasOption('sequence') && $this->option('sequence') ? (int) $this->option('sequence') : null;
        $latest = $forced ? null : $this->outbox->latest($branchId, $this->kind(), $period);
        $document = $this->document($branchId, $period);

        if ($document === null) {
            return ['none', null];
        }

        if ($latest && ! $this->option('allow-empty')) {
            $before = (array) json_decode($latest->payload, true);

            if ($nameless = RecordsBehind::entriesOfNoBranch($branchId, $this->kind(), $period, $before, $document)) {
                throw new CannotSend('no_branch', 'these entries of the books name no branch, so what was sent before is left as it is: '.PeriodReportBuilder::few($nameless).'. Give them their branch.');
            }

            if (RecordsBehind::gone($branchId, $this->kind(), $period, $before, $document)) {
                throw new CannotSend('data_gone', 'the records it was made from are no longer in this system, so what was sent before is left as it is. If they were removed on purpose, run this again with --allow-empty.');
            }

            if ($this->changed($latest, $document) && RecordsBehind::booksGone($branchId, $this->kind(), $period, $document)) {
                throw new CannotSend('data_gone', 'the accounting entries it leans on are no longer in this system, so what was sent before is left as it is. If they were removed on purpose, send the report of their months again with --allow-empty.');
            }
        }

        $document['sequence'] = $forced ?? $latest?->sequence ?? 1;

        // A month already delivered is sent again only if it changed.
        if ($latest?->isDelivered()) {
            if (! $this->changed($latest, $document)) {
                return ['unchanged', $document];
            }

            $document['sequence'] = $latest->sequence + 1;
        }

        // Checked before it is queued: a fault found here is a line on this
        // screen, found at the far end it is a round trip over a hotspot and a
        // refusal nobody here sees.
        if ($errors = $this->errorsIn($document)) {
            throw new CannotSend('invalid', 'is not valid: '.implode('; ', array_slice($errors, 0, 3)));
        }

        if ($this->option('dry-run')) {
            return ['not queued', $document];
        }

        $queued = $this->outbox->enqueue($branchId, $document, $this->kind());

        if ($this->option('send')) {
            $this->outbox->deliver($queued);
            $queued = $this->outbox->latest($branchId, $this->kind(), $period);
        }

        return [$queued->status, $document];
    }

    /** @return Collection<int, Branch> */
    private function branches(): Collection
    {
        return Branch::query()
            ->whereIn('id', app(SettingsResolver::class)->configuredBranchIds())
            ->when($this->option('branch'), fn ($q) => $q->where('id', (int) $this->option('branch')))
            ->get();
    }

    /**
     * One month when it is named, else every month worth looking at. Ends at
     * the last COMPLETE month unless --to-date asks for the one in progress too.
     * That month goes out provisional, and a change files it again at the next
     * sequence.
     *
     * @return array<int, string>
     */
    private function months(int $branchId): array
    {
        if ($period = $this->argument('period')) {
            return [$period];
        }

        return ReportingMonths::forJob($branchId, $this->kind(), (int) ($this->option('months') ?: 1), (bool) $this->option('to-date'));
    }

    /** Most nights most months are the same: one line for them, not one each. */
    private function sayQuiet(Branch $branch, array $quiet): void
    {
        if ($quiet['unchanged'] !== []) {
            $this->line("{$branch->name}: ".count($quiet['unchanged']).' month(s) unchanged since they were sent: '.self::span($quiet['unchanged']).'.');
        }

        if ($quiet['none'] !== []) {
            $this->line("{$branch->name}: ".$this->sayNone().' '.self::span($quiet['none']).'.');
        }
    }

    protected function sayNone(): string
    {
        return 'nothing to send for';
    }

    /** @param  non-empty-list<string>  $months */
    private static function span(array $months): string
    {
        return count($months) > 3 ? $months[0].' to '.end($months) : implode(', ', $months);
    }

    protected function afterwards(): void
    {
    }
}
