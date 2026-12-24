<?php

namespace App\Support;

use App\Models\FeeStructure;
use App\Models\PaymentPlan;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use Illuminate\Support\Carbon;

/**
 * When a fee is to be paid: a list of ['due' => date, 'amount' => francs],
 * oldest first, that adds up to the price of the class.
 */
class FeeCalendar
{
    /** As many parts as the form has lines for. */
    public const PARTS = 5;

    /**
     * What was typed, without the empty lines.
     *
     * @return array{0: list<array{due: string, amount: float}>|null, 1: ?string} the calendar, and what is wrong with it
     */
    public static function read(?array $rows, float $price): array
    {
        $parts = [];
        foreach ($rows ?? [] as $row) {
            [$due, $amount] = [trim((string) ($row['due'] ?? '')), trim((string) ($row['amount'] ?? ''))];
            if ($due === '' && $amount === '') {
                continue;
            }
            if ($due === '' || $amount === '' || (float) $amount <= 0) {
                return [null, __('Each part needs both a day and an amount.')];
            }
            $parts[] = ['due' => Carbon::parse($due)->toDateString(), 'amount' => round((float) $amount, 0)];
        }
        if ($parts === []) {
            return [null, null];
        }

        $days = array_column($parts, 'due');
        $sorted = $days;
        sort($sorted);
        if ($days !== $sorted || count(array_unique($days)) !== count($days)) {
            return [null, __('Write the days in order, each one later than the one before.')];
        }
        $total = array_sum(array_column($parts, 'amount'));
        if (abs($total - $price) > 0.5) {
            return [null, __('The parts make :total and the fee is :price. They must be the same.', ['total' => format_amount($total), 'price' => format_amount($price)])];
        }

        return [$parts, null];
    }

    /**
     * The same days for another amount, each part in the same proportion. In
     * whole francs; the last part takes what rounding leaves.
     */
    public static function spread(?array $parts, float $amount): ?array
    {
        $total = array_sum(array_column($parts ?? [], 'amount'));
        if (! $parts || $total <= 0) {
            return null;
        }

        $left = $amount;
        $last = array_key_last($parts);
        foreach ($parts as $i => $part) {
            $parts[$i]['amount'] = $i === $last ? round($left, 2) : round($part['amount'] * $amount / $total, 0);
            $left -= $parts[$i]['amount'];
        }

        return $parts;
    }

    /**
     * The calendar of one pupil: the class's, but nothing is due before the
     * day the pupil came.
     */
    public static function from(?array $parts, StudentEnrollment $place): ?array
    {
        $came = StudentEnrollment::where('student_id', $place->student_id)
            ->where('academic_session_id', $place->academic_session_id)->min('enrollment_date') ?? $place->enrollment_date;
        $came = $came ? Carbon::parse($came)->toDateString() : null;

        return $parts ? array_map(fn ($part) => ['due' => max($part['due'], (string) $came), 'amount' => $part['amount']], $parts) : null;
    }

    /** The class's calendar for a fee billed to this pupil, if it has one. */
    public static function forPlace(StudentEnrollment $place, int $categoryId): ?array
    {
        $structure = StudentEnrollment::pricesFor($place->academic_session_id, $place->class_section_id, $place->stream_id, $place->residence_type)->get($categoryId);

        return self::from($structure?->instalments, $place);
    }

    /**
     * Put the class's days on the bills already made. A family on a payment
     * plan has days of its own, and a bill whose day was changed by hand
     * keeps it.
     *
     * @return int how many bills got the days
     */
    public static function apply(FeeStructure $structure, ?array $before): int
    {
        $done = 0;
        foreach ($structure->billedFees()->with('enrollment')->get() as $fee) {
            $byHand = $fee->instalments === null && $fee->due_date !== null;
            $own = $fee->instalments !== null && $fee->instalments != self::from($before, $fee->enrollment);
            if ($byHand || $own || PaymentPlan::where('student_fee_id', $fee->id)->where('status', 'active')->exists()) {
                continue;
            }
            $fee->instalments = self::from($structure->instalments, $fee->enrollment);
            $fee->due_date = null;
            $fee->recalculate()->save();
            $done++;
        }

        return $done;
    }

    /** "50,000 by 15/09/2025, 30,000 by 10/01/2026" */
    public static function inWords(?array $parts): string
    {
        return collect($parts ?? [])->map(fn ($part) => __(':amount by :day', [
            'amount' => format_amount($part['amount']), 'day' => Carbon::parse($part['due'])->format('d/m/Y'),
        ]))->join(', ');
    }
}
