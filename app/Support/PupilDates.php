<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Birth and admission dates a school can believe (paxhitestbed round 4, H4).
 *
 * A pupil born yesterday was admitted to Form 1, one born in 1926 to Primary 3
 * and one admitted in 2036, all without a word. Two separate questions:
 *
 *  - Is the admission date possible? Not before the birth, not more than a
 *    year ahead, and the child at least one year old on it.
 *  - Is the pupil the right age for the class they are in NOW? Measured on
 *    the later of today and the start of the school year concerned, never on
 *    the admission date: a Lower Sixth pupil who joined the school in Form 1
 *    at 11 is not "too young for Lower Sixth".
 *
 * The class floors are loose on purpose (a young Form 1 pupil is real, a
 * three-year-old is not); past 30 is past school age, almost always a wrong
 * year.
 */
class PupilDates
{
    public const MIN_AGE = ['nursery' => 2, 'primary' => 4, 'first_cycle' => 8, 'second_cycle' => 13];

    public const MAX_AGE = 30;

    /** The youngest a child can be on the day the school admits them. */
    public const MIN_ADMISSION_AGE = 1;

    /** The current school year's start, for registration, edit and bulk upload. */
    public static function currentYearStart(): ?Carbon
    {
        return \App\Models\AcademicSession::current()?->start_date;
    }

    /**
     * The start of the coming school year, for an online application: an
     * application in June is for September. The next year if it is set up,
     * otherwise a year after the current one began.
     */
    public static function comingYearStart(): ?Carbon
    {
        $next = \App\Models\AcademicSession::whereDate('start_date', '>', today())->orderBy('start_date')->value('start_date');
        if ($next) {
            return Carbon::parse($next);
        }
        $current = self::currentYearStart();

        return $current ? $current->copy()->addYear() : null;
    }

    /**
     * @param  mixed  $yearStart  start of the school year concerned (the current one, or the one applied for)
     * @return list<string> what is wrong, in words; empty when nothing is
     */
    public static function problems($dateOfBirth, $admissionDate, ?string $level, ?string $formName = null, $yearStart = null): array
    {
        if (! $dateOfBirth) {
            return [];
        }
        $born = Carbon::parse($dateOfBirth)->startOfDay();
        $problems = [];

        // 1. The admission date itself.
        if ($admissionDate) {
            $admitted = Carbon::parse($admissionDate)->startOfDay();
            if ($admitted->gt(today()->addYear())) {
                $problems[] = __('The admission date :date is more than a year ahead: check the year.', ['date' => $admitted->format('d/m/Y')]);
            }
            if ($admitted->lt($born)) {
                $problems[] = __('The admission date :admitted is before the birth date :born: check both years.', ['admitted' => $admitted->format('d/m/Y'), 'born' => $born->format('d/m/Y')]);

                return $problems;
            }
            if ($born->diffInYears($admitted) < self::MIN_ADMISSION_AGE) {
                $problems[] = __('Born :born and admitted :admitted, the child was under one year old: check both dates.', ['born' => $born->format('d/m/Y'), 'admitted' => $admitted->format('d/m/Y')]);
            }
        }

        // 2. The age for the class the pupil is in now.
        $on = today();
        if ($yearStart && Carbon::parse($yearStart)->startOfDay()->gt($on)) {
            $on = Carbon::parse($yearStart)->startOfDay();
        }
        $age = (int) $born->diffInYears($on);
        $min = self::MIN_AGE[$level] ?? 2;
        if ($age < $min) {
            $problems[] = __('Born :born, the pupil is :age on :date: too young for :form (from :min). Check the birth date.', [
                'born' => $born->format('d/m/Y'), 'age' => $age, 'date' => $on->format('d/m/Y'), 'form' => $formName ?: __('this class'), 'min' => $min,
            ]);
        } elseif ($age > self::MAX_AGE) {
            $problems[] = __('Born :born, the pupil is :age on :date, past school age: check the year.', ['born' => $born->format('d/m/Y'), 'age' => $age, 'date' => $on->format('d/m/Y')]);
        }

        return $problems;
    }
}
