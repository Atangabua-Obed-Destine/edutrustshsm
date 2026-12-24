<?php

namespace App\Support;

use App\Models\Attendance;
use App\Models\StudentEnrollment;
use App\Models\Term;
use Illuminate\Support\Collection;

/**
 * The days a pupil was in class, whichever term's enrolment they hang on.
 *
 * A pupil has one enrolment per term, and a day was read back only from the
 * enrolment it was written on. Once the class had moved to the second term,
 * October's register opened empty, a day filled in late never reached the
 * first term's card, and the parent saw the current term only
 * (paxhitestbed round 4, A9). Days are asked for here by pupil and year.
 */
class Registers
{
    /**
     * Days recorded for these pupils in their year, one per date (the last
     * one written, where the same day was taken on two enrolments).
     *
     * @param  Collection<int, StudentEnrollment>  $enrollments
     * @return Collection<int, Collection<int, Attendance>>  by the enrolment asked about
     */
    public static function between(Collection $enrollments, ?string $from = null, ?string $to = null): Collection
    {
        $asked = self::askedBy($enrollments);

        return Attendance::whereIn('student_enrollment_id', $asked->keys())
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to))
            ->orderBy('updated_at')->orderBy('id')->get()
            ->groupBy(fn (Attendance $day) => $asked[$day->student_enrollment_id])
            ->map(fn (Collection $days) => $days->keyBy(fn ($d) => $d->date->toDateString())->sortKeys()->values());
    }

    /**
     * Days present and absent in a term. Late is present.
     *
     * @param  Collection<int, int>  $enrollmentIds
     * @return array<int, array{present: int, absent: int}>
     */
    public static function daysOf(Collection $enrollmentIds, Term $term): array
    {
        return self::between(
            StudentEnrollment::whereIn('id', $enrollmentIds)->get(['id', 'student_id', 'academic_session_id']),
            $term->start_date?->toDateString(), $term->end_date?->toDateString()
        )->map(fn (Collection $days) => [
            'present' => $days->whereIn('status', ['present', 'late'])->count(),
            'absent' => $days->where('status', 'absent')->count(),
        ])->all();
    }

    /**
     * The enrolment a day is written on: the one of the term the day falls
     * in, where the pupil has it.
     *
     * @param  Collection<int, StudentEnrollment>  $enrollments
     * @return array<int, int>  enrolment asked about => enrolment to write on
     */
    public static function rowsOn(Collection $enrollments, string $date): array
    {
        $rows = $enrollments->mapWithKeys(fn ($e) => [$e->id => $e->id])->all();
        $term = Term::whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->orderBy('term_number')->first();
        if (! $term) {
            return $rows;
        }

        $asked = self::askedBy($enrollments);
        foreach (StudentEnrollment::whereIn('id', $asked->keys())->where('term_id', $term->id)->orderBy('id')->pluck('id') as $id) {
            $rows[$asked[$id]] = $id;
        }

        return $rows;
    }

    /**
     * Every enrolment of these pupils in the same year, and which of the
     * enrolments asked about it belongs to.
     *
     * @return Collection<int, int>
     */
    private static function askedBy(Collection $enrollments): Collection
    {
        $of = $enrollments->mapWithKeys(fn ($e) => [$e->student_id.':'.$e->academic_session_id => $e->id]);

        return StudentEnrollment::whereIn('student_id', $enrollments->pluck('student_id')->unique())
            ->whereIn('academic_session_id', $enrollments->pluck('academic_session_id')->unique())
            ->get(['id', 'student_id', 'academic_session_id'])
            ->filter(fn ($r) => $of->has($r->student_id.':'.$r->academic_session_id))
            ->mapWithKeys(fn ($r) => [$r->id => $of[$r->student_id.':'.$r->academic_session_id]]);
    }
}
