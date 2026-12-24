<?php

namespace App\Support;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Form;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Term;
use App\Models\TermResult;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pupils counted with another coefficient than the class now has
 * (paxhitestbed round 4, A3).
 *
 * A pupil takes the coefficient of the day they were put in the class. When
 * the school changed it later, those already there kept the old one and those
 * who came after got the new one: the same marks gave 13.33 and 15.00 in one
 * class. The change is the school's to make, and so is the term it starts in:
 * nothing is applied until somebody chooses that term.
 */
class ChangedCoefficients
{
    /**
     * @return array{count: int, subjects: list<string>, terms: Collection<int, array{id: int, name: string, published: bool}>}
     */
    public static function of(Form $form): array
    {
        $year = AcademicSession::current();
        $none = ['count' => 0, 'subjects' => [], 'terms' => collect()];
        if (! $year) {
            return $none;
        }

        // Where each pupil is now: a first term left as it was on purpose is
        // not a pupil still behind, and a decided year is closed.
        $now = StudentEnrollment::where('academic_session_id', $year->id)->latestOfYear()->where('status', 'active')->select('student_enrollments.id');
        $behind = self::rows($form, $year->id)->whereIn('se.id', $now)
            ->get(['se.student_id', 'ss.subject_id', 'ss.coefficient as old', 'fs.coefficient as new']);
        if ($behind->isEmpty()) {
            return $none;
        }

        $names = Subject::whereIn('id', $behind->pluck('subject_id')->unique())->pluck('name', 'id');
        $write = fn ($value) => rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.');

        $termIds = self::rows($form, $year->id)->whereIn('se.student_id', $behind->pluck('student_id')->unique())->distinct()->pluck('se.term_id');

        return [
            'count' => $behind->pluck('student_id')->unique()->count(),
            'subjects' => $behind->map(fn ($r) => ($names[$r->subject_id] ?? '?').': '.$write($r->old).' → '.$write($r->new))->unique()->sort()->values()->all(),
            'terms' => Term::whereIn('id', $termIds)->orderBy('term_number')->get()->map(fn (Term $term) => [
                'id' => $term->id, 'name' => $term->name, 'current' => (bool) $term->is_current,
                'published' => self::published($form, $year->id, [$term->id]),
            ]),
        ];
    }

    /**
     * Give the pupils of this form the coefficients the class has now, from
     * this term to the end of the year. Their cards must be generated again.
     *
     * @return int pupils changed
     *
     * @throws \RuntimeException when cards of one of those terms are with the parents
     */
    public static function applyFrom(Form $form, Term $from): int
    {
        $year = AcademicSession::current() ?? throw new \RuntimeException(__('No current academic year is set.'));
        $termIds = Term::where('term_number', '>=', $from->term_number)->orderBy('term_number')->pluck('name', 'id');

        return DB::transaction(function () use ($form, $from, $year, $termIds) {
            $rows = self::rows($form, $year->id)->whereIn('se.term_id', $termIds->keys())
                ->get(['ss.id', 'ss.subject_id', 'ss.coefficient as old', 'fs.coefficient as new', 'se.student_id', 'se.term_id', 'se.class_section_id']);

            foreach ($rows->pluck('term_id')->unique() as $termId) {
                if (self::published($form, $year->id, [(int) $termId])) {
                    throw new \RuntimeException(__('The report cards of :term are with the parents. Take them back first, or start from a later term.', ['term' => $termIds[$termId]]));
                }
            }

            foreach ($rows->groupBy(fn ($r) => $r->subject_id.'|'.$r->new) as $same) {
                DB::table('student_subjects')->whereIn('id', $same->pluck('id'))->update(['coefficient' => $same->first()->new, 'updated_at' => now()]);
            }
            // Every rank of the class moves, not only of the pupils changed.
            foreach ($rows->groupBy('class_section_id') as $classId => $ofClass) {
                ResultsOutOfDate::forClass((int) $classId, $year->id, $ofClass->pluck('term_id')->unique()->map(fn ($id) => (int) $id)->values()->all(), __('Coefficients changed for :form', ['form' => $form->name]));
            }
            $pupils = $rows->pluck('student_id')->unique()->count();
            if ($pupils > 0) {
                AuditLog::log('updated', 'student-coefficients', $form->id, null, [
                    'form' => $form->name, 'from_term' => $from->name, 'pupils' => $pupils,
                    'coefficients' => $rows->map(fn ($r) => $r->subject_id.': '.(float) $r->old.' > '.(float) $r->new)->unique()->values()->all(),
                ]);
            }

            return $pupils;
        });
    }

    /** Report cards of these terms already with the parents. */
    public static function published(Form $form, int $sessionId, array $termIds): bool
    {
        return TermResult::whereIn('term_id', $termIds)->where('is_published', true)
            ->whereHas('enrollment', fn ($q) => $q->where('academic_session_id', $sessionId)
                ->whereHas('classSection', fn ($c) => $c->where('form_id', $form->id)))
            ->exists();
    }

    /** A pupil's subjects whose coefficient is not the one of their class and stream. */
    private static function rows(Form $form, int $sessionId): Builder
    {
        return DB::table('student_subjects as ss')
            ->join('student_enrollments as se', 'se.id', '=', 'ss.student_enrollment_id')
            ->join('class_sections as cs', 'cs.id', '=', 'se.class_section_id')
            ->join('form_subject as fs', fn ($j) => $j->on('fs.form_id', '=', 'cs.form_id')->on('fs.subject_id', '=', 'ss.subject_id'))
            ->where(fn ($q) => $q->whereColumn('fs.stream_id', 'se.stream_id')
                ->orWhere(fn ($both) => $both->whereNull('fs.stream_id')->whereNull('se.stream_id')))
            ->where('cs.form_id', $form->id)
            ->where('se.academic_session_id', $sessionId)
            ->whereColumn('ss.coefficient', '!=', 'fs.coefficient');
    }
}
