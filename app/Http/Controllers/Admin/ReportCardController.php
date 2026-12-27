<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\AuditLog;
use App\Models\ResultHold;
use App\Models\SchoolSetting;
use App\Models\Term;
use App\Models\TermResult;
use App\Services\CompetenceCard;
use App\Services\NurseryAssessmentService;
use App\Services\ReportCardPage;
use App\Services\TermResultCalculator;
use App\Support\CardLayout;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class ReportCardController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'report-card';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('report-card.view', ['index', 'sectionsByForm', 'show', 'generate', 'remarks', 'saveRemarks']),
            static::can('report-card.print', ['bulkDownload']),
            // Sending report cards to parents is publishing results. It was
            // open to anyone who could view the list, teachers included.
            static::can('exam-publishing.publish', ['publish']),
            static::can('exam-publishing.unpublish', ['unpublish']),
            static::can('results-control.withhold', ['withhold', 'release']),
        ];
    }

    /**
     * Selection screen: pick session + form + section + term, view generated report cards.
     */
    public function index(Request $request)
    {
        $currentSession = AcademicSession::current();
        $sessions = AcademicSession::orderByDesc('start_date')->get();
        $scope = app(\App\Services\TeachingScope::class);
        $forms = $scope->scopeForms(Form::active()->forCurrentLevel(), auth()->user())->ordered()->get();
        $terms = Term::orderBy('term_number')->get();

        $sessionId = $request->input('academic_session_id', $currentSession?->id);
        $formId = $request->input('form_id');
        $classSectionId = $request->input('class_section_id');
        $termId = $request->input('term_id');

        // Load sections for selected form (for re-rendering after submit)
        $classSections = collect();
        if ($classSectionId) {
            abort_unless($scope->canUseSection(auth()->user(), (int) $classSectionId), 403);
        }

        if ($formId) {
            $classSections = $scope->scopeSections(ClassSection::where('form_id', $formId), auth()->user())
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        $results = collect();
        $selectedClass = null;
        $selectedTerm = null;

        if ($classSectionId && $termId) {
            $selectedClass = ClassSection::with('form', 'classTeacher')->find($classSectionId);
            $selectedTerm = Term::find($termId);

            $results = TermResult::where('term_id', $termId)
                ->whereHas('enrollment', fn ($q) => $q->where('class_section_id', $classSectionId)
                    ->where('academic_session_id', $sessionId)
                    ->where('term_id', $termId))
                ->with(['enrollment.student', 'enrollment.classSection', 'subjectResults.subject'])
                ->orderBy('class_rank')
                ->get();
        }

        // Cards kept from the family, by pupil, for the badge and Release.
        $holds = $results->isEmpty() ? collect() : ResultHold::active()
            ->where('academic_session_id', $sessionId)
            ->where('term_id', $termId)
            ->whereIn('student_id', $results->pluck('enrollment.student_id'))
            ->with('heldBy')
            ->get()
            ->keyBy('student_id');

        // Whose card waits for the fees; what a family owes is not for every teacher.
        $owing = auth()->user()->can('results-control.withhold')
            ? \App\Support\ResultsWhenOwing::keptFor($results->pluck('enrollment.student_id')) : [];

        // On a competency card, a subject with nothing written has an empty box.
        $unwritten = $results->isNotEmpty() && $selectedTerm && $selectedClass && CompetenceCard::asks($selectedClass->form)
            ? app(CompetenceCard::class)->missing($selectedClass, $selectedTerm, (int) $sessionId) : collect();

        return view('admin.report-cards.index', compact(
            'sessions', 'forms', 'terms', 'classSections',
            'sessionId', 'formId', 'classSectionId', 'termId',
            'results', 'selectedClass', 'selectedTerm', 'currentSession', 'holds', 'owing', 'unwritten'
        ));
    }

    /**
     * AJAX: Get sections for a form.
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

    /**
     * Generate/recalculate report cards for a class + term.
     */
    /**
     * Generate/recalculate report cards for a class + term.
     *
     * The arithmetic lives in TermResultCalculator, shared with the exam
     * publishing preview, so what a teacher approves on that screen is by
     * construction what lands here.
     */
    public function generate(Request $request, TermResultCalculator $calculator)
    {
        $validated = $request->validate([
            'class_section_id' => 'required|exists:class_sections,id',
            'term_id' => 'required|exists:terms,id',
            'form_id' => 'required|exists:forms,id',
            'academic_session_id' => 'required|exists:academic_sessions,id',
        ]);

        $classSection = ClassSection::with('form')->findOrFail($validated['class_section_id']);
        $term = Term::findOrFail($validated['term_id']);

        if ($calculator->sequencesFor($classSection->form_id, $term->id)->isEmpty()) {
            return back()->with('error', __('No sequences are mapped to this form and term.'));
        }

        $processed = $calculator->persist($classSection, $term, (int) $validated['academic_session_id']);

        if ($processed === 0) {
            return back()->with('error', __('No students with approved marks were found for this class and term.'));
        }

        return redirect()->route('admin.report-cards.index', [
            'academic_session_id' => $validated['academic_session_id'],
            'form_id' => $validated['form_id'],
            'class_section_id' => $validated['class_section_id'],
            'term_id' => $validated['term_id'],
        ])->with('success', trans_choice(
            'Report cards generated. :count student processed.|Report cards generated. :count students processed.',
            $processed,
            ['count' => $processed]
        ));
    }

    /**
     * Show a single student's report card (printable).
     */
    public function show(TermResult $termResult)
    {
        // Recorded from before the system: there is no report card to
        // rebuild, only the record of what the paper one said.
        if ($termResult->isRecorded()) {
            return redirect()->route('admin.past-years.record', [$termResult->enrollment->academic_session_id, $termResult->enrollment->student_id]);
        }

        abort_unless(app(\App\Services\TeachingScope::class)->canUseSection(auth()->user(), (int) $termResult->enrollment?->class_section_id), 403);

        return response(app(ReportCardPage::class)->of($termResult));
    }

    /**
     * Publish / unpublish report cards for a class+term.
     */
    public function publish(Request $request)
    {
        $request->validate([
            'class_section_id' => 'required|exists:class_sections,id',
            'term_id' => 'required|exists:terms,id',
            'academic_session_id' => 'nullable|exists:academic_sessions,id',
        ]);
        $sessionId = $request->integer('academic_session_id') ?: AcademicSession::current()?->id;

        $section = ClassSection::with('form')->findOrFail($request->class_section_id);
        $nursery = NurseryAssessmentService::isNursery($section->form);

        // Results calculated before a mark was entered, approved or corrected
        // are not what the marks say: publishing them would show parents old
        // averages and ranks (paxhitestbed round 4, U8). A nursery report is
        // the sheet itself: nothing is calculated.
        if (! $nursery && $stale = $this->whyResultsAreStale((int) $request->class_section_id, (int) $request->term_id, (int) $sessionId)) {
            return back()->with('error', $stale);
        }

        // A subject whose marks are not approved simply drops out of every
        // pupil's average, and the card still looks finished. Say which ones
        // before anything reaches a parent; publishing anyway is a choice.
        if (! $request->boolean('publish_anyway')) {
            if ($nursery && $unfinished = app(NurseryAssessmentService::class)->unfinished($section, Term::findOrFail($request->term_id), (int) $sessionId)) {
                return back()->with('incomplete', $unfinished)->with('error', __('Not published: the sheets of :list are not finished.', ['list' => implode(', ', $unfinished)]));
            }
            $missing = $this->unapprovedSubjects((int) $request->class_section_id, (int) $request->term_id, (int) $sessionId);
            if ($missing !== []) {
                return back()->with('incomplete', $missing)->with('error', __('Not published: marks for :list are not approved for this term yet, so they are missing from every average.', ['list' => implode(', ', $missing)]));
            }
        }

        $cards = TermResult::where('term_id', $request->term_id)
            ->whereHas('enrollment', fn ($q) => $q->where('class_section_id', $request->class_section_id)
                ->where('academic_session_id', $sessionId)
                ->whereIn('status', \App\Models\StudentEnrollment::YEAR_ROLL_STATUSES));
        if (! (clone $cards)->exists()) {
            return back()->with('error', $nursery ? __('No reports here yet: fill in the sheet of the class first.') : __('No report cards here yet: press Generate first.'));
        }
        // Whose families hear that their card is out: not those who had it already.
        $out = (clone $cards)->where('is_published', false)->pluck('id');
        if ($nursery) {
            // Kept as the parents are given it: the list of competences is
            // edited from year to year (round 4, A13).
            $count = DB::transaction(function () use ($cards) {
                $waiting = $cards->where('is_published', false)->with('enrollment.classSection.form', 'term')->get();
                foreach ($waiting as $card) {
                    $kept = app(NurseryAssessmentService::class)->snapshot($card);
                    $card->update(['published_card' => $kept, 'is_published' => true]);
                }

                return $waiting->count();
            });
        } else {
            $count = $cards->update(['is_published' => true]);
        }
        app(\App\Services\WhatsApp\News::class)->results($out);

        AuditLog::log('published', 'report-cards', null, null, [
            'class_section_id' => (int) $request->class_section_id, 'term_id' => (int) $request->term_id, 'count' => $count,
        ]);

        return back()->with('success', trans_choice(':count report card published.|:count report cards published.', $count, ['count' => $count]));
    }

    /**
     * Why the cards about to be published may not show what the marks say,
     * or null. Results recorded from paper are what was proclaimed at the
     * time and are left out; cards already published are left alone.
     */
    private function whyResultsAreStale(int $classSectionId, int $termId, int $sessionId): ?string
    {
        // Pupils still of the class: one who left is not calculated again, and
        // their old card would keep the class from ever being published.
        $enrolments = \App\Models\StudentEnrollment::where('class_section_id', $classSectionId)->where('academic_session_id', $sessionId)
            ->whereIn('status', \App\Models\StudentEnrollment::YEAR_ROLL_STATUSES)->pluck('id');
        // The cards about to be published; published ones are left alone.
        $cards = TermResult::where('term_id', $termId)->whereIn('student_enrollment_id', $enrolments)
            ->where('is_published', false)
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'recorded'));
        if (! (clone $cards)->exists()) {
            return null;
        }
        // Calculated before this was recorded: not known, so generate again.
        if ((clone $cards)->whereNull('calculated_at')->exists()) {
            return __('Not published: these results were calculated before the system recorded when. Press Generate again, check the cards, then publish.');
        }
        // Something that changes what a card says happened since (round 4, A1).
        if ($stale = (clone $cards)->whereNotNull('marks_changed_at')->orderByDesc('marks_changed_at')->first()) {
            return __('Not published: :reason (:date), after these results were calculated. Press Generate again, check the cards, then publish.', [
                'reason' => $stale->marks_changed_reason, 'date' => format_date($stale->marks_changed_at, true),
            ]);
        }
        $calculated = (clone $cards)->min('calculated_at');
        $formId = (int) \App\Models\ClassSection::whereKey($classSectionId)->value('form_id');
        $sequences = app(\App\Services\TermResultCalculator::class)->sequencesFor($formId, $termId)->pluck('id');
        $changed = \App\Models\Mark::whereIn('student_enrollment_id', $enrolments)->whereIn('sequence_id', $sequences)->max('updated_at');

        return $changed && \Illuminate\Support\Carbon::parse($changed)->gt(\Illuminate\Support\Carbon::parse($calculated))
            ? __('Not published: marks changed on :date, after these results were calculated. Press Generate again, check the cards, then publish.', ['date' => format_date(\Illuminate\Support\Carbon::parse($changed), true)])
            : null;
    }

    /**
     * Take a class's report cards back from the parent portal: a wrong mark
     * found after publishing. Needs a reason, kept in the audit log, and a
     * separate permission from publishing.
     */
    public function unpublish(Request $request)
    {
        $validated = $request->validate([
            'class_section_id' => ['required', 'exists:class_sections,id'],
            'term_id' => ['required', 'exists:terms,id'],
            'academic_session_id' => ['nullable', 'exists:academic_sessions,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], ['reason.required' => __('Say why the report cards are being taken back.')]);

        $count = TermResult::where('term_id', $validated['term_id'])
            ->where('is_published', true)
            ->whereHas('enrollment', fn ($q) => $q->where('class_section_id', $validated['class_section_id'])
                ->where('academic_session_id', $validated['academic_session_id'] ?? AcademicSession::current()?->id))
            ->update(['is_published' => false, 'published_card' => null]);

        AuditLog::log('unpublished', 'report-cards', null, null, [
            'class_section_id' => (int) $validated['class_section_id'], 'term_id' => (int) $validated['term_id'],
            'count' => $count, 'reason' => $validated['reason'],
        ]);

        return back()->with('success', trans_choice(':count report card taken back from the parent portal.|:count report cards taken back from the parent portal.', $count, ['count' => $count]));
    }

    /**
     * Keep the ticked pupils' cards for this term from the parent portal,
     * with the reason. The school still sees and prints them.
     */
    public function withhold(Request $request)
    {
        $validated = $request->validate([
            'term_result_ids' => ['required', 'array', 'min:1'],
            'term_result_ids.*' => ['integer', 'exists:term_results,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'term_result_ids.required' => __('Tick the pupils whose results are to be withheld.'),
            'reason.required' => __('Say why the results are withheld.'),
        ]);

        $results = TermResult::whereIn('id', $validated['term_result_ids'])->with('enrollment')->get();
        $held = 0;

        DB::transaction(function () use ($results, $validated, &$held) {
            foreach ($results as $result) {
                $enrollment = $result->enrollment;
                if (! $enrollment || ResultHold::activeFor($enrollment->student_id, $enrollment->academic_session_id, $result->term_id)) {
                    continue;
                }

                ResultHold::create([
                    'branch_id' => $enrollment->branch_id,
                    'student_id' => $enrollment->student_id,
                    'academic_session_id' => $enrollment->academic_session_id,
                    'term_id' => $result->term_id,
                    'reason' => $validated['reason'],
                    'held_by' => auth()->id(),
                    'held_at' => now(),
                ]);
                $held++;
            }
        });

        return back()->with('success', trans_choice('Results withheld for :count pupil.|Results withheld for :count pupils.', $held, ['count' => $held]));
    }

    /** Let the family see the card again; the hold stays as history. */
    public function release(Request $request, ResultHold $hold)
    {
        $validated = $request->validate([
            'release_reason' => ['required', 'string', 'min:3', 'max:500'],
        ], ['release_reason.required' => __('Say why the results are released.')]);

        if ($hold->released_at) {
            return back()->with('error', __('These results have already been released.'));
        }

        $hold->update([
            'release_reason' => $validated['release_reason'],
            'released_by' => auth()->id(),
            'released_at' => now(),
        ]);
        app(\App\Services\WhatsApp\News::class)->results(TermResult::where('term_id', $hold->term_id)->where('is_published', true)
            ->whereHas('enrollment', fn ($q) => $q->where('student_id', $hold->student_id)->where('academic_session_id', $hold->academic_session_id))->pluck('id'));

        return back()->with('success', __('Results released: the family can see this report card again.'));
    }

    /**
     * Bulk download selected report cards as a ZIP of HTML files.
     */
    public function bulkDownload(Request $request)
    {
        $request->validate([
            'term_result_ids' => 'required|array|min:1',
            'term_result_ids.*' => 'integer|exists:term_results,id',
        ]);

        $termResults = TermResult::with(ReportCardPage::WITH)->whereIn('id', $request->term_result_ids)->get();

        if ($termResults->isEmpty()) {
            return back()->with('error', __('No valid report cards selected.'));
        }

        // Build a unique temp ZIP path
        $tmpDir = storage_path('app/tmp');
        if (!is_dir($tmpDir)) {
            mkdir($tmpDir, 0755, true);
        }

        $first = $termResults->first();
        $className = $first->enrollment->classSection->name ?? 'class';
        $termName = $first->term->name ?? 'term';
        // The office sees which paper to load from the name of the file.
        $paper = \App\Support\ReportPaper::of($first->enrollment->classSection?->form);
        $zipBaseName = 'report-cards_' . $this->slugify($className) . '_' . $this->slugify($termName) . ($paper === 'white' ? '' : '_' . $paper . '-paper') . '_' . now()->format('Ymd_His');
        $zipPath = $tmpDir . DIRECTORY_SEPARATOR . $zipBaseName . '.zip';

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return back()->with('error', __('Could not create ZIP archive.'));
        }

        $usedFilenames = [];

        // One for all: it reads the class's own figures once.
        $page = app(ReportCardPage::class);
        foreach ($termResults as $termResult) {
            $html = $page->of($termResult, pdfMode: true);

            // Build a safe, unique file name per student
            $student = $termResult->enrollment->student;
            $studentLabel = trim(($student->student_id ?? '') . '_' . $student->last_name . '_' . $student->first_name);
            $base = $this->slugify($studentLabel) ?: ('student_' . $termResult->id);
            $filename = $base . '.pdf';
            $i = 2;
            while (isset($usedFilenames[$filename])) {
                $filename = $base . '_' . $i++ . '.pdf';
            }
            $usedFilenames[$filename] = true;

            // Render to PDF
            $pdf = Pdf::loadHTML($html)->setPaper('a4', ReportCardPage::turn($termResult));
            $zip->addFromString($filename, $pdf->output());
        }

        $zip->close();

        return response()->download($zipPath, $zipBaseName . '.zip', [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Slugify a string for safe filenames.
     */
    /**
     * The remark boxes of every card in a class: the class teacher's remark
     * and conduct, and the head's remark. Nothing wrote them before, so every
     * card printed blank lines. A term result row is created for each pupil
     * if the cards are not generated yet; generating later keeps the remarks.
     */
    public function remarks(Request $request)
    {
        [$section, $term, $session] = $this->remarksContext($request);
        $scope = app(\App\Services\TeachingScope::class);

        $enrollments = \App\Models\StudentEnrollment::with('student')
            ->where('class_section_id', $section->id)->inTerm($term, $session->id)->get()
            ->sortBy(fn ($e) => $e->student->last_name.' '.$e->student->first_name)->values();

        $results = TermResult::whereIn('student_enrollment_id', $enrollments->pluck('id'))->where('term_id', $term->id)->get()->keyBy('student_enrollment_id');

        return view('admin.report-cards.remarks', [
            'section' => $section, 'term' => $term, 'session' => $session,
            'rows' => $enrollments->map(fn ($e) => ['enrollment' => $e, 'result' => $results->get($e->id)]),
            'canClassTeacher' => ! $scope->restricted(auth()->user()) || in_array($section->id, $scope->classTeacherOf(auth()->user()), true),
            'canHead' => ! $scope->restricted(auth()->user()),
            'passMark' => (float) (SchoolSetting::current()?->pass_mark ?? 10),
            // Hours absent, lateness and sanctions: asked where the card prints them.
            'withDiscipline' => $withDiscipline = CardLayout::shows(CardLayout::of($section->form), 'discipline'),
            'late' => $withDiscipline ? CompetenceCard::late($enrollments, $term) : [],
            'suggestions' => [
                __('Excellent work, keep it up.'), __('Very good work.'), __('Good work, can do better.'),
                __('Fair, needs to work harder.'), __('Weak, must work much harder.'),
                __('Promoted.'), __('Promoted with encouragement.'), __('Must repeat the class.'),
            ],
        ]);
    }

    public function saveRemarks(Request $request)
    {
        [$section, $term, $session] = $this->remarksContext($request);
        $scope = app(\App\Services\TeachingScope::class);
        $user = auth()->user();
        $isHead = ! $scope->restricted($user);
        $isClassTeacher = $isHead || in_array($section->id, $scope->classTeacherOf($user), true);
        abort_unless($isClassTeacher, 403, __('Only the class teacher of :class writes its remarks.', ['class' => $section->name]));

        $data = $request->validate([
            'remarks' => ['array'],
            'remarks.*.class_teacher_remark' => ['nullable', 'string', 'max:500'],
            'remarks.*.conduct' => ['nullable', 'in:excellent,very_good,good,fair,poor'],
            'remarks.*.principal_remark' => ['nullable', 'string', 'max:500'],
            'remarks.*.discipline' => ['nullable', 'array'],
            ...array_fill_keys(array_map(fn ($k) => 'remarks.*.discipline.'.$k, CompetenceCard::COUNTS), ['nullable', 'integer', 'min:0', 'max:999']),
            ...array_fill_keys(array_map(fn ($k) => 'remarks.*.discipline.'.$k, CompetenceCard::SANCTIONS), ['nullable', 'boolean']),
        ]);
        $withDiscipline = CardLayout::shows(CardLayout::of($section->form), 'discipline');

        // The enrolment that term's card hangs on, and no other: remarks saved
        // on a later one made a second, empty card (round 4, A9).
        $enrollmentIds = \App\Models\StudentEnrollment::where('class_section_id', $section->id)
            ->inTerm($term, $session->id)->pluck('id')->flip();

        $saved = 0;
        DB::transaction(function () use ($data, $enrollmentIds, $term, $isHead, $withDiscipline, &$saved) {
            foreach ($data['remarks'] ?? [] as $enrollmentId => $row) {
                if (! $enrollmentIds->has((int) $enrollmentId)) {
                    continue;
                }
                $result = TermResult::firstOrNew(['student_enrollment_id' => (int) $enrollmentId, 'term_id' => $term->id]);
                $result->class_teacher_remark = $row['class_teacher_remark'] ?? null;
                $result->conduct = $row['conduct'] ?? null;
                if ($withDiscipline && isset($row['discipline'])) {
                    $result->discipline = CompetenceCard::keep($row['discipline']);
                }
                // Only the head writes the head's remark; a teacher's form
                // shows it read-only and it is never taken from them.
                if ($isHead) {
                    $result->principal_remark = $row['principal_remark'] ?? null;
                }
                $result->save();
                $saved++;
            }
        });

        return back()->with('success', trans_choice('{0} Nothing to save.|{1} Remarks saved for :count pupil.|[2,*] Remarks saved for :count pupils.', $saved, ['count' => $saved]));
    }

    /** @return array{0: ClassSection, 1: Term, 2: AcademicSession} */
    private function remarksContext(Request $request): array
    {
        $request->validate([
            'class_section_id' => ['required', 'exists:class_sections,id'],
            'term_id' => ['required', 'exists:terms,id'],
        ]);
        $section = ClassSection::with('form')->findOrFail($request->integer('class_section_id'));
        abort_unless(app(\App\Services\TeachingScope::class)->canUseSection(auth()->user(), $section->id), 403);
        $session = AcademicSession::current();
        abort_unless($session, 422, __('No current academic year is set.'));

        return [$section, Term::findOrFail($request->integer('term_id')), $session];
    }

    /**
     * Subjects of this class with a sequence this term whose marks are not
     * approved or published this year. Nursery classes have no marks.
     *
     * @return array<int, string>
     */
    private function unapprovedSubjects(int $sectionId, int $termId, int $sessionId): array
    {
        $section = ClassSection::with('form')->find($sectionId);
        if (! $section || \App\Services\NurseryAssessmentService::isNursery($section->form)) {
            return [];
        }

        $sequenceIds = DB::table('form_sequence')->where('form_id', $section->form_id)->where('term_id', $termId)->pluck('sequence_id');
        if ($sequenceIds->isEmpty()) {
            return [];
        }

        // The subjects this class's pupils take this term: a Sixth Form
        // Science class owes no Literature marks, and an elective nobody
        // chose has no sheet to wait for.
        $subjects = DB::table('student_subjects as ss')
            ->join('student_enrollments as se', 'se.id', '=', 'ss.student_enrollment_id')
            ->join('subjects', 'subjects.id', '=', 'ss.subject_id')
            ->where('se.class_section_id', $sectionId)->where('se.term_id', $termId)
            ->where('se.academic_session_id', $sessionId)
            ->whereIn('se.status', \App\Models\StudentEnrollment::YEAR_ROLL_STATUSES)->where('subjects.is_active', true)
            ->distinct()->pluck('subjects.name', 'subjects.id');
        if ($subjects->isEmpty()) {
            $subjects = $section->curriculum()->pluck('name', 'id');
        }

        $done = \App\Models\MarksSubmission::forSession($sessionId)
            ->where('class_section_id', $sectionId)
            ->whereIn('sequence_id', $sequenceIds)
            ->whereIn('status', ['approved', 'published'])
            ->get()
            ->groupBy('subject_id')
            ->map->count();

        return $subjects->filter(fn ($name, $id) => (int) ($done[$id] ?? 0) < $sequenceIds->count())->values()->all();
    }

    private function slugify(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9\-_ ]/', '', $value);
        $value = preg_replace('/\s+/', '-', trim($value));
        return strtolower($value ?: '');
    }
}
