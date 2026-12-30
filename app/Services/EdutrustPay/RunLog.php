<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use App\Models\EdutrustPayRun;
use Carbon\Carbon;
use PDOException;
use Throwable;

/**
 * How the three jobs that prepare the reports last went, per branch, and when
 * one is to be tried again.
 *
 * The jobs run at night and their output is read by nobody. What went wrong is
 * kept as a code, not as the message: the message can be SQL, the code has
 * plain words for the bursar here and for the body on the console.
 */
final class RunLog
{
    /** What is prepared => the command that prepares it. */
    public const JOBS = [
        'report' => 'edutrustpay:report',
        'daybook' => 'edutrustpay:daybook',
        'budget_sheet' => 'edutrustpay:budget-sheet',
    ];

    /** The daily check-in, kept beside them: only when it was last made. */
    private const CHECK_IN = 'check_in';

    /** The months each nightly run covers, on top of every month already sent. */
    public const NIGHTLY = ['--months' => 3, '--to-date' => true];

    /** Reasons that will be the same in an hour: only the nightly run tries these again. */
    private const SAME_IN_AN_HOUR = ['several_branches', 'data_gone', 'no_branch', 'invalid'];

    private const TRIES_A_DAY = 4;

    /** Just under the hour between two deliveries. */
    private const TRY_AGAIN_AFTER_MINUTES = 55;

    /** Characters of the check-in's note. */
    private const NOTE_AT_MOST = 255;

    /** A nightly job not seen for this long was missed: the computer was off. */
    private const MISSED_AFTER_HOURS = 25;

    /** Written before the work, so a run cut short is known to have been. */
    public static function start(int $branchId, string $job): EdutrustPayRun
    {
        $run = EdutrustPayRun::firstOrNew(['branch_id' => $branchId, 'job' => $job]);

        $run->fill([
            'ok' => false,
            'problem' => 'unfinished',
            'months' => null,
            'detail' => null,
            'tries' => $run->last_run_at?->isToday() ? $run->tries + 1 : 1,
            'last_run_at' => now(),
            'failed_since' => $run->failed_since ?? now(),
        ])->save();

        return $run;
    }

    /**
     * @param  list<array{period: ?string, reason: string, detail: string}>  $problems
     */
    public static function finish(EdutrustPayRun $run, array $problems): void
    {
        if ($problems === []) {
            $run->fill([
                'ok' => true, 'problem' => null, 'months' => null, 'detail' => null,
                'tries' => 0, 'last_ok_at' => now(), 'failed_since' => null,
            ])->save();

            return;
        }

        // One that may pass is named first: it decides whether to try again today.
        usort($problems, fn (array $a, array $b) => in_array($a['reason'], self::SAME_IN_AN_HOUR, true) <=> in_array($b['reason'], self::SAME_IN_AN_HOUR, true));

        $first = $problems[0]['reason'];
        $same = array_filter($problems, fn (array $p) => $p['reason'] === $first && $p['period'] !== null);

        $run->fill([
            'ok' => false,
            'problem' => $first,
            'months' => mb_substr(implode(',', array_column($same, 'period')), 0, 255) ?: null,
            'detail' => mb_substr($problems[0]['detail'], 0, 1000),
        ])->save();
    }

    public static function reason(Throwable $e): string
    {
        return match (true) {
            $e instanceof CannotSend => $e->reason,
            $e instanceof PDOException => 'database',
            default => 'unexpected',
        };
    }

    /**
     * The jobs to run again now: failed at least an hour ago for a reason that
     * may have passed, or not run since the night before last.
     *
     * A branch seen here for the first time is only written down. Nothing runs
     * for it until a night has gone by, so a delivery stays a delivery.
     *
     * @param  array<int, int>  $branchIds
     * @return list<array{int, string}> branch, job
     */
    public static function due(array $branchIds): array
    {
        $due = [];

        foreach ($branchIds as $branchId) {
            foreach (array_keys(self::JOBS) as $job) {
                $run = EdutrustPayRun::firstOrCreate(['branch_id' => $branchId, 'job' => $job]);

                if (! $run->wasRecentlyCreated && self::isDue($run)) {
                    $due[] = [$branchId, $job];
                }
            }
        }

        return $due;
    }

    public static function checkedIn(int $branchId): void
    {
        EdutrustPayRun::updateOrCreate(['branch_id' => $branchId, 'job' => self::CHECK_IN], ['ok' => true, 'last_run_at' => now()]);
    }

    /**
     * The branches that have made no check-in today, once it is six: the computer
     * was off at half past five. By the hour of the day and not by the hours gone
     * by, or it would come later every day, and on some days not at all. A new
     * branch is written down first, as in due(), unless the console has heard
     * from it before.
     *
     * @param  array<int, int>  $branchIds
     * @return list<int>
     */
    public static function checkInsDue(array $branchIds): array
    {
        if (now()->lt(today()->setTime(6, 0))) {
            return [];
        }

        return array_values(array_filter($branchIds, function (int $branchId) {
            $run = EdutrustPayRun::firstOrCreate(['branch_id' => $branchId, 'job' => self::CHECK_IN], [
                'last_run_at' => EdutrustPayOutbox::where('branch_id', $branchId)->where('kind', 'heartbeat')->max('delivered_at'),
            ]);

            return ($run->last_run_at ?? $run->created_at)->lt(today()->setTime(5, 30));
        }));
    }

    private static function isDue(EdutrustPayRun $run): bool
    {
        $last = $run->last_run_at ?? $run->created_at;

        if ($last->lte(now()->subHours(self::MISSED_AFTER_HOURS))) {
            return true;
        }

        return $run->ok === false
            && self::isTriedAgain($run)
            && $last->lte(now()->subMinutes(self::TRY_AGAIN_AFTER_MINUTES))
            && (! $last->isToday() || $run->tries < self::TRIES_A_DAY);
    }

    private static function isTriedAgain(EdutrustPayRun $run): bool
    {
        return ! in_array($run->problem, self::SAME_IN_AN_HOUR, true);
    }

    /**
     * How each job last went, for the settings page.
     *
     * @return list<array{job: string, ok: ?bool, when: ?Carbon, since: ?Carbon, why: ?string, next: ?string, detail: ?string}>
     */
    public static function forPage(int $branchId): array
    {
        $runs = EdutrustPayRun::where('branch_id', $branchId)->get()->keyBy('job');
        $rows = [];

        foreach (array_keys(self::JOBS) as $job) {
            $run = $runs->get($job);
            $failed = $run?->ok === false && ! self::isRunningNow($run);

            $rows[] = [
                'job' => $job,
                'ok' => $run === null || $run->last_run_at === null || (! $failed && ! $run->ok) ? null : ! $failed,
                'when' => $run?->last_run_at,
                'since' => $failed ? $run->failed_since : null,
                'why' => $failed ? self::inWords($run) : null,
                'next' => $failed ? (self::isTriedAgain($run)
                    ? __('It is tried again every hour, up to :count times a day, and each night.', ['count' => self::TRIES_A_DAY])
                    : __('It is tried again each night.')) : null,
                'detail' => $failed ? $run->detail : null,
            ];
        }

        return $rows;
    }

    private static function isRunningNow(EdutrustPayRun $run): bool
    {
        return $run->problem === 'unfinished' && $run->last_run_at?->gt(now()->subMinutes(30));
    }

    /** Why a job failed, in a sentence or two for a person at the school. */
    public static function inWords(EdutrustPayRun $run): string
    {
        $months = self::monthsInWords((string) $run->months);

        return match ($run->problem) {
            'several_branches' => __('This system has more than one branch, and its budget sheet adds up the money of all of them. It is not sent, so that no branch’s sheet carries another’s spending.'),
            'data_gone' => __('The records behind :months are no longer in this system. What was sent before is left as it is on the console, not replaced by an empty month. If they were removed on purpose, ask the technician to run this job with --allow-empty.', ['months' => $months]),
            'no_branch' => __('Something in the books names no branch, and this system has several, so the books of each cannot be told apart for :months. What was sent before is left as it is on the console. It happens when something is recorded with “All Branches” chosen at the top of the page. Ask the technician to give it its branch.', ['months' => $months]),
            'database' => __('The database did not answer, or refused.'),
            'invalid' => __('What was prepared for :months does not follow the console’s rules, so it was not sent. Ask the technician.', ['months' => $months]),
            'unfinished' => __('It started and did not finish: the computer was switched off or ran out of memory, or the database stopped answering.'),
            default => __('Something went wrong while it was being prepared. Ask the technician: the details are in the log of this system.'),
        };
    }

    private static function monthsInWords(string $months): string
    {
        $list = array_values(array_filter(explode(',', $months), fn (string $m) => strlen($m) === 7));

        if ($list === []) {
            return __('some months');
        }

        $named = array_map(fn (string $m) => Carbon::createFromFormat('!Y-m', $m)->translatedFormat('F Y'), array_slice($list, 0, 3));
        $more = count($list) - count($named);

        return implode(', ', $named).($more > 0 ? ' '.__('and :count more', ['count' => $more]) : '');
    }

    /**
     * What the check-in says to the console: that this school is alive, and
     * what it cannot prepare or deliver. The console is in English, so this is
     * too. No name, no figure and no database message goes in it.
     */
    public static function note(int $branchId, int $undelivered): string
    {
        $failed = EdutrustPayRun::where('branch_id', $branchId)->where('ok', false)->orderBy('id')->get()
            ->reject(fn (EdutrustPayRun $run) => self::isRunningNow($run));

        if ($failed->isEmpty()) {
            return $undelivered > 0 ? 'Alive, but reports are failing to deliver from this end.' : 'Alive.';
        }

        $since = fn (EdutrustPayRun $run) => ($run->failed_since ?? $run->last_run_at)->locale('en')->isoFormat('D MMMM');

        // Several jobs, one reason, since the same day: said once.
        $said = $failed->groupBy(fn (EdutrustPayRun $run) => $run->problem.' '.$since($run))->map(fn ($runs) => sprintf('%s not prepared since %s: %s.',
            ucfirst($runs->map(fn (EdutrustPayRun $run) => ['report' => 'monthly report', 'budget_sheet' => 'budget sheet'][$run->job] ?? $run->job)->join(', ', ' and ')),
            $since($runs->first()),
            match ($runs->first()->problem) {
                'several_branches' => 'this system has several branches and their money cannot be told apart',
                'data_gone' => 'the records are no longer in the system, so what was sent before stands',
                'no_branch' => 'something recorded there names no branch, so what was sent before stands',
                'database' => 'the database did not answer, or refused',
                'invalid' => 'it did not pass the checks made before sending',
                'unfinished' => 'the job started and did not finish',
                default => 'an error in the school’s system',
            }))->values();

        if ($undelivered > 0) {
            $said->push('Reports are also failing to deliver.');
        }

        // Whole sentences, as many as fit.
        $note = 'Alive.';

        foreach ($said as $n => $sentence) {
            $more = $n < $said->count() - 1 ? ' And more.' : '';

            if (mb_strlen("$note $sentence$more") > self::NOTE_AT_MOST) {
                return $note.' And more.';
            }

            $note .= ' '.$sentence;
        }

        return $note;
    }
}
