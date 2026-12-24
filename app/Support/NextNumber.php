<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The next number of a series: receipts, matricules, journal entries.
 *
 * Two people save at the same second. Reading the last number and adding one
 * gave both the same, and the second got an error page with nothing saved.
 * Locking something first did not help inside a transaction that had already
 * read anything: MySQL goes on showing it the list as it was at that moment.
 *
 * Here the series has a row of its own. Taking a number locks that row until
 * the transaction ends, so the next person waits, and it is read with the
 * lock, which always shows what was last saved. When the transaction is
 * undone, so is the number: a series has no holes from work that failed.
 */
class NextNumber
{
    /**
     * @param  string  $series  its name, one row each, e.g. "receipt:RCP"
     * @param  callable(): (int|string|null)  $last  the highest number already used, for a series that began before this table or that was added to by hand
     */
    public static function take(string $series, callable $last): int
    {
        return DB::transaction(function () use ($series, $last) {
            // One statement that both makes the row and locks it: two people
            // starting a series together must not each wait for the other.
            DB::table('number_series')->upsert([['series' => $series, 'last_number' => 0]], ['series'], ['last_number' => DB::raw('number_series.last_number')]);

            $next = 1 + max((int) DB::table('number_series')->where('series', $series)->lockForUpdate()->value('last_number'), (int) $last());
            DB::table('number_series')->where('series', $series)->update(['last_number' => $next]);

            return $next;
        });
    }

    /** What take() would give now, for showing. */
    public static function preview(string $series, callable $last): int
    {
        return 1 + max((int) DB::table('number_series')->where('series', $series)->value('last_number'), (int) $last());
    }

    /** The same for the long series, whose numbers all come from here: the database sorts them. */
    public static function newest(\Illuminate\Database\Eloquent\Builder $rows, string $column, string $prefix): int
    {
        return (int) substr((string) $rows->where($column, 'like', $prefix.'%')->orderByRaw("LENGTH($column) DESC")->orderByDesc($column)->value($column), strlen($prefix));
    }

    /**
     * The highest number after a prefix in a column, by value: as text "9999"
     * comes after "10000".
     */
    public static function highest(\Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $rows, string $column, string $prefix): int
    {
        return (int) $rows->where($column, 'like', $prefix.'%')->pluck($column)
            ->map(fn ($value) => substr((string) $value, strlen($prefix)))->filter(fn ($rest) => ctype_digit($rest))
            ->map(fn ($rest) => (int) $rest)->max();
    }
}
