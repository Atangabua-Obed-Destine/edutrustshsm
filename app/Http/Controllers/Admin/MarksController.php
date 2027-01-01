<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\GradeScale;
use App\Models\Mark;
use App\Models\MarkCorrection;
use App\Models\MarksEntryDeadline;
use App\Models\MarksSubmission;
use App\Models\Sequence;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Term;
use App\Models\SchoolSetting;
use App\Services\MarkDuties;
use App\Services\MarksWorkflowService;
use Illuminate\Http\Request;
use RuntimeException;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class MarksController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'marks-entry';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            // A staff duty opens the sheets it reaches to someone whose role does not (MarkDuties).
            static::can('marks-entry.view|'.MarkDuties::ABILITY, ['index', 'subjectsByForm', 'termsByForm', 'sequencesByFormTerm', 'sectionsByForm']),
            static::can('marks-entry.enter|'.MarkDuties::ABILITY, ['save', 'submit', 'competence']),
            static::can('marks-entry.edit', ['approve', 'returnMarks']),
            static::can('results-control.correct', ['correct']),
        ];
    }

    /**
     * Marks entry page — cascading filter + marks grid.
     */
    public function index(Request $request)
    {
        $sessions = AcademicSession::orderByDesc('start_date')->get();
        // A nursery class has no marks to enter; it is assessed by competence.
        $scope = app(MarkDuties::class);
        $user = auth()->user();
        $forms = $scope->scopeForms(Form::active()->forCurrentLevel()->where('level', '!=', 'nursery'), $user)->ordered()->get();
        $nurseryClasses = $scope->scopeForms(Form::active()->forCurrentLevel()->where('level', 'nursery'), $user)->count();

        $sessionId = $request->input('academic_session_id');
        $educationSystem = $request->input('education_system') ?: Form::systemOf($forms);
        $formId = $request->input('form_id');
        $classSectionId = $request->input('class_section_id');
        $subjectId = $request->input('subject_id');
        $termId = $request->input('term_id');
        $sequenceId = $request->input('sequence_id');

        // Default to current session
        if (!$sessionId) {
            $current = AcademicSession::current();
            $sessionId = $current ? $current->id : null;
        }

        // Cascading data for pre-selected filters
        $classSections = collect();
        $subjects = collect();
        $terms = collect();
        $sequences = collect();

        if ($formId) {
            $classSections = $scope->scopeSections(ClassSection::where('form_id', $formId)
                ->where('is_active', true), $user)->orderBy('name')->get();

            // Subjects enrolled for this form (via form_subject pivot), and
            // for a teacher only the ones they teach in the chosen section.
            $subjects = Subject::where('is_active', true)
                ->whereHas('forms', fn ($q) => $q->where('forms.id', $formId))
                ->when($scope->restricted($user), fn ($q) => $q->whereIn('id', $classSectionId
                    ? ($scope->subjectIdsIn($user, (int) $classSectionId) ?: [0])
                    : ($scope->subjectIdsAnywhere($user) ?: [0])))
                ->orderBy('name')->get();

            // Terms that have sequences enrolled for this form (via form_sequence)
            $termIds = DB::table('form_sequence')
                ->where('form_id', $formId)
                ->distinct()
                ->pluck('term_id');
            $terms = Term::whereIn('id', $termIds)->orderBy('term_number')->get();
        }

        if ($formId && $termId) {
            // Sequences enrolled for this form + term
            $seqIds = DB::table('form_sequence')
                ->where('form_id', $formId)
                ->where('term_id', $termId)
                ->pluck('sequence_id');
            $sequences = Sequence::whereIn('id', $seqIds)->orderBy('sequence_number')->get();
        }

        // Load marks grid data if all filters are set
        $enrollments = collect();
        $existingMarks = collect();
        $submission = null;
        $gradeScales = collect();
        $classSection = null;
        $subject = null;
        $sequence = null;
        $filtered = false;
        $coefficient = null;

        if ($classSectionId && $subjectId && ! $scope->mayOpen($user, (int) $classSectionId, (int) $subjectId)) {
            abort(403, __('This subject in this class is not assigned to you.'));
        }

        if ($classSectionId && $subjectId && $sequenceId && $sessionId) {
            $filtered = true;
            $classSection = ClassSection::with('form')->find($classSectionId);
            $subject = Subject::find($subjectId);
            $sequence = Sequence::with('term')->find($sequenceId);

            if ($classSection && $subject && $sequence) {
                // Get coefficient from form_subject
                $formSubject = DB::table('form_subject')
                    ->where('form_id', $classSection->form_id)
                    ->where('subject_id', $subjectId)
                    ->when($classSection->stream_id, fn ($q) => $q->orderByRaw('stream_id = ? DESC', [$classSection->stream_id]))
                    ->first();
                $coefficient = $formSubject->coefficient ?? 1;

                // Auto-sync core subjects so students appear without visiting subject-add-drop
                StudentEnrollment::syncCoreSubjectsForClass($classSectionId, $sessionId);

                // Get enrolled students who have this subject
                // Everyone who was in class that term, moved on or promoted since
                $enrollments = StudentEnrollment::with('student')
                    ->where('class_section_id', $classSectionId)
                    ->where('academic_session_id', $sessionId)
                    ->where('term_id', $termId)
                    ->whereIn('status', StudentEnrollment::YEAR_ROLL_STATUSES)
                    ->whereHas('studentSubjects', fn ($q) => $q->where('subject_id', $subjectId))
                    ->get()
                    ->sortBy(fn ($e) => $e->student->last_name . ' ' . $e->student->first_name)
                    ->values();

                // Existing marks
                $existingMarks = Mark::where('subject_id', $subjectId)
                    ->where('sequence_id', $sequenceId)
                    ->whereIn('student_enrollment_id', $enrollments->pluck('id'))
                    ->get()
                    ->keyBy('student_enrollment_id');

                // Get/create submission tracker
                $submission = MarksSubmission::firstOrCreate(
                    [
                        'class_section_id' => $classSectionId,
                        'academic_session_id' => $sessionId,
                        'subject_id' => $subjectId,
                        'sequence_id' => $sequenceId,
                    ],
                    [
                        'teacher_id' => $this->sheetTeacher((int) $classSectionId, (int) $subjectId),
                        'status' => 'draft',
                        'total_students' => $enrollments->count(),
                        'marks_entered' => 0,
                    ]
                );

                $gradeScales = GradeScale::orderByDesc('min_mark')->get();
            }
        }

        // Pupils on the sheet with no mark and not marked absent, by name:
        // shown before it is submitted and again before it is approved.
        $withoutMark = $submission && in_array($submission->status, ['draft', 'returned', 'submitted'], true)
            ? app(MarksWorkflowService::class)->withoutMark($submission) : collect();

        // Recent submissions for current session — a teacher's own only.
        $recentSubmissions = MarksSubmission::with(['classSection.form', 'subject', 'sequence', 'teacher'])
            ->forSession($sessionId ? (int) $sessionId : null)
            ->when($scope->restricted($user), fn ($q) => $q->whereIn('class_section_id', $scope->sectionIds($user) ?: [0]))
            ->with('typist')
            ->orderByDesc('updated_at')
            ->limit(15)
            ->get();

        // The term each of them counts in is on the form's calendar, not on
        // the sequence: the link had none and opened "No students found" (A17).
        $termOf = DB::table('form_sequence')->whereIn('sequence_id', $recentSubmissions->pluck('sequence_id'))
            ->get(['form_id', 'sequence_id', 'term_id'])->mapWithKeys(fn ($r) => [$r->form_id.':'.$r->sequence_id => $r->term_id]);

        $maxMark = (float) (SchoolSetting::current()?->max_mark ?? 20);
        $passMark = (float) (SchoolSetting::current()?->pass_mark ?? 10);

        // The subjects this user teaches, as cards, as in the reference
        // system's "My Assigned Courses": a teacher opens a grid with one tap
        // instead of seven dropdowns. Someone who teaches nothing (the head,
        // the secretary) keeps the filters.
        $current = AcademicSession::current();
        $cardTerms = Term::whereIn('id', DB::table('form_sequence')->distinct()->pluck('term_id'))->orderBy('term_number')->get();
        $cardsTerm = $cardTerms->firstWhere('id', (int) ($request->input('cards_term') ?: $termId))
            ?? $cardTerms->firstWhere('id', Term::current()?->id)
            ?? $cardTerms->first();
        $cards = $current && (int) $sessionId === (int) $current->id
            ? app(\App\Services\TeacherSubjects::class)->cards($user, $current, $cardsTerm)
            : collect();
        $showDone = $request->boolean('show_done');
        $leftOpen = $cards->isEmpty() || $filtered ? collect() : app(\App\Services\TeacherSubjects::class)->leftOpen($user, $current, Term::current());

        // When entry closes for this sequence this year, and what was
        // corrected on this sheet after approval.
        $deadline = $sequenceId && $sessionId ? MarksEntryDeadline::for((int) $sessionId, (int) $sequenceId) : null;
        $corrections = $submission
            ? MarkCorrection::where('marks_submission_id', $submission->id)->with(['mark.enrollment.student', 'correctedBy'])->latest('id')->get()
            : collect();

        // The competency report card says what was assessed (Settings, Report cards).
        $asksCompetence = $submission && $classSection && \App\Services\CompetenceCard::asks($classSection->form);
        $competencesBefore = $asksCompetence ? app(\App\Services\CompetenceCard::class)->before($classSection, (int) $subjectId) : collect();

        // Where the office types this sheet alone, its teacher reads it only.
        $typedByOffice = $classSectionId && $subjectId ? $scope->lockedBy((int) $classSectionId, (int) $subjectId) : null;
        $mayType = ! $classSectionId || ! $subjectId || $scope->mayType($user, (int) $classSectionId, (int) $subjectId);

        return view('admin.marks.index', compact('typedByOffice', 'mayType', 'asksCompetence', 'competencesBefore', 'maxMark', 'passMark', 'deadline', 'corrections',
            'sessions', 'forms', 'sessionId', 'educationSystem', 'formId',
            'classSectionId', 'subjectId', 'termId', 'sequenceId',
            'classSections', 'subjects', 'terms', 'sequences',
            'enrollments', 'existingMarks', 'submission', 'gradeScales',
            'classSection', 'subject', 'sequence', 'filtered', 'coefficient',
            'recentSubmissions', 'termOf', 'withoutMark'
        , 'nurseryClasses', 'leftOpen', 'cards', 'cardsTerm', 'cardTerms', 'showDone', 'current'));
    }

    /**
     * AJAX — subjects enrolled for a form.
     */
    public function subjectsByForm(Form $form)
    {
        $scope = app(MarkDuties::class);
        $user = auth()->user();
        $sectionId = request()->integer('class_section_id');
        $subjects = Subject::where('is_active', true)
            ->whereHas('forms', fn ($q) => $q->where('forms.id', $form->id))
            ->when($scope->restricted($user), fn ($q) => $q->whereIn('id', $sectionId
                ? ($scope->subjectIdsIn($user, $sectionId) ?: [0])
                : ($scope->subjectIdsAnywhere($user) ?: [0])))
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        return response()->json($subjects->map(fn ($s) => [
            'id' => $s->id,
            'label' => $s->name . ' (' . $s->code . ')',
        ]));
    }

    /**
     * AJAX — terms that have sequences enrolled for a form.
     */
    public function termsByForm(Form $form)
    {
        $termIds = DB::table('form_sequence')
            ->where('form_id', $form->id)
            ->distinct()
            ->pluck('term_id');

        $terms = Term::whereIn('id', $termIds)->orderBy('term_number')->get(['id', 'name', 'is_current']);

        return response()->json($terms);
    }

    /**
     * AJAX — sequences enrolled for a form + term.
     */
    public function sequencesByFormTerm(Form $form, Term $term)
    {
        $seqIds = DB::table('form_sequence')
            ->where('form_id', $form->id)
            ->where('term_id', $term->id)
            ->pluck('sequence_id');

        $sequences = Sequence::whereIn('id', $seqIds)->orderBy('sequence_number')->get(['id', 'name']);

        // How that sheet stands, so the page can open on the first one still
        // to be filled in (round 4, section 5, 1).
        $section = request()->integer('class_section_id');
        $subject = request()->integer('subject_id');
        $sheets = $section && $subject && app(MarkDuties::class)->mayOpen(auth()->user(), $section, $subject)
            ? MarksSubmission::forSession(request()->integer('academic_session_id') ?: null)->where('class_section_id', $section)->where('subject_id', $subject)->get()->keyBy('sequence_id')
            : null;

        return response()->json($sequences->map(function ($sequence) use ($sheets) {
            $sheet = $sheets?->get($sequence->id);

            return ['id' => $sequence->id, 'name' => $sequence->name] + ($sheets === null ? [] : [
                'state' => \App\Services\TeacherSubjects::badge(['status' => $sheet?->status ?? 'none', 'entered' => (int) $sheet?->marks_entered], (int) $sheet?->total_students)[0],
                'waiting' => in_array($sheet?->status ?? 'none', ['none', 'draft', 'returned'], true),
            ]);
        }));
    }

    /**
     * AJAX — sections for a form.
     */
    public function sectionsByForm(Form $form)
    {
        $sections = app(MarkDuties::class)->scopeSections(ClassSection::where('form_id', $form->id), auth()->user())
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json($sections);
    }

    /**
     * Save marks (batch update).
     */
    public function save(Request $request, MarksWorkflowService $workflow)
    {
        $settings = SchoolSetting::current();
        $maxMark = (float) ($settings?->max_mark ?? 20);

        $validated = $request->validate([
            'class_section_id' => ['required', 'exists:class_sections,id'],
            'subject_id' => ['required', 'exists:subjects,id'],
            'sequence_id' => ['required', 'exists:sequences,id'],
            'marks' => ['required', 'array'],
            'marks.*.enrollment_id' => ['required', 'exists:student_enrollments,id'],
            // Bounds come from School Settings, not a hardcoded /20. How fine
            // a mark may be is judged below, pupil by pupil: a third decimal
            // refused here lost the whole sheet and named nobody.
            'marks.*.score' => ['nullable', 'numeric', 'min:0', 'max:'.$maxMark],
            'marks.*.is_absent' => ['nullable'],
            // The value each box had when the page was drawn, and whether
            // blanks may erase saved marks.
            'marks.*.was' => ['nullable', 'string', 'max:12'],
            'clear_blanks' => ['nullable', 'boolean'],
            'competence' => ['nullable', 'string', 'max:300'],
        ]);

        $this->mayTypeOr403((int) $validated['class_section_id'], (int) $validated['subject_id']);

        // Every pupil in the batch must belong to the class being marked.
        $rows = StudentEnrollment::whereIn('id', collect($validated['marks'])->pluck('enrollment_id'))
            ->get(['id', 'class_section_id', 'academic_session_id', 'term_id']);
        if ($rows->contains(fn ($r) => (int) $r->class_section_id !== (int) $validated['class_section_id'])) {
            return back()->with('error', __('Some of these pupils are not in this class. Reload the page and try again.'));
        }
        // The sheet is of the year its pupils are in, not of today's year:
        // last year's marks used to be filed on this year's sheet, past an
        // approval already given (round 4, A5).
        if ($rows->pluck('academic_session_id')->unique()->count() !== 1) {
            return back()->with('error', __('These pupils are not all of one school year. Reload the page and try again.'));
        }
        $sessionId = (int) $rows->first()->academic_session_id;

        // Marks that have cleared review are not editable here. Saving used to
        // overwrite approved and published marks and reset them to draft, while
        // the submission still read "published" — the two then disagreed about
        // what state the class's results were in, and report cards silently
        // changed underneath parents who had already seen them.
        $existing = MarksSubmission::forSession($sessionId)
            ->where('class_section_id', $validated['class_section_id'])
            ->where('subject_id', $validated['subject_id'])
            ->where('sequence_id', $validated['sequence_id'])
            ->first();

        if ($existing && ! $workflow->isEditable($existing)) {
            return back()->with('error', __(
                'These marks are :status and can no longer be edited. Return them to the teacher first.',
                ['status' => __(ucfirst($existing->status))]
            ));
        }

        if ($closed = $this->entryClosed((int) $validated['sequence_id'], $sessionId)) {
            return back()->with('error', $closed);
        }

        $gradeScales = GradeScale::orderByDesc('min_mark')->get();

        // Two teachers on one sheet (paxhitestbed round 4, U7, R4, R8). No
        // clock decides it: each row sends the value its box had when the
        // page was drawn ("was"), and the three values say who changed what.
        //  - mine == saved: nothing to do;
        //  - mine == was: this teacher did not touch it, whatever is saved now;
        //  - saved == was: nobody else changed it: write (a blank box still
        //    needs "erase saved marks left blank");
        //  - otherwise both changed it: ask, with mine beside the saved value.
        // The answer is the confirmation: "Keep mine" writes even a blank or
        // an absence. Only rows that change are written.
        $fmt = fn (?float $v) => $v === null ? '' : rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $resolve = (array) $request->input('resolve', []);   // enrollment id => mine | saved
        // Rows already asked about: sent again unanswered, they are asked again.
        $asked = array_map('intval', array_keys(array_filter((array) $request->input('asked', []))));
        $names = StudentEnrollment::with('student')->whereIn('id', collect($validated['marks'])->pluck('enrollment_id'))->get()
            ->mapWithKeys(fn ($e) => [$e->id => $e->student?->full_name ?? '#'.$e->id]);
        $conflicts = [];
        $blankOverSaved = [];
        $unfit = [];

        DB::transaction(function () use ($validated, $gradeScales, $request, $fmt, $resolve, $asked, $names, $rows, $sessionId, &$conflicts, &$blankOverSaved, &$unfit) {
            // Run again on a deadlock (two first saves of one sheet at once):
            // start each attempt clean.
            $conflicts = [];
            $blankOverSaved = [];
            $unfit = [];
            $saved = Mark::with('enteredBy')->whereIn('student_enrollment_id', collect($validated['marks'])->pluck('enrollment_id'))
                ->where('subject_id', $validated['subject_id'])->where('sequence_id', $validated['sequence_id'])
                ->lockForUpdate()->get()->keyBy('student_enrollment_id');

            $writes = [];
            foreach ($validated['marks'] as $markData) {
                $eid = (int) $markData['enrollment_id'];
                $isAbsent = ! empty($markData['is_absent']);
                $typed = $isAbsent || ($markData['score'] ?? '') === '' || ($markData['score'] ?? null) === null ? null : (float) $markData['score'];
                $score = $typed === null ? null : round($typed, 2);
                // A third decimal is kept as typed, so that 13.333 is not
                // taken for the 13.33 already saved and is named below.
                $mine = $isAbsent ? 'ABS' : ($typed !== null && abs($typed - $score) > 0.000001 ? (string) $typed : $fmt($score));
                $mark = $saved->get($eid);
                $savedValue = $mark ? ($mark->is_absent ? 'ABS' : $fmt($mark->score === null ? null : (float) $mark->score)) : '';
                // A page drawn before "was" existed: treat it as nobody else's change.
                $was = array_key_exists('was', $markData) ? (string) ($markData['was'] ?? '') : $savedValue;

                if ($mine === $savedValue) {
                    continue;
                }
                // The school's own rule on halves and quarters, and never a
                // third decimal: a mark that breaks it is named and not
                // written. It is a rule for a mark this teacher typed (or was
                // asked about): one saved before the rule and not touched
                // now is passed over, also when a colleague has changed it
                // meanwhile.
                if ($typed !== null && ($mine !== $was || in_array($eid, $asked, true)) && ! \App\Support\MarkStep::fits($typed)) {
                    $unfit[$eid] = ($names[$eid] ?? '?').' '.$mine;

                    continue;
                }
                $choice = $resolve[$eid] ?? null;
                // An answer counts only for the value it was given for: saved
                // again since the question, it is asked again (round 4, R4).
                if ($choice === 'mine' && $savedValue !== $was) {
                    $choice = null;
                }
                if ($choice === 'saved') {
                    continue;
                }
                if ($choice !== 'mine') {
                    if ($mine === $was && ! in_array($eid, $asked, true)) {
                        continue;
                    }
                    if ($savedValue !== $was || in_array($eid, $asked, true)) {
                        $conflicts[$eid] = [
                            'pupil' => $names[$eid] ?? '?',
                            'yours' => $mine === 'ABS' ? __('Absent') : ($mine === '' ? '—' : $mine),
                            'saved' => $savedValue === 'ABS' ? __('Absent') : ($savedValue === '' ? '—' : $savedValue),
                            'who' => $mark?->enteredBy?->full_name ?? __('someone'),
                            'time' => $mark?->updated_at?->format('H:i') ?? '',
                            'mine_score' => $isAbsent ? '' : $fmt($score),
                            'mine_absent' => $isAbsent,
                            'saved_was' => $savedValue,
                        ];
                        continue;
                    }
                    if ($mine === '' && $savedValue !== '' && ! $request->boolean('clear_blanks')) {
                        $blankOverSaved[$eid] = $names[$eid] ?? '?';
                        continue;
                    }
                }
                $writes[$eid] = [$score, $isAbsent];
            }

            foreach ($writes as $eid => [$score, $isAbsent]) {
                $grade = null;
                if ($score !== null) {
                    // Scales are ordered by min_mark descending: the first
                    // band the score reaches is its band.
                    foreach ($gradeScales as $gs) {
                        if ($score >= $gs->min_mark) {
                            $grade = $gs->grade;
                            break;
                        }
                    }
                }

                Mark::updateOrCreate(
                    [
                        'student_enrollment_id' => $eid,
                        'subject_id' => $validated['subject_id'],
                        'sequence_id' => $validated['sequence_id'],
                    ],
                    [
                        'score' => $score,
                        'grade' => $grade,
                        'is_absent' => $isAbsent,
                        'entered_by' => auth()->id(),
                        'status' => 'draft',
                    ]
                );
            }

            // The submission tracker is what gets submitted and approved. It
            // used to exist only if the grid page had been opened first, so
            // marks saved any other way could never reach a report card.
            $submission = MarksSubmission::firstOrCreate(
                [
                    'class_section_id' => $validated['class_section_id'],
                    'academic_session_id' => $sessionId,
                    'subject_id' => $validated['subject_id'],
                    'sequence_id' => $validated['sequence_id'],
                ],
                [
                    'teacher_id' => $this->sheetTeacher((int) $validated['class_section_id'], (int) $validated['subject_id']),
                    'status' => 'draft',
                    'total_students' => $rows->count(),
                    'marks_entered' => 0,
                ]
            );

            // The sheet's figures from what is saved, not from what was sent,
            // and of this year's class only.
            $all = Mark::whereIn('student_enrollment_id', StudentEnrollment::where('class_section_id', $validated['class_section_id'])
                ->where('academic_session_id', $sessionId)->pluck('id'))
                ->where('subject_id', $validated['subject_id'])->where('sequence_id', $validated['sequence_id'])->get();
            $scores = $all->whereNotNull('score')->pluck('score')->map(fn ($v) => (float) $v)->all();
            $marksEntered = $all->filter(fn ($m) => $m->score !== null || $m->is_absent)->count();

            if ($submission) {
                $passmark = (float) (SchoolSetting::current()?->pass_mark ?? 10);
                if ($request->has('competence')) {
                    $submission->competence = $validated['competence'];
                }
                $submission->update([
                    'typed_by' => auth()->id(),
                    'total_students' => max($rows->count(), $marksEntered),
                    'marks_entered' => $marksEntered,
                    'class_average' => count($scores) > 0 ? round(array_sum($scores) / count($scores), 2) : null,
                    'highest_mark' => count($scores) > 0 ? max($scores) : null,
                    'lowest_mark' => count($scores) > 0 ? min($scores) : null,
                    'pass_rate' => count($scores) > 0
                        ? round((count(array_filter($scores, fn ($s) => $s >= $passmark)) / count($scores)) * 100, 2)
                        : null,
                ]);
            }
        }, 3);

        $refused = $unfit === [] ? null : \App\Support\MarkStep::refusal(implode(', ', $unfit));

        if ($conflicts !== []) {
            // Keep what was typed on screen, and the original opening time,
            // so a second Save cannot overwrite without the question answered.
            return back()->withInput()
                ->with('mark_conflicts', $conflicts)->with('error', $refused)
                ->with('warning', trans_choice(
                    'The other marks are saved. :count mark was changed by a colleague after you opened the sheet: choose which to keep, then save again.|The other marks are saved. :count marks were changed by a colleague after you opened the sheet: choose which to keep for each, then save again.',
                    count($conflicts), ['count' => count($conflicts)]
                ));
        }

        $response = redirect()->back()->with('success', $refused ? __('The other marks are saved.') : __('Marks saved successfully.'));
        if ($refused) {
            $response->with('error', $refused);
        }
        if ($blankOverSaved !== []) {
            $response->with('warning', __('A blank box does not erase a saved mark: :list kept their marks. To erase them, tick "Erase saved marks left blank" and save again.', ['list' => implode(', ', $blankOverSaved)]));
        }

        return $response;
    }

    /**
     * What was assessed on this sheet, for the competency report card. It is
     * no mark, so a sheet already submitted or approved need not come back for
     * it; once the results are with the parents, only who corrects marks may.
     */
    public function competence(Request $request, MarksSubmission $submission)
    {
        $this->mayTypeOr403((int) $submission->class_section_id, (int) $submission->subject_id);
        abort_if($submission->status === 'published' && ! auth()->user()->can('results-control.correct'), 403, __('These results are published. Ask the principal to change what was assessed.'));

        $submission->update($request->validate(['competence' => ['nullable', 'string', 'max:300']]));

        return back()->with('success', __('Competency saved.'));
    }

    /**
     * Submit marks for approval.
     */
    public function submit(Request $request, MarksSubmission $submission, MarksWorkflowService $workflow)
    {
        $this->mayTypeOr403((int) $submission->class_section_id, (int) $submission->subject_id);

        if ($closed = $this->entryClosed((int) $submission->sequence_id, $submission->academic_session_id)) {
            return back()->with('error', $closed);
        }
        if ($blank = $workflow->unseenBlanks($submission, $request->integer('without_mark'))) {
            return back()->with('error', $blank);
        }

        try {
            $workflow->apply($submission, 'submitted');
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('Marks submitted for approval.'));
    }

    /**
     * Approve marks (admin).
     */
    public function approve(Request $request, MarksSubmission $submission, MarksWorkflowService $workflow)
    {
        if ($blank = $workflow->unseenBlanks($submission, $request->integer('without_mark'))) {
            return back()->with('error', $blank);
        }

        try {
            $workflow->apply($submission, 'approved');
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('Marks approved successfully.'));
    }

    /**
     * Return marks for correction.
     */
    public function returnMarks(Request $request, MarksSubmission $submission, MarksWorkflowService $workflow)
    {
        $validated = $request->validate(['admin_comment' => ['required', 'string', 'max:500']]);

        try {
            $workflow->apply($submission, 'returned', $validated['admin_comment']);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('Marks returned to teacher.'));
    }

    /**
     * Correct one mark on an approved or published sheet, with the reason.
     * The sheet stays where it is; the change is recorded and the report
     * cards are recalculated (see MarkCorrectionService).
     */
    public function correct(Request $request, MarksSubmission $submission, \App\Services\MarkCorrectionService $corrections)
    {
        $validated = $request->validate([
            'enrollment_id' => ['required', 'integer'],
            'score' => ['nullable', 'numeric', 'decimal:0,2'],
            'is_absent' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
        ], ['reason.required' => __('Say why the mark is being corrected.')]);

        try {
            $correction = $corrections->correct(
                $submission,
                (int) $validated['enrollment_id'],
                isset($validated['score']) ? (float) $validated['score'] : null,
                (bool) ($validated['is_absent'] ?? false),
                $validated['reason']
            );
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        $change = [
            'old' => MarkCorrection::describe($correction->old_score, $correction->old_absent),
            'new' => MarkCorrection::describe($correction->new_score, $correction->new_absent),
        ];

        if ($corrections->waitingFor !== null) {
            return back()->with('success', __('Mark corrected: :old → :new.', $change))
                ->with('warning', __('The report cards are not recalculated yet: :list not approved. Generate them again once they are.', ['list' => $corrections->waitingFor]));
        }

        return back()->with('success', $corrections->recalculatedTerms > 0
            ? __('Mark corrected: :old → :new. The report cards have been recalculated.', $change)
            : __('Mark corrected: :old → :new.', $change));
    }

    /**
     * Why marks for this sequence can no longer be entered, or null while
     * they can. Past the deadline, only someone who holds the deadline
     * permission (the principal, the deputy) still enters or submits.
     */
    /** Only who may type on a sheet saves, sends or words it: not its teacher where the office types it alone. */
    private function mayTypeOr403(int $sectionId, int $subjectId): void
    {
        $duties = app(MarkDuties::class);
        $user = auth()->user();
        abort_unless($duties->mayOpen($user, $sectionId, $subjectId), 403, __('This subject in this class is not assigned to you.'));
        if (! $duties->mayType($user, $sectionId, $subjectId)) {
            abort(403, __(':name types the marks of this subject from the paper mark sheets. Hand yours to them.', ['name' => $duties->lockedBy($sectionId, $subjectId)?->full_name]));
        }
    }

    /** The teacher of a new sheet: whoever teaches the subject, when someone else opens it first. */
    private function sheetTeacher(int $sectionId, int $subjectId): int
    {
        return app(MarkDuties::class)->teacherOf($sectionId, $subjectId) ?? (int) auth()->id();
    }

    private function entryClosed(int $sequenceId, ?int $sessionId = null): ?string
    {
        $deadline = MarksEntryDeadline::for($sessionId ?? AcademicSession::current()?->id, $sequenceId);

        if (! $deadline || ! $deadline->isClosed() || auth()->user()->can('results-control.deadline')) {
            return null;
        }

        return __('Mark entry for :sequence closed on :date. Ask the principal or deputy to enter these marks or to move the deadline.', [
            'sequence' => $deadline->sequence?->name ?? '',
            'date' => $deadline->closes_on->format('d/m/Y'),
        ]);
    }
}
