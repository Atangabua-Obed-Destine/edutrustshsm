<?php

namespace App\Services\Migration;

use App\Models\ClassSection;
use App\Models\NurseryAssessment;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Services\NurseryAssessmentService;
use App\Support\SchoolCsv;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A nursery class's ratings for a term the school kept on paper before it
 * joined: a child a line, a competence a column, A / D / N in the boxes. They
 * are saved through the same sheet the teacher fills in, so the report and
 * its publishing work as for any term.
 */
class NurseryRatingsImport
{
    private const WORDS = [
        NurseryAssessment::ACQUIRED => ['a', 'acquired', 'acquis', 'yes', 'oui', '3'],
        NurseryAssessment::DEVELOPING => ['d', 'ip', 'ec', 'developing', 'in progress', 'en cours', 'en cours d\'acquisition', '2'],
        NurseryAssessment::NOT_YET => ['n', 'na', 'not yet', 'non acquis', 'no', 'non', '1'],
    ];

    public function __construct(private NurseryAssessmentService $nursery) {}

    /** @return Collection<int, \App\Models\NurseryCompetence> */
    public function competences(ClassSection $class): Collection
    {
        return $this->nursery->competencesFor($class->form)->flatMap(fn ($area) => $area->competences)->values();
    }

    public function template(ClassSection $class, Term $term, int $sessionId): string
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "sep=,\n");
        SchoolCsv::put($out, array_merge(['matricule', 'name'], $this->competences($class)->map(fn ($c) => 'C'.$c->id.' - '.mb_strimwidth($c->description, 0, 60, '…'))->all(),
            ['remark', 'days_present', 'days_absent']));
        foreach (app(MarkSheetImport::class)->pupils($class, $term, $sessionId) as $pupil) {
            SchoolCsv::put($out, [$pupil->student_id, $pupil->full_name]);
        }
        rewind($out);

        return stream_get_contents($out);
    }

    /** @return array{children: int, ratings: int, places: int, errors: list<string>} */
    public function import(ClassSection $class, Term $term, int $sessionId, string $path, int $userId): array
    {
        $done = ['children' => 0, 'ratings' => 0, 'places' => 0, 'errors' => []];
        [$headers, $rows] = SchoolCsv::read($path, ['student_id' => 'matricule', 'mat' => 'matricule', 'nom' => 'name', 'remarks' => 'remark', 'comment' => 'remark']);
        $competences = $this->competences($class)->keyBy('id');
        $columns = [];
        foreach ($headers as $i => $heading) {
            if (in_array($heading, ['matricule', 'name', 'remark', 'days_present', 'days_absent', 'no', '#'], true)) {
                continue;
            }
            // As SchoolCsv keeps headings: "C12 - Names colours" is "c12___names_colours".
            $key = fn (string $v) => str_replace([' ', '-', '.'], '_', mb_strtolower(trim($v)));
            $id = preg_match('/^c(\d+)(?![0-9])/i', trim($heading), $m) ? (int) $m[1] : null;
            $competence = $id ? $competences->get($id) : $competences->first(fn ($c) => $key($c->description) === $key($heading));
            if (! $competence) {
                $done['errors'][] = __('Column ":heading" is not a competence of :class. Use the template.', ['heading' => $heading, 'class' => $class->name]);

                continue;
            }
            $columns[$i] = $competence->id;
        }
        if ($done['errors']) {
            return $done;
        }

        $roll = app(MarkSheetImport::class)->pupils($class, $term, $sessionId);
        $sheets = [];
        foreach ($rows as $line => $row) {
            $data = SchoolCsv::combine($headers, $row);
            if (implode('', $data) === '') {
                continue;
            }
            $label = trim(($data['matricule'] ?? '').' '.($data['name'] ?? '')) ?: '—';
            $matricule = trim((string) ($data['matricule'] ?? ''));
            $child = $matricule !== '' ? $roll->firstWhere('student_id', $matricule) : $roll->first(fn ($p) => mb_strtolower($p->full_name) === mb_strtolower(trim((string) ($data['name'] ?? ''))));
            if (! $child) {
                $done['errors'][] = __('Line :line (:name): no child of this class has that matricule or name.', ['line' => $line, 'name' => $label]);

                continue;
            }
            $ratings = [];
            foreach ($columns as $i => $competenceId) {
                $value = mb_strtolower(trim((string) ($row[$i] ?? '')));
                if ($value === '') {
                    continue;
                }
                $rating = collect(self::WORDS)->search(fn ($words) => in_array($value, $words, true));
                if (! $rating) {
                    $done['errors'][] = __('Line :line (:name): ":value" is not a rating. Write A (acquired), D (developing) or N (not yet).', ['line' => $line, 'name' => $label, 'value' => $value]);

                    continue 2;
                }
                $ratings[$competenceId] = $rating;
            }
            $days = fn ($key) => ($v = trim((string) ($data[$key] ?? ''))) === '' ? null : (ctype_digit($v) ? (int) $v : false);
            if ($days('days_present') === false || $days('days_absent') === false) {
                $done['errors'][] = __('Line :line (:name): days present and absent are whole numbers.', ['line' => $line, 'name' => $label]);

                continue;
            }
            $sheets[$child->id] = [$ratings, ['class_teacher_remark' => trim((string) ($data['remark'] ?? '')) ?: null, 'days_present' => $days('days_present'), 'days_absent' => $days('days_absent')]];
        }
        if ($done['errors'] || $sheets === []) {
            $done['errors'] = $done['errors'] ?: [__('The file has no ratings in it.')];

            return $done;
        }

        try {
            DB::transaction(function () use ($sheets, $class, $term, $sessionId, $userId, &$done) {
                foreach ($sheets as $studentId => [$ratings, $report]) {
                    [$place, $made] = TermPlace::for($studentId, $class, $term, $sessionId);
                    $done['places'] += $made ? 1 : 0;
                    $done['ratings'] += $this->nursery->save($place, $term, $ratings, $report, $userId);
                    $done['children']++;
                }
            });
        } catch (\RuntimeException $e) {
            return ['children' => 0, 'ratings' => 0, 'places' => 0, 'errors' => [\App\Support\Refusal::says($e)]];
        }
        \App\Models\AuditLog::log('ratings_imported', ClassSection::class, $class->id, null, ['term' => $term->name, 'children' => $done['children'], 'ratings' => $done['ratings']]);

        return $done;
    }
}
