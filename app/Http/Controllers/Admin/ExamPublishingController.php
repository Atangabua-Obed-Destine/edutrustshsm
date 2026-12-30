<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\GradeScale;
use App\Models\Mark;
use App\Models\MarksSubmission;
use App\Models\Sequence;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\Term;
use App\Services\MarksWorkflowService;
use App\Services\TermResultCalculator;
use Illuminate\Http\Request;
use RuntimeException;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class ExamPublishingController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'exam-publishing';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('exam-publishing.view', ['index', 'sectionsByForm', 'termsByForm', 'sequencesByFormTerm']),
            static::can('exam-publishing.publish', ['publishSubject']),
            // Each move asks for its own right (MarksWorkflowService).
            static::can('exam-publishing.view', ['bulkTransition']),
            static::can('exam-publishing.unpublish', ['unpublishSubject']),
        ];
    }

    /**
     * Show the Exam Publishing page with filters and optionally loaded data.
     */
    public function index(Request $request, TermResultCalculator $calculator)
    {
        $sessions = AcademicSession::orderByDesc('start_date')->get();
        $forms = Form::active()->forCurrentLevel()->ordered()->get();

        $sessionId = $request->input('academic_session_id');
        $educationSystem = $request->input('education_system') ?: Form::systemOf($forms);
        $formId = $request->input('form_id');
        $classSectionId = $request->input('class_section_id');
        $termId = $request->input('term_id');
        $sequenceId = $request->input('sequence_id');

        if (!$sessionId) {
            $current = AcademicSession::current();
            $sessionId = $current ? $current->id : null;
        }

        $classSections = collect();
        $terms = collect();
        $sequences = collect();

        if ($formId) {
            $classSections = ClassSection::where('form_id', $formId)
                ->where('is_active', true)->orderBy('name')->get();

            $termIds = DB::table('form_sequence')
                ->where('form_id', $formId)
                ->distinct()
                ->pluck('term_id');
            $terms = Term::whereIn('id', $termIds)->orderBy('term_number')->get();
        }

        if ($formId && $termId) {
            $seqIds = DB::table('form_sequence')
                ->where('form_id', $formId)
                ->where('term_id', $termId)
                ->pluck('sequence_id');
            $sequences = Sequence::whereIn('id', $seqIds)->orderBy('sequence_number')->get();
        }

        $filtered = false;
        $subjectRows = collect();
        $stats = null;
        $classSection = null;
        $sequence = null;
        $termSequences = collect();
        $formSubjects = collect();
        $previewStudents = [];
        $subjectSummaries = [];
        $previewPassCount = 0;
        $previewPending = 0;
        $previewFailCount = 0;

        if ($classSectionId && $sequenceId && $sessionId) {
            $filtered = true;
            $classSection = ClassSection::with('form')->find($classSectionId);
            $sequence = Sequence::find($sequenceId);

            if ($classSection && $sequence) {
                // The class of that term. Which term a sequence counts in is
                // on the form's calendar, no longer on the sequence itself.
                $term = Term::find($termId ?: DB::table('form_sequence')->where('form_id', $classSection->form_id)
                    ->where('sequence_id', $sequence->id)->value('term_id'));
                $inClass = fn ($q) => $term ? $q->inTerm($term, (int) $sessionId) : $q->onRoll((int) $sessionId);

                $totalStudents = StudentEnrollment::where('class_section_id', $classSectionId)
                    ->tap($inClass)
                    ->count();

                // Get all subjects configured for this form (deduplicated across streams)
                $formSubjects = DB::table('form_subject')
                    ->join('subjects', 'subjects.id', '=', 'form_subject.subject_id')
                    ->where('form_subject.form_id', $classSection->form_id)
                    ->select(
                        'form_subject.subject_id',
                        'subjects.name as subject_name',
                        'subjects.code as subject_code',
                        DB::raw('MAX(form_subject.coefficient) as coefficient'),
                        DB::raw("MIN(form_subject.type) as type")
                    )
                    ->groupBy('form_subject.subject_id', 'subjects.name', 'subjects.code')
                    ->orderByRaw("MIN(form_subject.type)")
                    ->orderBy('subjects.name')
                    ->get();

                // Build subject rows with marks submission data
                // Get enrollment IDs for this section+session
                $enrollmentIds = StudentEnrollment::where('class_section_id', $classSectionId)
                    ->tap($inClass)
                    ->pluck('id');

                $subjectRows = $formSubjects->map(function ($fs) use ($classSectionId, $sequenceId, $enrollmentIds, $sessionId) {
                    $submission = MarksSubmission::forSession((int) $sessionId)->where('class_section_id', $classSectionId)
                        ->where('subject_id', $fs->subject_id)
                        ->where('sequence_id', $sequenceId)
                        ->first();

                    // Students who registered this subject via Subject Add/Drop
                    $subjectStudentCount = StudentSubject::where('subject_id', $fs->subject_id)
                        ->whereIn('student_enrollment_id', $enrollmentIds)
                        ->count();

                    // Count marks for this subject+section+sequence
                    $marksQuery = Mark::where('subject_id', $fs->subject_id)
                        ->where('sequence_id', $sequenceId)
                        ->whereIn('student_enrollment_id', $enrollmentIds);

                    $withMarks = (clone $marksQuery)->whereNotNull('score')->count();
                    $pass = \App\Models\SchoolSetting::passMark();
                    $passCount = (clone $marksQuery)->where('score', '>=', $pass)->count();
                    $failCount = (clone $marksQuery)->whereNotNull('score')->where('score', '<', $pass)->count();
                    $avgScore = (clone $marksQuery)->whereNotNull('score')->avg('score');

                    return (object) [
                        'subject_id' => $fs->subject_id,
                        'subject_name' => $fs->subject_name,
                        'subject_code' => $fs->subject_code,
                        'coefficient' => $fs->coefficient,
                        'type' => $fs->type,
                        'total_students' => $subjectStudentCount,
                        'with_marks' => $withMarks,
                        'pass_count' => $passCount,
                        'fail_count' => $failCount,
                        'avg_score' => $avgScore !== null ? round($avgScore, 2) : null,
                        'submission_id' => $submission?->id,
                        'workflow_status' => $submission?->status ?? 'none',
                    ];
                });

                // Stats
                $publishedCount = $subjectRows->where('workflow_status', 'published')->count();
                $approvedCount = $subjectRows->where('workflow_status', 'approved')->count();
                $submittedCount = $subjectRows->where('workflow_status', 'submitted')->count();
                $totalSubjects = $subjectRows->count();
                $withMarksCount = $subjectRows->where('with_marks', '>', 0)->count();

                $stats = (object) [
                    'total_subjects' => $totalSubjects,
                    'total_students' => $totalStudents,
                    'published_count' => $publishedCount,
                    'approved_count' => $approvedCount,
                    'submitted_count' => $submittedCount,
                    'with_marks_count' => $withMarksCount,
                ];

                // ── Students Results Preview ──
                // Computed by the SAME service that writes report cards, so the
                // preview cannot drift from what will be saved. It previously
                // carried its own copy of the arithmetic, which used a different
                // subject universe, a different coefficient source, and let
                // subjects a student is NOT registered for change their average.
                // With the marks sent for approval: they are read here before they are approved.
                $computed = $calculator->compute($classSection, Term::findOrFail($termId), (int) $sessionId, true);
                $previewPending = $computed['students']->sum(fn ($s) => collect($s->subjects)->sum(fn ($subject) => count($subject['pending'] ?? [])));

                $termSequences = $computed['sequences'];
                $passMark = $computed['pass_mark'];

                $previewStudents = $computed['students']->values()->map(function ($student, $idx) {
                    $subjects = [];

                    foreach ($student->subjects as $subject) {
                        $subjects[$subject['subject_id']] = [
                            'is_registered' => true,
                            // Absent only where the pupil was marked absent; a
                            // mark not yet entered is a blank, not an absence.
                            'seq_scores' => collect($subject['scores'])
                                ->map(fn ($score, $seqId) => ['score' => $score, 'is_absent' => in_array($seqId, $subject['absent'] ?? [], true), 'pending' => in_array($seqId, $subject['pending'] ?? [], true)])
                                ->all(),
                            'term_avg' => $subject['term_average'],
                            'weighted_score' => $subject['weighted_score'],
                            'grade' => $subject['grade'],
                            'grade_desc' => '',
                        ];
                    }

                    return (object) [
                        'sn' => $idx + 1,
                        'matricule' => $student->student?->student_id,
                        'name' => (string) $student->student?->full_name,
                        'enrollment_id' => $student->enrollment_id,
                        'subjects' => $subjects,
                        'overall_weighted' => $student->total_weighted,
                        'overall_coeff' => $student->total_coefficient,
                        'overall_avg' => $student->average,
                        'overall_grade' => $student->grade,
                        'rank' => $student->rank ?? '-',
                    ];
                })->all();

                // Per-subject summary across the class.
                $subjectSummaries = [];
                foreach ($formSubjects as $fs) {
                    $subjectSummaries[$fs->subject_id] = ['registered' => 0, 'with_marks' => 0, 'pass' => 0, 'fail' => 0];
                }

                foreach ($computed['students'] as $student) {
                    foreach ($student->subjects as $subject) {
                        $id = $subject['subject_id'];
                        $subjectSummaries[$id] ??= ['registered' => 0, 'with_marks' => 0, 'pass' => 0, 'fail' => 0];
                        $subjectSummaries[$id]['registered']++;

                        if ($subject['term_average'] !== null) {
                            $subjectSummaries[$id]['with_marks']++;
                            $subject['term_average'] >= $passMark
                                ? $subjectSummaries[$id]['pass']++
                                : $subjectSummaries[$id]['fail']++;
                        }
                    }
                }

                $previewPassCount = $computed['students']
                    ->filter(fn ($s) => $s->average !== null && $s->average >= $passMark)->count();
                $previewFailCount = $computed['students']
                    ->filter(fn ($s) => $s->average !== null && $s->average < $passMark)->count();
            }
        }

        return view('admin.exam-publishing.index', compact(
            'sessions', 'forms', 'sessionId', 'educationSystem', 'formId',
            'classSectionId', 'termId', 'sequenceId',
            'classSections', 'terms', 'sequences',
            'filtered', 'subjectRows', 'stats',
            'classSection', 'sequence',
            'termSequences', 'formSubjects', 'previewStudents', 'previewPending',
            'subjectSummaries', 'previewPassCount', 'previewFailCount'
        ));
    }

    /**
     * Publish a single subject's marks (approved → published).
     */
    public function publishSubject(Request $request, MarksWorkflowService $workflow)
    {
        $validated = $request->validate([
            'submission_id' => ['required', 'exists:marks_submissions,id'],
        ]);

        $submission = MarksSubmission::findOrFail($validated['submission_id']);

        try {
            $workflow->apply($submission, 'published');
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __(':subject marks published successfully.', [
            'subject' => $submission->subject->name,
        ]));
    }

    /**
     * Unpublish a subject's marks back to approved (published → approved).
     */
    public function unpublishSubject(Request $request, MarksWorkflowService $workflow)
    {
        $validated = $request->validate([
            'submission_id' => ['required', 'exists:marks_submissions,id'],
        ]);

        $submission = MarksSubmission::findOrFail($validated['submission_id']);

        try {
            $workflow->apply($submission, 'unpublished');
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        // Say what follows (round 4, A2): the cards are out of date, and if the
        // marks go back to the teacher, corrections in this class wait.
        return back()->with('success', __(':subject marks unpublished (reverted to approved). The class\'s report cards are now out of date: generate them again before publishing. If these marks are returned to the teacher, mark corrections in this class wait until they are approved again.', [
            'subject' => $submission->subject->name,
        ]));
    }

    /**
     * Bulk transition: move selected subjects to a new workflow state.
     */
    public function bulkTransition(Request $request, MarksWorkflowService $workflow)
    {
        $validated = $request->validate([
            'submission_ids' => ['required', 'array', 'min:1'],
            'submission_ids.*' => ['required', 'exists:marks_submissions,id'],
            'transition_to' => ['required', 'in:submitted,approved,published,returned'],
            'notes' => ['nullable', 'string', 'max:500'],
            'without_mark' => ['nullable', 'integer', 'min:0'],
        ]);
        // Publishing is one right, approving another (round 4, A14).
        abort_unless($request->user()->can(MarksWorkflowService::PERMISSIONS[$validated['transition_to']]), 403);

        $submissions = MarksSubmission::with('subject:id,name')
            ->whereIn('id', $validated['submission_ids'])
            ->get();

        // Pupils without a mark, subject by subject, before the sheets go on.
        if (in_array($validated['transition_to'], ['submitted', 'approved'], true)) {
            $blank = $submissions->filter(fn ($s) => $workflow->can($s, $validated['transition_to']))
                ->mapWithKeys(fn ($s) => [$s->subject?->name ?? '#'.$s->id => $workflow->withoutMark($s)])->filter->isNotEmpty();
            $count = $blank->sum->count();
            if ($count > (int) ($validated['without_mark'] ?? 0)) {
                return back()->with('without_mark', $count)->with('without_mark_for', $validated['submission_ids'])->with('error', __('Not done: pupils have no mark and are not marked absent. :list. Correct the sheets, or tick "Go on without these marks" and apply again.', [
                    'list' => $blank->map(fn ($names, $subject) => $subject.': '.$names->take(8)->implode(', ').($names->count() > 8 ? '…' : ''))->implode('; '),
                ]));
            }
        }

        try {
            $result = $workflow->applyMany($submissions, $validated['transition_to'], $validated['notes'] ?? null);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        $message = trans_choice(
            ':count subject transitioned to :status.|:count subjects transitioned to :status.',
            $result['applied'],
            ['count' => $result['applied'], 'status' => __(ucfirst($workflow->targetStatus($validated['transition_to'])))]
        );

        // Skipped subjects are named rather than silently dropped.
        if ($result['skipped']) {
            $message .= ' '.__(':count skipped (invalid state): :names', [
                'count' => count($result['skipped']),
                'names' => implode(', ', $result['skipped']),
            ]);
        }

        return back()->with($result['skipped'] ? 'error' : 'success', $message);
    }

    /**
     * AJAX endpoints (reuse marks controller patterns).
     */
    public function sectionsByForm(Form $form)
    {
        return response()->json(
            ClassSection::where('form_id', $form->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
        );
    }

    public function termsByForm(Form $form)
    {
        $termIds = DB::table('form_sequence')
            ->where('form_id', $form->id)
            ->distinct()
            ->pluck('term_id');
        return response()->json(Term::whereIn('id', $termIds)->orderBy('term_number')->get(['id', 'name', 'is_current']));
    }

    public function sequencesByFormTerm(Form $form, Term $term)
    {
        $seqIds = DB::table('form_sequence')
            ->where('form_id', $form->id)
            ->where('term_id', $term->id)
            ->pluck('sequence_id');
        return response()->json(Sequence::whereIn('id', $seqIds)->orderBy('sequence_number')->get(['id', 'name']));
    }
}
