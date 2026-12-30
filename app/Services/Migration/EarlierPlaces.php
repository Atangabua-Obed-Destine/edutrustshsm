<?php

namespace App\Services\Migration;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\ClassSection;
use App\Models\Mark;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Term;
use App\Models\TermResult;
use App\Services\StudentExitService;
use App\Support\PupilAlreadyRegistered;
use App\Support\SchoolCsv;
use Illuminate\Support\Facades\DB;

/**
 * Where pupils were in the terms of this year that ended before the school
 * joined, when it is not where they are now.
 *
 * A school that joins in the second or third term registers today's pupils
 * with the pupil import, and they are taken to have been in the same class all
 * year. Only the exceptions are listed here: a pupil who changed class, and a
 * pupil who has left since (they are on the old mark sheets but not on today's
 * roll). Each line gives the class and the terms the pupil was in it; a pupil
 * who has left also gives the day they left, and is recorded as gone.
 * Places made here are closed (completed): they bill nothing.
 */
class EarlierPlaces
{
    public const COLUMNS = ['matricule', 'last_name', 'first_name', 'gender', 'date_of_birth', 'class', 'terms', 'left_on', 'left_how', 'reason'];

    private const ALIASES = [
        'student_id' => 'matricule', 'mat' => 'matricule', 'nom' => 'last_name', 'surname' => 'last_name', 'prenom' => 'first_name', 'prénom' => 'first_name',
        'sex' => 'gender', 'sexe' => 'gender', 'dob' => 'date_of_birth', 'date_de_naissance' => 'date_of_birth', 'classe' => 'class', 'class_name' => 'class',
        'term' => 'terms', 'trimestre' => 'terms', 'trimestres' => 'terms', 'left' => 'left_on', 'date_left' => 'left_on', 'date_de_depart' => 'left_on',
        'how' => 'left_how', 'exit' => 'left_how', 'why' => 'reason', 'motif' => 'reason',
    ];

    public function template(): string
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "sep=,\n");
        SchoolCsv::put($out, self::COLUMNS);
        SchoolCsv::put($out, ['', 'Ngwa', 'Peter', 'M', '14/03/2012', 'Form 2 A', '1 2', '15/01/2027', 'transferred', 'Family moved to Douala']);
        SchoolCsv::put($out, ['5SNPS260014', '', '', '', '', 'Form 2 B', '1', '', '', '']);
        rewind($out);

        return stream_get_contents($out);
    }

    /** @return array{pupils: int, places: int, moved: int, made: int, left: int, errors: list<string>} */
    public function import(string $path): array
    {
        $done = ['pupils' => 0, 'places' => 0, 'moved' => 0, 'made' => 0, 'left' => 0, 'errors' => []];
        $session = AcademicSession::current();
        $now = Term::current();
        if (! $session || ! $now) {
            $done['errors'][] = __('Set the current school year and term first.');

            return $done;
        }
        $earlier = Term::where('term_number', '<', $now->term_number)->orderBy('term_number')->get();
        if ($earlier->isEmpty()) {
            $done['errors'][] = __('The school joins in the first term: there are no earlier terms to fill in.');

            return $done;
        }

        [$headers, $rows] = SchoolCsv::read($path, self::ALIASES);
        $missing = array_diff(['class', 'terms'], $headers);
        if ($missing) {
            $done['errors'][] = __('The file has no column for: :columns. Start from the template.', ['columns' => implode(', ', $missing)]);

            return $done;
        }

        $classes = ClassSection::with('form')->get();
        $plan = [];
        foreach ($rows as $line => $row) {
            $d = array_map(fn ($v) => SchoolCsv::oneLine((string) $v), SchoolCsv::combine($headers, $row));
            if (implode('', $d) === '') {
                continue;
            }
            $label = trim(($d['matricule'] ?? '').' '.($d['last_name'] ?? '').' '.($d['first_name'] ?? '')) ?: '—';
            $problems = [];

            $class = $classes->first(fn ($c) => mb_strtolower(preg_replace('/\s+/', ' ', $c->name)) === mb_strtolower(preg_replace('/\s+/', ' ', $d['class'] ?? '')));
            if (! $class) {
                $problems[] = __('there is no class called ":value"', ['value' => $d['class'] ?? '']);
            }

            $terms = collect(preg_split('/[^0-9]+/', $d['terms'] ?? '', -1, PREG_SPLIT_NO_EMPTY))->map(fn ($n) => (int) $n)->unique();
            if ($terms->isEmpty()) {
                $problems[] = __('write the terms the pupil was in that class, for example "1" or "1 2"');
            }
            foreach ($terms as $n) {
                if (! $earlier->contains('term_number', $n)) {
                    $problems[] = $n >= $now->term_number
                        ? __('term :n is not over: today\'s places come from the pupil import', ['n' => $n])
                        : __('there is no term :n', ['n' => $n]);
                }
            }

            $pupil = $this->pupil($d);
            $make = null;
            if (! $pupil) {
                $dob = SchoolCsv::date($d['date_of_birth'] ?? '');
                $gender = match (mb_strtolower($d['gender'] ?? '')) { 'm', 'male', 'boy', 'masculin', 'garçon', 'garcon' => 'male', 'f', 'female', 'girl', 'féminin', 'feminin', 'fille' => 'female', default => null };
                if (($d['matricule'] ?? '') !== '' && ($d['last_name'] ?? '') === '') {
                    $problems[] = __('no pupil has the matricule :matricule: give the name, sex and date of birth to register a pupil who has left', ['matricule' => $d['matricule']]);
                } elseif (($d['last_name'] ?? '') === '' || ($d['first_name'] ?? '') === '' || ! $dob || ! $gender) {
                    $problems[] = __('a pupil not registered here needs a last name, a first name, the sex (M or F) and the date of birth (DD/MM/YYYY)');
                } elseif (($d['matricule'] ?? '') === '' && ! Batch::query()->exists()) {
                    $problems[] = __('give a matricule, or set up a batch so one can be made');
                } else {
                    $make = ['first_name' => $d['first_name'], 'last_name' => $d['last_name'], 'gender' => $gender, 'date_of_birth' => $dob->toDateString()];
                }
            }

            $leftOn = null;
            if (($d['left_on'] ?? '') !== '') {
                $leftOn = SchoolCsv::date($d['left_on']);
                if (! $leftOn || $leftOn->isFuture()) {
                    $problems[] = __('the day the pupil left ":value" is not a past date (use DD/MM/YYYY)', ['value' => $d['left_on']]);
                }
                if ($pupil && StudentEnrollment::where('student_id', $pupil->id)->where('academic_session_id', $session->id)->where('status', 'active')->exists()) {
                    $problems[] = __(':name is on the roll this term: record their leaving on their own page', ['name' => $pupil->full_name]);
                }
            } elseif ($make) {
                $problems[] = __('a pupil who is not on today\'s roll has left: give the day they left');
            }
            $how = mb_strtolower($d['left_how'] ?? '') ?: StudentExitService::WITHDRAWN;
            $how = ['transfer' => 'transferred', 'expulsion' => 'expelled', 'withdrawal' => 'withdrawn', 'retiré' => 'withdrawn', 'transféré' => 'transferred', 'exclu' => 'expelled'][$how] ?? $how;
            if ($leftOn && ! in_array($how, [StudentExitService::WITHDRAWN, StudentExitService::TRANSFERRED, StudentExitService::EXPELLED], true)) {
                $problems[] = __('how the pupil left ":value" should be withdrawn, transferred or expelled', ['value' => $d['left_how']]);
            }

            if ($pupil && $class) {
                foreach ($terms as $n) {
                    $term = $earlier->firstWhere('term_number', $n);
                    $there = $term ? StudentEnrollment::where('student_id', $pupil->id)->where('academic_session_id', $session->id)->where('term_id', $term->id)->first() : null;
                    if ($there && $there->class_section_id !== $class->id && $this->hasWork($there)) {
                        $problems[] = __('in term :n :name already has marks in another class: correct those first', ['n' => $n, 'name' => $pupil->full_name]);
                    }
                }
            }

            if ($problems) {
                $done['errors'][] = __('Line :line (:name): :problems', ['line' => $line, 'name' => $label, 'problems' => implode('; ', $problems)]);

                continue;
            }
            $plan[] = compact('pupil', 'make', 'class', 'terms', 'leftOn', 'how', 'd');
        }
        if ($done['errors'] || $plan === []) {
            if (! $done['errors']) {
                $done['errors'][] = __('The file has no lines in it.');
            }

            return $done;
        }

        DB::transaction(function () use ($plan, $earlier, $session, &$done) {
            $exits = app(StudentExitService::class);
            foreach ($plan as $p) {
                $pupil = $p['pupil'] ?? Student::create($p['make'] + [
                    'student_id' => ($p['d']['matricule'] ?? '') !== '' ? $p['d']['matricule'] : Student::nextMatricule(Batch::query()->latest('id')->first()),
                    'batch_id' => Batch::query()->latest('id')->value('id'), 'nationality' => 'Cameroonian', 'status' => 'active',
                    'admission_date' => $session->start_date ?? now()->toDateString(),
                ]);
                $done['made'] += $p['pupil'] ? 0 : 1;
                foreach ($p['terms'] as $n) {
                    $term = $earlier->firstWhere('term_number', $n);
                    $there = StudentEnrollment::where('student_id', $pupil->id)->where('academic_session_id', $session->id)->where('term_id', $term->id)->first();
                    if ($there && $there->class_section_id === $p['class']->id) {
                        continue;
                    }
                    if ($there) {
                        $there->update(['class_section_id' => $p['class']->id, 'stream_id' => $p['class']->stream_id]);
                        StudentSubject::where('student_enrollment_id', $there->id)->delete();
                        $there->syncCoreSubjects();
                        $done['moved']++;

                        continue;
                    }
                    $place = StudentEnrollment::create([
                        'student_id' => $pupil->id, 'academic_session_id' => $session->id, 'term_id' => $term->id, 'class_section_id' => $p['class']->id,
                        'stream_id' => $p['class']->stream_id, 'residence_type' => 'day',
                        'enrollment_date' => $term->start_date ?? $session->start_date ?? now()->toDateString(), 'status' => 'completed',
                    ]);
                    $place->syncCoreSubjects();
                    $done['places']++;
                }
                if ($p['leftOn'] && ! in_array($pupil->status, ['withdrawn', 'transferred', 'expelled'], true)) {
                    $exits->record($pupil, $p['how'], $p['leftOn']->toDateString(), ($p['d']['reason'] ?? '') ?: __('Left before the school joined the system'));
                    $done['left']++;
                }
                $done['pupils']++;
            }
        });

        \App\Models\AuditLog::log('earlier_places_imported', Student::class, null, null, array_diff_key($done, ['errors' => 1]));

        return $done;
    }

    private function pupil(array $d): ?Student
    {
        if (($d['matricule'] ?? '') !== '') {
            return Student::where('student_id', $d['matricule'])->first();
        }
        $dob = SchoolCsv::date($d['date_of_birth'] ?? '');

        return $dob ? PupilAlreadyRegistered::find($d['first_name'] ?? '', $d['last_name'] ?? '', $dob) : null;
    }

    private function hasWork(StudentEnrollment $place): bool
    {
        return Mark::where('student_enrollment_id', $place->id)->exists() || TermResult::where('student_enrollment_id', $place->id)->exists();
    }
}
