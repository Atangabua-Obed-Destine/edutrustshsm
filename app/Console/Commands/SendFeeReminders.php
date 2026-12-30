<?php

namespace App\Console\Commands;

use App\Mail\FeeReminder;
use App\Models\Guardian;
use App\Models\StudentFee;
use App\Support\HouseWords;
use App\Support\LevelContext;
use App\Support\LevelOfRecord;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Chases outstanding school fees by email.
 *
 * The system had complete fee, discount, fine and payment-plan modules and no
 * way at all to tell a parent they owed anything — every reminder was a phone
 * call or a letter sent home with the student.
 *
 * One message per guardian covering every child, not one per fee: a parent with
 * three children should get one letter with three balances.
 */
class SendFeeReminders extends Command
{
    protected $signature = 'fees:remind
        {--days-overdue=0 : Only fees at least this many days past their due date}
        {--min-interval=7 : Days to leave before chasing the same fee again}
        {--dry-run : Report who would be written to without sending anything}';

    protected $description = 'Email guardians about outstanding school fees';

    public function handle(): int
    {
        if (! setting('fees.reminders_enabled', true)) {
            $this->comment('Fee reminders are switched off in settings.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        // Written to a log file, a reminder was still counted as sent, and
        // the fee left alone for a week (round 4, P7).
        if (! $dryRun && ($why = \App\Support\SchoolMail::problem())) {
            $this->error($why.' '.__('Nobody was reminded.'));

            return self::FAILURE;
        }
        $cutoff = now()->subDays((int) $this->option('days-overdue'))->endOfDay();
        $interval = now()->subDays((int) $this->option('min-interval'));

        $fees = StudentFee::query()
            ->where('balance', '>', 0.005)
            // Due by the class's days, or by those of the family's own plan.
            ->where(fn ($q) => $q->whereDate('due_date', '<=', $cutoff)->orWhereHas('paymentPlan', fn ($p) => $p->where('status', 'active')))
            // Not chased recently. A daily schedule would otherwise mail the
            // same parent every morning until they paid.
            ->where(fn ($q) => $q->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', $interval))
            ->with([
                'enrollment.student.guardian',
                'feeCategory:id,name',
                'paymentPlan.installments',
            ])
            ->get()
            ->filter(fn (StudentFee $fee) => $this->due($fee, $cutoff)->isNotEmpty())
            ->values();

        if ($fees->isEmpty()) {
            $this->info('Nothing outstanding to chase.');

            return self::SUCCESS;
        }

        $byGuardian = $fees->groupBy(fn (StudentFee $fee) => $fee->enrollment?->student?->guardian_id);

        $sent = 0;
        $noEmail = 0;
        $failed = 0;
        $inARow = 0;
        $orphaned = 0;

        foreach ($byGuardian as $guardianId => $guardianFees) {
            if (! $guardianId) {
                // A fee whose student has no guardian record cannot be chased;
                // say so rather than dropping it silently.
                $orphaned += $guardianFees->count();

                continue;
            }

            $guardian = Guardian::find($guardianId);

            if (! $guardian?->primary_email) {
                $noEmail += $guardianFees->count();

                continue;
            }

            $lines = $this->lines($guardianFees, $cutoff);

            $this->line(sprintf(
                '%s%s — %d fee(s), %s outstanding',
                $dryRun ? '[dry-run] ' : '',
                $guardian->primary_email,
                $lines->count(),
                number_format($lines->sum('balance'), 0, '.', ' ')
            ));

            if (! $dryRun) {
                try {
                    // A pupil of the primary school, a student of the secondary.
                    LevelContext::followRecord(LevelOfRecord::ofAll($guardianFees));
                    HouseWords::tune();
                    Mail::to($guardian->primary_email)->send(FeeReminder::for($guardian, $lines));
                } catch (\Throwable $e) {
                    // The next family is still written to; this one is
                    // picked up on the next run.
                    \Illuminate\Support\Facades\Log::warning('Fee reminder failed', ['guardian_id' => $guardian->id, 'error' => $e->getMessage()]);
                    $failed++;
                    // Fifteen seconds a family with the internet down: an hour
                    // of waiting for a school of three hundred.
                    if (++$inARow === 3) {
                        $this->error('Three in a row could not be written to: the mail server is not answering. The rest wait for the next run.');
                        break;
                    }

                    continue;
                }
                $inARow = 0;

                // Stamped only once it has left.
                StudentFee::whereIn('id', $guardianFees->pluck('id'))
                    ->update(['last_reminded_at' => now()]);
            }

            $sent++;
        }

        $this->newLine();
        $this->info($dryRun
            ? "{$sent} guardian(s) would be emailed."
            : "{$sent} guardian(s) emailed.");

        if ($noEmail > 0) {
            $this->warn("{$noEmail} fee(s) skipped: the guardian has no email address on file.");
        }

        if ($orphaned > 0) {
            $this->warn("{$orphaned} fee(s) skipped: the student has no guardian record.");
        }

        if ($failed > 0) {
            $this->error("{$failed} guardian(s) could not be written to: the reason is in the log. They are tried again on the next run.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** The parts of a fee that should have been paid by now. */
    private function due(StudentFee $fee, \Carbon\CarbonInterface $cutoff): Collection
    {
        return collect($fee->unpaidParts())->filter(fn ($part) => $part['due'] && $part['due']->lte($cutoff))->values();
    }

    /**
     * A line a fee, for what is due of it: the rest of the year's fee is not
     * asked for before its day.
     *
     * @param  Collection<int, StudentFee>  $fees
     * @return Collection<int, object>
     */
    private function lines(Collection $fees, \Carbon\CarbonInterface $cutoff): Collection
    {
        return $fees->map(fn (StudentFee $fee) => (object) [
            'student' => $fee->enrollment?->student?->full_name ?? '—',
            'category' => $fee->feeCategory?->name ?? __('School fees'),
            'due_date' => $this->due($fee, $cutoff)[0]['due']->format('d/m/Y'),
            'balance' => (float) $this->due($fee, $cutoff)->sum('amount'),
        ])->values();
    }
}
