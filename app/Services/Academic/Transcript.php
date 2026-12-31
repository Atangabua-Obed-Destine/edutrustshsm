<?php

namespace App\Services\Academic;

use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\TermResult;
use App\Models\TranscriptKind;
use Illuminate\Support\Collection;

/**
 * A pupil's transcript over one cycle: every subject down the side, one
 * column per school year spent in the classes the transcript covers, and
 * under them the year's average, rank and the decision taken.
 *
 * A subject's mark for a year is the mean of its term marks, as the annual
 * average is the mean of the term averages (PromotionEligibilityService): a
 * term with no mark is missing, not a zero. Only results the school has let
 * out count: published report cards, and those copied from its own paper
 * for a year before the system (RecordedResults). A year repeated is two
 * columns, as it is two years of the pupil's life.
 */
class Transcript
{
    /**
     * @return array{
     *   kind: TranscriptKind, student: Student, series: ?string,
     *   years: list<array<string, mixed>>, subjects: list<array{name: string, marks: array<int, ?float>, coefficients: array<int, ?float>, overall: ?float}>,
     *   out_of: string, pass_mark: float, unfinished: bool
     * }
     */
    public function for(Student $student, TranscriptKind $kind): array
    {
        $enrollments = StudentEnrollment::where('student_id', $student->id)
            ->with(['academicSession', 'classSection.form', 'stream', 'term'])
            ->get()
            ->filter(fn (StudentEnrollment $e) => $kind->covers($e->classSection?->form_id))
            ->sortBy(fn (StudentEnrollment $e) => [$e->academicSession?->start_date?->format('Y-m-d') ?? '', $e->term?->term_number ?? 0, $e->id])
            ->values();

        $results = TermResult::whereIn('student_enrollment_id', $enrollments->pluck('id'))
            ->where(fn ($q) => $q->where('is_published', true)->orWhere('source', 'recorded'))
            ->with(['subjectResults.subject:id,name,code', 'term'])
            ->get()
            ->groupBy(fn (TermResult $r) => $enrollments->firstWhere('id', $r->student_enrollment_id)?->academic_session_id);

        $years = [];
        $subjects = [];

        foreach ($enrollments->groupBy('academic_session_id') as $sessionId => $rows) {
            $last = $rows->last();
            $terms = $results->get($sessionId, collect());
            $index = count($years);

            foreach ($terms as $result) {
                foreach ($result->subjectResults as $line) {
                    if ($line->term_average === null) {
                        continue;
                    }
                    $name = $line->subject?->name ?? __('Unknown subject');
                    $subjects[$name]['scores'][$index][] = (float) $line->term_average;
                    $subjects[$name]['coefficients'][$index] = $line->coefficient !== null ? (float) $line->coefficient : null;
                }
            }

            $termAverages = $terms->pluck('term_average')->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v);
            // The figure the year-end decision was taken on; before it, the mean of the terms so far.
            $decided = $last->final_average !== null;
            $average = $decided ? (float) $last->final_average : ($termAverages->isNotEmpty() ? round($termAverages->avg(), 2) : null);

            $years[] = [
                'session' => $last->academicSession?->name,
                'class' => $last->classSection?->name,
                'form' => $last->classSection?->form?->name,
                'average' => $average,
                'so_far' => ! $decided && $average !== null,
                'rank' => $decided ? $last->final_rank : null,
                'of' => $decided && $last->final_rank ? $this->classSize($last) : null,
                'decision' => $this->decision($last->status),
                'absent' => $terms->sum(fn (TermResult $r) => (int) $r->days_absent) ?: null,
                'terms' => $terms->count(),
                'stream' => $last->stream?->name,
                'form_model' => $last->classSection?->form,
            ];
        }

        $rows = collect($subjects)
            ->map(function (array $subject, string $name) use ($years) {
                $marks = [];
                foreach (array_keys($years) as $i) {
                    $scores = $subject['scores'][$i] ?? [];
                    $marks[$i] = $scores ? round(array_sum($scores) / count($scores), 2) : null;
                }
                $given = array_filter($marks, fn ($m) => $m !== null);

                return [
                    'name' => $name,
                    'marks' => $marks,
                    'coefficients' => $subject['coefficients'] ?? [],
                    'overall' => $given ? round(array_sum($given) / count($given), 2) : null,
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        $school = SchoolSetting::current();

        return [
            'kind' => $kind,
            'student' => $student,
            // The latest stream in the cycle: an A Level transcript is of the Science series.
            'series' => collect($years)->pluck('stream')->filter()->last(),
            'years' => $years,
            'subjects' => $rows,
            'out_of' => SchoolSetting::writeMax($school?->max_mark),
            'pass_mark' => SchoolSetting::passMark(),
            'unfinished' => collect($years)->contains('so_far', true),
        ];
    }

    /**
     * A transcript of nobody, over the classes the transcript covers, to show
     * an arrangement without opening a child's record.
     */
    public function sample(TranscriptKind $kind): array
    {
        $forms = $kind->forms()->take(7)->values();
        if ($forms->isEmpty()) {
            $forms = collect([__('Form 1'), __('Form 2'), __('Form 3')])->map(fn ($n) => (new \App\Models\Form)->forceFill(['name' => $n, 'level' => 'first_cycle']));
        }
        $start = (int) (\App\Models\AcademicSession::current()?->start_date?->year ?? now()->year) - $forms->count() + 1;
        $scale = (float) (SchoolSetting::current()?->max_mark ?? 20) / 20;

        $subjects = $forms->last()->exists
            ? $forms->last()->subjects()->where('is_active', true)->orderBy('name')->pluck('name')->unique()->take(14)->values()
            : collect();
        if ($subjects->count() < 5) {
            $subjects = collect([__('Biology'), __('Chemistry'), __('English Language'), __('French'), __('Geography'), __('History'), __('Mathematics'), __('Physics')]);
        }
        $marks = [14.5, 7.25, 12, 16, 9.5, 11, 13.25, 5.75, 18, 10, 12.5, 15, 8.5, 13];
        $coefficients = [3, 4, 5, 3, 2, 2, 5, 4, 3, 2, 3, 2, 1, 2];

        $years = $forms->map(fn ($form, $i) => [
            'session' => ($start + $i).'/'.($start + $i + 1), 'class' => $form->name.' A', 'form' => $form->name,
            'average' => round((11.2 + $i * 0.6) * $scale, 2), 'so_far' => $i === $forms->count() - 1, 'rank' => $i === $forms->count() - 1 ? null : 7 - $i, 'of' => 42,
            'decision' => $i === $forms->count() - 1 ? null : __('Promoted'), 'absent' => 3 + $i, 'terms' => 3, 'stream' => null, 'form_model' => $form,
        ])->values()->all();

        $rows = $subjects->map(function ($name, $n) use ($years, $marks, $coefficients, $scale) {
            $own = [];
            foreach (array_keys($years) as $i) {
                $own[$i] = round(max(0, min(20, $marks[$n % 14] + ($i % 2 ? 1.5 : -0.5) * ($n % 3))) * $scale, 2);
            }

            return ['name' => $name, 'marks' => $own, 'coefficients' => array_fill_keys(array_keys($years), (float) $coefficients[$n % 14]), 'overall' => round(array_sum($own) / count($own), 2)];
        })->values()->all();

        $student = (new Student)->forceFill([
            'first_name' => __('Sample'), 'last_name' => __('Student'), 'student_id' => 'ABC'.substr((string) $start, -2).'0001', 'gender' => 'female',
            'place_of_birth' => 'Bamenda', 'nationality' => 'Cameroonian', 'date_of_birth' => now()->subYears(17)->startOfYear(), 'admission_date' => ($start).'-09-05',
        ]);

        return [
            'kind' => $kind, 'student' => $student, 'series' => null, 'years' => $years, 'subjects' => $rows,
            'out_of' => SchoolSetting::writeMax(SchoolSetting::current()?->max_mark), 'pass_mark' => SchoolSetting::passMark(), 'unfinished' => true,
        ];
    }

    /** @return Collection<int, Student> who is in a class in a year, in name order */
    public function classList(int $classSectionId, int $sessionId): Collection
    {
        return StudentEnrollment::onRoll($sessionId)
            ->where('student_enrollments.class_section_id', $classSectionId)
            ->with('student')
            ->get()
            ->pluck('student')
            ->filter()
            ->sortBy(fn (Student $s) => mb_strtolower($s->last_name.' '.$s->first_name))
            ->values();
    }

    private function classSize(StudentEnrollment $enrollment): ?int
    {
        return StudentEnrollment::where('academic_session_id', $enrollment->academic_session_id)
            ->where('class_section_id', $enrollment->class_section_id)
            ->whereNotNull('final_average')
            ->distinct()
            ->count('student_id') ?: null;
    }

    private function decision(?string $status): ?string
    {
        return match ($status) {
            'promoted' => __('Promoted'),
            'repeated' => __('Repeated'),
            'graduated' => __('Completed the cycle'),
            default => null,
        };
    }
}
