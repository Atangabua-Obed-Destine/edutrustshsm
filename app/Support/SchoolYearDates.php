<?php

namespace App\Support;

use App\Models\AcademicSession;
use Illuminate\Support\Carbon;

/**
 * School-year and term dates a school can believe (paxhitestbed round 4, H6).
 *
 * A school year ending in 2207 and a term dated 2019 were accepted; every
 * report, fee and deadline keyed to "the current year" then went wrong.
 */
class SchoolYearDates
{
    public const EARLIEST = '2000-01-01';

    /** @return array<string, string> field => what is wrong */
    public static function yearProblems(string $name, $start, $end, ?int $ignoreId = null): array
    {
        $start = Carbon::parse($start);
        $end = Carbon::parse($end);
        $problems = [];

        if ($start->lt(Carbon::parse(self::EARLIEST)) || $start->gt(today()->addYears(2))) {
            $problems['start_date'] = __('A school year starting on :date is not believable: check the year.', ['date' => $start->format('d/m/Y')]);
        }
        if ($end->gt($start->copy()->addMonths(18))) {
            $problems['end_date'] = __('A school year from :start to :end is longer than 18 months: check the end year.', ['start' => $start->format('d/m/Y'), 'end' => $end->format('d/m/Y')]);
        }
        // "2026/2027" says which years; the dates must agree.
        if (preg_match('/^\s*(\d{4})\s*\D\s*(\d{4})\s*$/', $name, $m)
            && ((int) $m[1] !== $start->year || (int) $m[2] !== $end->year)) {
            $problems['name'] = __('The name :name does not match the dates (:start to :end).', ['name' => trim($name), 'start' => $start->format('d/m/Y'), 'end' => $end->format('d/m/Y')]);
        }

        // A day belongs to one school year, as a day belongs to one term.
        $clash = AcademicSession::when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->first();
        if ($clash && ! isset($problems['start_date'])) {
            $problems['start_date'] = __('These dates overlap the school year :year (:start to :end). A day belongs to one school year only.', [
                'year' => $clash->name, 'start' => $clash->start_date->format('d/m/Y'), 'end' => $clash->end_date->format('d/m/Y'),
            ]);
        }

        return $problems;
    }

    /** What is wrong with a term's dates, or null: they must lie inside a school year on file. */
    public static function termProblem($start, $end): ?string
    {
        $start = Carbon::parse($start)->toDateString();
        $end = Carbon::parse($end)->toDateString();
        $years = AcademicSession::orderBy('start_date')->get(['name', 'start_date', 'end_date']);

        if ($years->isEmpty()) {
            return null;   // the first set-up: the year comes next
        }
        $inside = $years->first(fn ($y) => $y->start_date->toDateString() <= $start && $y->end_date->toDateString() >= $end);

        return $inside ? null : __('These dates are not inside any school year on file (:years). Check the year, or add the school year first.', [
            'years' => $years->map(fn ($y) => $y->name)->implode(', '),
        ]);
    }
}
