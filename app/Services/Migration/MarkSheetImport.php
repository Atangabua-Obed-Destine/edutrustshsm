<?php

namespace App\Services\Migration;

use App\Models\ClassSection;
use App\Models\GradeScale;
use App\Models\Mark;
use App\Models\MarksSubmission;
use App\Models\MarksWorkflowLog;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\Term;
use App\Support\MarkStep;
use App\Support\SchoolCsv;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The marks of a sequence the school gave on paper before it joined: one file
 * a class and a sequence, a pupil a line, a subject a column, as a class's
 * mark sheet is kept. They become ordinary marks, sent for approval as if a
 * teacher had typed them, so the term's results, report cards and the year's
 * average are worked out from them by the usual rules.
 *
 * Joining after the term ended, a pupil has no place in it yet: one is made
 * for the term, closed (completed), in the same class, which bills nothing.
 *
 * All or nothing: one line wrong and nothing is written, so a file is never
 * half in.
 */
class MarkSheetImport
{
    public const ABSENT = ['abs', 'absent', 'a', 'abs.'];

    /** The term this sequence belongs to for this class. */
    public function termOf(ClassSection $class, Sequence $sequence): ?Term
    {
        $termId = DB::table('form_sequence')->where('form_id', $class->form_id)->where('sequence_id', $sequence->id)->value('term_id');

        return $termId ? Term::find($termId) : null;
    }

    /** @return Collection<int, Subject> the class's subjects, in the form's order */
    public function subjects(ClassSection $class): Collection
    {
        $ids = DB::table('form_subject')->where('form_id', $class->form_id)
            ->where(fn ($q) => $q->whereNull('stream_id')->when($class->stream_id, fn ($q) => $q->orWhere('stream_id', $class->stream_id)))
            ->orderBy('id')->pluck('subject_id')->unique();

        return Subject::whereIn('id', $ids)->get()->sortBy(fn ($s) => $ids->search($s->id))->values();
    }

    /**
     * The pupils the sheet is for: those with a place in the class in that
     * term (pupils who have left since, from EarlierPlaces, among them), and
     * those of the class this year who were in no other class in that term
     * (today's pupils, taken to have been here all year).
     *
     * @return Collection<int, Student>
     */
    public function pupils(ClassSection $class, Term $term, int $sessionId): Collection
    {
        $year = fn ($q) => $q->where('academic_session_id', $sessionId)->whereIn('status', StudentEnrollment::YEAR_ROLL_STATUSES);
        $here = StudentEnrollment::where($year)->where('class_section_id', $class->id)->where('term_id', $term->id)->pluck('student_id');
        $elsewhere = StudentEnrollment::where($year)->where('class_section_id', '!=', $class->id)->where('term_id', $term->id)->pluck('student_id');
        $ids = StudentEnrollment::where($year)->where('class_section_id', $class->id)->pluck('student_id')
            ->diff($elsewhere)->merge($here)->unique();

        return Student::whereIn('id', $ids)->orderBy('last_name')->orderBy('first_name')->get();
    }

    /** The template: the class's pupils down, its subjects across. */
    public function template(ClassSection $class, Sequence $sequence, int $sessionId): string
    {
        $term = $this->termOf($class, $sequence);
        $out = fopen('php://temp', 'w+');
        fwrite($out, "sep=,\n");
        SchoolCsv::put($out, array_merge(['matricule', 'name'], $this->subjects($class)->map(fn ($s) => $s->code.' - '.$s->name)->all()));
        foreach ($term ? $this->pupils($class, $term, $sessionId) : [] as $pupil) {
            SchoolCsv::put($out, [$pupil->student_id, $pupil->full_name]);
        }
        rewind($out);

        return stream_get_contents($out);
    }

    /**
     * @return array{written: int, pupils: int, subjects: int, places: int, errors: list<string>}
     */
    public function import(ClassSection $class, Sequence $sequence, int $sessionId, string $path, int $userId): array
    {
        $done = ['written' => 0, 'pupils' => 0, 'subjects' => 0, 'places' => 0, 'errors' => []];
        $term = $this->termOf($class, $sequence);
        if (! $term) {
            $done['errors'][] = __(':sequence is not a sequence of :class: choose one of its own.', ['sequence' => $sequence->name, 'class' => $class->name]);

            return $done;
        }

        [$headers, $rows] = SchoolCsv::read($path, ['student_id' => 'matricule', 'mat' => 'matricule', 'matricule_no' => 'matricule', 'nom' => 'name', 'names' => 'name', 'full_name' => 'name']);
        $subjects = $this->subjects($class);
        $columns = [];
        foreach ($headers as $i => $heading) {
            if (in_array($heading, ['matricule', 'name', 'last_name', 'first_name', 'no', 'n°', '#', 'sex', 'gender'], true)) {
                continue;
            }
            $subject = $this->subjectFor($heading, $subjects);
            if (! $subject) {
                $done['errors'][] = __('Column ":heading" is not a subject of :class. Use the template, or name the column by the subject\'s code.', ['heading' => $heading, 'class' => $class->name]);

                continue;
            }
            $columns[$i] = $subject;
        }
        if (! in_array('matricule', $headers, true) && ! in_array('name', $headers, true)) {
            $done['errors'][] = __('The file has no matricule or name column. Start from the template.');
        }
        if ($done['errors']) {
            return $done;
        }

        $max = (float) (SchoolSetting::current()?->max_mark ?? 20);
        $roll = $this->pupils($class, $term, $sessionId);
        $locked = MarksSubmission::forSession($sessionId)->where('class_section_id', $class->id)->where('sequence_id', $sequence->id)
            ->whereIn('status', ['approved', 'published'])->pluck('subject_id')->flip();
        $writes = [];
        $seen = [];
        foreach ($rows as $line => $row) {
            $data = SchoolCsv::combine($headers, $row);
            if (implode('', $data) === '') {
                continue;
            }
            $label = trim(($data['matricule'] ?? '').' '.($data['name'] ?? '')) ?: '—';
            $pupil = $this->pupilFor($data, $roll);
            if (is_string($pupil)) {
                $done['errors'][] = __('Line :line (:name): :problem', ['line' => $line, 'name' => $label, 'problem' => $pupil]);

                continue;
            }
            if (isset($seen[$pupil->id])) {
                $done['errors'][] = __('Line :line (:name): this pupil is already on line :other.', ['line' => $line, 'name' => $label, 'other' => $seen[$pupil->id]]);

                continue;
            }
            $seen[$pupil->id] = $line;
            foreach ($columns as $i => $subject) {
                $raw = trim(str_replace(',', '.', (string) ($row[$i] ?? '')));
                if ($raw === '' || $raw === '-') {
                    continue;
                }
                if (isset($locked[$subject->id])) {
                    $done['errors'][] = __(':subject is already approved for this sequence: return it to the teacher first if it must change.', ['subject' => $subject->name]);
                    $locked->forget($subject->id);

                    continue;
                }
                if (in_array(mb_strtolower($raw), self::ABSENT, true)) {
                    $writes[$pupil->id][$subject->id] = null;

                    continue;
                }
                if (! is_numeric($raw) || (float) $raw < 0 || (float) $raw > $max) {
                    $done['errors'][] = __('Line :line (:name), :subject: ":value" is not a mark between 0 and :max (write ABS for absent).', ['line' => $line, 'name' => $label, 'subject' => $subject->code, 'value' => $raw, 'max' => $max]);

                    continue;
                }
                if (! MarkStep::fits((float) $raw)) {
                    $done['errors'][] = __('Line :line (:name), :subject: :value breaks the school\'s rule on marks (:rule).', ['line' => $line, 'name' => $label, 'subject' => $subject->code, 'value' => $raw, 'rule' => MarkStep::inWords()]);

                    continue;
                }
                $writes[$pupil->id][$subject->id] = round((float) $raw, 2);
            }
        }
        if ($done['errors'] || $writes === []) {
            if (! $done['errors']) {
                $done['errors'][] = __('The file has no marks in it.');
            }

            return $done;
        }

        $grades = GradeScale::orderByDesc('min_mark')->get();
        DB::transaction(function () use ($class, $sequence, $sessionId, $term, $writes, $grades, $userId, &$done) {
            $touched = [];
            foreach ($writes as $studentId => $marks) {
                [$place, $made] = TermPlace::for($studentId, $class, $term, $sessionId);
                $done['places'] += $made ? 1 : 0;
                $taking = StudentSubject::where('student_enrollment_id', $place->id)->pluck('subject_id')->flip();
                foreach ($marks as $subjectId => $score) {
                    // An optional subject the pupil has a mark in is one they take.
                    if (! isset($taking[$subjectId])) {
                        StudentSubject::create(['branch_id' => $place->branch_id, 'student_enrollment_id' => $place->id, 'subject_id' => $subjectId,
                            'coefficient' => DB::table('form_subject')->where('form_id', $class->form_id)->where('subject_id', $subjectId)->value('coefficient') ?? 1]);
                    }
                    Mark::updateOrCreate(
                        ['student_enrollment_id' => $place->id, 'subject_id' => $subjectId, 'sequence_id' => $sequence->id],
                        ['score' => $score, 'is_absent' => $score === null, 'entered_by' => $userId, 'status' => 'submitted', 'submitted_at' => now(),
                            'grade' => $score === null ? null : $grades->first(fn ($g) => $score >= $g->min_mark)?->grade]
                    );
                    $touched[$subjectId] = true;
                    $done['written']++;
                }
                $done['pupils']++;
            }
            foreach (array_keys($touched) as $subjectId) {
                $this->sheet($class, $subjectId, $sequence, $sessionId, $userId);
            }
            $done['subjects'] = count($touched);
        });

        \App\Models\AuditLog::log('marks_imported', ClassSection::class, $class->id, null, [
            'sequence' => $sequence->name, 'term' => $term->name, 'marks' => $done['written'], 'pupils' => $done['pupils'], 'places_made' => $done['places'],
        ]);

        return $done;
    }

    /** By code, by "code - name", or by name. */
    private function subjectFor(string $heading, Collection $subjects): ?Subject
    {
        // Headings come read as SchoolCsv keeps them: "MATH - Mathematics" is "math___mathematics".
        $key = fn (string $v) => str_replace([' ', '-', '.'], '_', mb_strtolower(trim($v)));
        $h = $key($heading);
        $code = explode('___', $h)[0];

        return $subjects->first(fn ($s) => $key($s->code) === $code || $key($s->code) === $h)
            ?? $subjects->first(fn ($s) => $key($s->code.' - '.$s->name) === $h)
            ?? $subjects->first(fn ($s) => $key($s->name) === $h);
    }

    /** @return Student|string the pupil, or why not */
    private function pupilFor(array $data, Collection $roll): Student|string
    {
        $matricule = trim((string) ($data['matricule'] ?? ''));
        if ($matricule !== '') {
            $pupil = Student::where('student_id', $matricule)->first();
            if (! $pupil) {
                return __('no pupil has the matricule :matricule. Import the pupils first.', ['matricule' => $matricule]);
            }

            return $roll->contains('id', $pupil->id) ? $pupil : __(':name is not in this class this year.', ['name' => $pupil->full_name]);
        }
        $name = mb_strtolower(preg_replace('/\s+/', ' ', trim((string) ($data['name'] ?? ''))));
        $found = $roll->filter(fn ($p) => in_array($name, [mb_strtolower($p->full_name), mb_strtolower(trim($p->last_name.' '.$p->first_name)), mb_strtolower(trim($p->first_name.' '.$p->last_name))], true));

        return match ($found->count()) {
            1 => $found->first(),
            0 => __('no pupil of this class has that name: write the matricule.'),
            default => __('two pupils of this class have that name: write the matricule.'),
        };
    }

    /** The class's sheet for the subject, sent for approval with its figures. */
    private function sheet(ClassSection $class, int $subjectId, Sequence $sequence, int $sessionId, int $userId): void
    {
        $places = StudentEnrollment::where('class_section_id', $class->id)->where('academic_session_id', $sessionId)->pluck('id');
        $all = Mark::whereIn('student_enrollment_id', $places)->where('subject_id', $subjectId)->where('sequence_id', $sequence->id)->get();
        $scores = $all->whereNotNull('score')->pluck('score')->map(fn ($v) => (float) $v)->all();
        $pass = (float) (SchoolSetting::current()?->pass_mark ?? 10);
        $sheet = MarksSubmission::firstOrCreate(
            ['class_section_id' => $class->id, 'academic_session_id' => $sessionId, 'subject_id' => $subjectId, 'sequence_id' => $sequence->id],
            ['teacher_id' => $userId, 'status' => 'draft', 'total_students' => 0, 'marks_entered' => 0]
        );
        $was = $sheet->status;
        $sheet->update([
            'status' => 'submitted', 'submitted_at' => now(),
            'total_students' => max($all->count(), $sheet->total_students), 'marks_entered' => $all->filter(fn ($m) => $m->score !== null || $m->is_absent)->count(),
            'class_average' => $scores ? round(array_sum($scores) / count($scores), 2) : null,
            'highest_mark' => $scores ? max($scores) : null, 'lowest_mark' => $scores ? min($scores) : null,
            'pass_rate' => $scores ? round(count(array_filter($scores, fn ($s) => $s >= $pass)) / count($scores) * 100, 2) : null,
        ]);
        if ($was !== 'submitted') {
            MarksWorkflowLog::create(['marks_submission_id' => $sheet->id, 'from_status' => $was, 'to_status' => 'submitted', 'user_id' => $userId,
                'note' => __('Imported from the school\'s paper mark sheet'), 'created_at' => now()]);
        }
    }
}
