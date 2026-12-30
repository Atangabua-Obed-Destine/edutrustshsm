<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Which calendar months a reporting job covers.
 *
 * By default the last N complete months. With $toDate, the month in progress
 * as well, so the body's console shows this month's money as it comes in
 * rather than only once the month is over. That month goes out provisional,
 * is filed again whenever it changes (a new sequence, the console keeping
 * every version), and is filed final once it has ended.
 *
 * A nightly run goes further back: every month already sent, because a receipt
 * dated back or an entry posted late changes a month long after it was filed,
 * and this school year and the one before it, so that a school joining in March
 * sends the year from its beginning. A month that has not changed is not sent.
 */
final class ReportingMonths
{
    /**
     * @return array<int, string> YYYY-MM, oldest first
     */
    public static function recent(int $count, bool $toDate = false): array
    {
        $count = max(1, $count);
        $cursor = Carbon::now()->startOfMonth()->subMonths($count + 1);

        $months = collect(range(1, $count))->map(fn () => $cursor->addMonth()->format('Y-m'))->all();

        if ($toDate) {
            $months[] = Carbon::now()->format('Y-m');
        }

        return $months;
    }

    /** A school year typed with a wrong date must not ask for twenty years. */
    private const AT_MOST = 36;

    /**
     * The months one job looks at for one branch. The count is the least it
     * looks at: the other months are cheap to compare and cost nothing to send
     * when they have not changed.
     *
     * @return array<int, string> YYYY-MM, oldest first
     */
    public static function forJob(int $branchId, string $kind, int $count, bool $toDate = false): array
    {
        $months = self::recent($count, $toDate);
        $last = end($months);

        $sent = EdutrustPayOutbox::query()
            ->where('branch_id', $branchId)
            ->where('kind', $kind)
            ->where('period', '<=', $last)
            ->distinct()
            ->pluck('period')
            ->all();

        return collect($months)
            ->merge($sent)
            ->merge(self::schoolYears($branchId, $kind, $last))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * This school year and the one before it, from the first month there is
     * anything to send for.
     *
     * @return array<int, string>
     */
    private static function schoolYears(int $branchId, string $kind, string $last): array
    {
        $first = RecordsBehind::firstMonth($branchId, $kind);

        $began = DB::table('academic_sessions')
            ->where('branch_id', $branchId)
            // A year recorded only for its results was not run in this system.
            ->where('is_recorded', false)
            ->whereDate('start_date', '<=', Carbon::now()->toDateString())
            ->orderByDesc('start_date')
            ->limit(2)
            ->pluck('start_date')
            ->last();

        if ($first === null || $began === null) {
            return [];
        }

        $months = [];
        $month = max($first, substr((string) $began, 0, 7), Carbon::now()->startOfMonth()->subMonths(self::AT_MOST)->format('Y-m'));

        while ($month <= $last) {
            $months[] = $month;
            $month = Carbon::createFromFormat('!Y-m', $month)->addMonth()->format('Y-m');
        }

        return $months;
    }
}
