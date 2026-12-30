<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\ClassCouncilEntry;
use App\Models\ClassSection;
use App\Models\SchoolSetting;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Services\ClassCouncilService;
use App\Services\PromotionEligibilityService;
use App\Services\StudentExitService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class PromotionController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'promotion';

    /** What the promotion screen does with each year-end council decision. */
    private const COUNCIL_ACTION = [
        ClassCouncilEntry::PROMOTE => 'promote',
        ClassCouncilEntry::REPEAT => 'repeat',
        // Leaving is recorded on the pupil's exit screen, not here.
        ClassCouncilEntry::LEAVE => 'skip',
    ];

    public function __construct(private PromotionEligibilityService $eligibility) {}

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('promotion.view', ['index']),
            static::can('promotion.process', ['process', 'undo']),
        ];
    }

    public function index(Request $request)
    {
        $currentSession = AcademicSession::current();
        $sessions = AcademicSession::orderByDesc('start_date')->get();
        // Last year still holding pupils with no decision opens first: the new
        // year may already be current (round 4, A6).
        $previous = $currentSession ? AcademicSession::where('end_date', '<', $currentSession->start_date)->orderByDesc('end_date')->first() : null;
        $waiting = $previous && StudentEnrollment::where('academic_session_id', $previous->id)->where('status', 'active')->exists();
        $fromSessionId = $request->input('from_session_id', $waiting ? $previous->id : $currentSession?->id);

        // Class sections are NOT session-scoped (they belong to a Form and are
        // reused every year). "Classes in session X" therefore means the sections
        // that actually have enrollments in X.
        $classSections = $fromSessionId
            ? ClassSection::with('form')
                ->where('is_active', true)
                ->whereHas('studentEnrollments', fn ($q) => $q->where('academic_session_id', $fromSessionId))
                ->orderBy('name')
                ->get()
            : collect();

        $classSectionId = $request->input('class_section_id');
        $students = collect();
        $selectedClass = null;
        $threshold = SchoolSetting::current()?->promotion_threshold ?? 10.0;

        if ($classSectionId && $fromSessionId) {
            $selectedClass = ClassSection::with('form')->find($classSectionId);

            // The eligibility service owns the arithmetic and the verdict. The
            // screen used to compute a recommendation off a column that does not
            // exist, so every recommendation came out null.
            // A concluded year-end class council has decided each pupil's
            // next year; its decision is the recommendation, and it may move
            // up a pupil the average alone would hold back.
            $council = app(ClassCouncilService::class)->yearDecisionsFor((int) $classSectionId, (int) $fromSessionId);

            $students = $this->eligibility->forClass((int) $classSectionId, (int) $fromSessionId)
                ->map(function ($assessment) use ($council) {
                    $enrollment = $assessment->enrollment;
                    $decided = $council->get($enrollment->student_id);
                    $enrollment->computed_average = $assessment->average;
                    $enrollment->council_decision = $decided;
                    $enrollment->recommended_decision = $decided
                        ? self::COUNCIL_ACTION[$decided]
                        : $assessment->recommendation;
                    $enrollment->is_eligible = $decided ? $decided === ClassCouncilEntry::PROMOTE : $assessment->eligible;
                    $enrollment->ineligible_reason = $assessment->reason;
                    $enrollment->terms_completed = $assessment->terms_completed;
                    $enrollment->terms_expected = $assessment->terms_expected;

                    return $enrollment;
                })
                ->sortByDesc(fn ($e) => $e->computed_average ?? -1);
        }

        // The year after the one being promoted from, not after whichever year
        // is current: with the new year already active, "current + 1" skipped
        // a year or found none (paxhitestbed round 4, A6).
        $fromSession = $fromSessionId ? AcademicSession::find($fromSessionId) : null;
        $nextSession = $fromSession ? $this->eligibility->nextSession($fromSession) : null;
        $councilDecided = isset($council) && $council->isNotEmpty();

        // Sections are session-agnostic, so every active section of the levels
        // the school runs is a valid promotion target for the next session:
        // in a school that runs both, Class 6 moves up to Form 1.
        $targetClasses = $nextSession
            ? ClassSection::with('form.streams')->where('is_active', true)
                ->whereHas('form', fn ($q) => $q->active()->forActiveSchoolLevels())->get()
                ->sortBy(fn ($c) => [array_search($c->form->school_level, ['nursery_primary', 'secondary'], true), $c->form->display_order, $c->name])->values()
            : collect();
        // Asked where a class has several: Form 3 goes up to Form 4 Science or Arts.
        $streams = \App\Models\Stream::whereIn('id', $targetClasses->flatMap(fn ($c) => $c->streamChoices())->unique())->orderBy('name')->get();

        // Graduate only from the last class of a level, and decisions already
        // taken listed with an Undo (round 4, A8).
        $canGraduate = (bool) $selectedClass?->form?->isFinalOfLevel();
        $decidedPupils = collect();
        if ($classSectionId && $fromSessionId) {
            $undo = app(\App\Services\PromotionUndo::class);
            $decidedPupils = StudentEnrollment::with(['student', 'academicSession'])
                ->where('class_section_id', $classSectionId)->where('academic_session_id', $fromSessionId)
                ->latestOfYear()->whereIn('status', ['promoted', 'repeated', 'completed'])->get()
                ->each(fn ($e) => $e->decision_word = $undo->decisionOn($e))
                ->filter(fn ($e) => $e->decision_word !== null)->values();
        }

        return view('admin.promotion.index', compact(
            'sessions', 'fromSessionId', 'classSections', 'classSectionId',
            'students', 'selectedClass', 'threshold', 'nextSession', 'targetClasses', 'councilDecided',
            'canGraduate', 'decidedPupils', 'streams'
        ));
    }

    /** Undo one pupil's year-end decision, with a reason (round 4, A8). */
    public function undo(Request $request, StudentEnrollment $enrollment, \App\Services\PromotionUndo $undo)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']], ['reason.required' => __('Say why the decision is undone.')]);
        try {
            $papers = $undo->undo($enrollment, $data['reason']) === 'graduated'
                ? \App\Models\IssuedDocument::where('student_id', $enrollment->student_id)
                    ->where('type', \App\Models\IssuedDocument::LEAVING_CERTIFICATE)->orderBy('id')->pluck('serial')->implode(', ')
                : '';
        } catch (\RuntimeException $e) {
            return back()->with('error', __('Not undone: :why', ['why' => \App\Support\Refusal::says($e)]));
        }

        $back = back()->with('success', __(':name is back to awaiting a decision in :year.', [
            'name' => $this->name($enrollment), 'year' => $enrollment->academicSession?->name,
        ]));

        // Undoing a graduation does not bring back a paper already handed out.
        if ($papers) {
            $back->with('warning', __('A leaving certificate (:serial) was issued to :name. Take it back: it says the pupil has left.', [
                'serial' => $papers, 'name' => $this->name($enrollment),
            ]));
        }

        return $back;
    }

    public function process(Request $request)
    {
        $validated = $request->validate([
            'decisions' => ['required', 'array', 'min:1'],
            'decisions.*.enrollment_id' => ['required', 'exists:student_enrollments,id'],
            'decisions.*.action' => ['required', 'in:promote,repeat,graduate,skip'],
            'decisions.*.target_class_id' => ['nullable', 'exists:class_sections,id'],
            'decisions.*.stream_id' => ['nullable', 'exists:streams,id'],
        ]);

        // Promote from the year the pupils are in (round 4, A6): one year at a time.
        $fromSessionIds = StudentEnrollment::whereIn('id', array_column($validated['decisions'], 'enrollment_id'))
            ->distinct()->pluck('academic_session_id');
        if ($fromSessionIds->count() > 1) {
            return back()->with('error', __('These pupils belong to different school years. Promote one year at a time.'));
        }
        $fromSession = AcademicSession::find($fromSessionIds->first());
        $nextSession = $fromSession ? $this->eligibility->nextSession($fromSession) : null;

        if (! $nextSession) {
            return back()->with('error', __('No next academic session found. Please create one first.'));
        }

        // A promoted student starts the new year at its beginning. Without a
        // term_id the new enrollment is invisible to every marks and report-card
        // query, so this is a hard requirement, not a nicety.
        $landingTerm = $this->eligibility->landingTerm();

        if (! $landingTerm) {
            return back()->with('error', __('No terms are configured, so promoted students cannot be placed. Set up the academic terms first.'));
        }

        $counts = ['promoted' => 0, 'repeated' => 0, 'graduated' => 0, 'skipped' => 0];
        $refused = [];

        DB::transaction(function () use ($validated, $nextSession, $landingTerm, &$counts, &$refused) {
            $enrollments = StudentEnrollment::with(['student', 'classSection.form'])
                ->whereIn('id', array_column($validated['decisions'], 'enrollment_id'))
                ->get()
                ->keyBy('id');

            // The year-end council's decisions, class by class.
            $councils = app(ClassCouncilService::class);
            $decided = $enrollments
                ->groupBy(fn ($e) => $e->class_section_id.':'.$e->academic_session_id)
                ->map(fn ($rows) => $councils->yearDecisionsFor($rows->first()->class_section_id, $rows->first()->academic_session_id))
                ->reduce(fn ($all, $set) => $all->union($set), collect());

            // Stamp the year's annual average and rank before closing it out.
            // final_average / final_rank have been displayed on the student page
            // since the beginning and written by nothing at all.
            $enrollments
                ->groupBy(fn ($e) => $e->class_section_id.':'.$e->academic_session_id)
                ->each(function ($rows) {
                    $first = $rows->first();
                    $this->eligibility->recordAnnualResults($first->class_section_id, $first->academic_session_id);
                });

            foreach ($validated['decisions'] as $decision) {
                $enrollment = $enrollments->get((int) $decision['enrollment_id']);

                if (! $enrollment) {
                    continue;
                }

                switch ($decision['action']) {
                    case 'promote':
                        if (empty($decision['target_class_id'])) {
                            $refused[] = $this->name($enrollment).' — '.__('no target class was chosen');
                            continue 2;
                        }

                        // The gate. A concluded year-end council's decision
                        // stands: it may move up a pupil below the average,
                        // and nobody moves up a pupil it held back. Without a
                        // council, the year must be complete and passed.
                        $councilSaid = $decided->get($enrollment->student_id);

                        if ($councilSaid && $councilSaid !== ClassCouncilEntry::PROMOTE) {
                            $refused[] = $this->name($enrollment).' — '.__('Class council: :decision', [
                                'decision' => ClassCouncilEntry::yearDecisions()[$councilSaid] ?? $councilSaid,
                            ]);
                            continue 2;
                        }

                        if (! $councilSaid) {
                            $assessment = $this->eligibility->assess($enrollment, $enrollment->academic_session_id);

                            if (! $assessment->eligible) {
                                $refused[] = $this->name($enrollment).' — '.$assessment->reason;
                                continue 2;
                            }
                        }

                        if ($full = $this->noPlaceIn((int) $decision['target_class_id'], $enrollment, $nextSession)) {
                            $refused[] = $this->name($enrollment).' — '.$full;
                            continue 2;
                        }

                        $stream = $this->streamIn((int) $decision['target_class_id'], $decision, $enrollment);
                        if ($stream === false) {
                            $refused[] = $this->name($enrollment).' — '.__('no stream was chosen');
                            continue 2;
                        }

                        $enrollment->update(['status' => 'promoted']);
                        $this->enroll($enrollment, (int) $decision['target_class_id'], $stream, $nextSession, $landingTerm);
                        $counts['promoted']++;
                        break;

                    case 'repeat':
                        // Repeating means the same year again: default to the class
                        // the student is already in, not whichever section of the
                        // form happens to sort first.
                        $targetId = $decision['target_class_id'] ?: $enrollment->class_section_id;

                        if ($full = $this->noPlaceIn((int) $targetId, $enrollment, $nextSession)) {
                            $refused[] = $this->name($enrollment).' — '.$full;
                            continue 2;
                        }

                        $stream = $this->streamIn((int) $targetId, $decision, $enrollment);
                        if ($stream === false) {
                            $refused[] = $this->name($enrollment).' — '.__('no stream was chosen');
                            continue 2;
                        }

                        $enrollment->update(['status' => 'repeated']);
                        $this->enroll($enrollment, (int) $targetId, $stream, $nextSession, $landingTerm);
                        $counts['repeated']++;
                        break;

                    case 'graduate':
                        // Only from the last class of a level (round 4, A8).
                        if (! $enrollment->classSection?->form?->isFinalOfLevel()) {
                            $refused[] = $this->name($enrollment).' — '.__(':class is not the last class of its level: promote or hold the pupil back instead.', ['class' => $enrollment->classSection?->name]);
                            continue 2;
                        }
                        $enrollment->update(['status' => 'completed']);
                        // Leaving school is an exit like any other: dated (the
                        // year's last day) and with a reason, so the student is
                        // found among former students and can be given a
                        // leaving certificate.
                        app(StudentExitService::class)->record(
                            $enrollment->student,
                            StudentExitService::GRADUATED,
                            ($enrollment->academicSession?->end_date ?? now())->toDateString(),
                            __('Completed :class in :year.', ['class' => $enrollment->classSection?->form?->name, 'year' => $enrollment->academicSession?->name]),
                        );
                        $counts['graduated']++;
                        break;

                    case 'skip':
                        $counts['skipped']++;
                        break;
                }
            }
        });

        $message = __('Promotion complete: :promoted promoted, :repeated repeated, :graduated graduated, :skipped skipped.', [
            'promoted' => $counts['promoted'],
            'repeated' => $counts['repeated'],
            'graduated' => $counts['graduated'],
            'skipped' => $counts['skipped'],
        ]);

        $redirect = redirect()->route('admin.promotion.index')->with('success', $message);

        if ($refused !== []) {
            // Name who was refused and why. Silently dropping them would leave
            // students behind with nothing on screen to say so.
            $redirect->with('error', __('Not promoted (:count):', ['count' => count($refused)]).' '.implode('; ', $refused));
        }

        return $redirect;
    }

    /**
     * Why a class of the next year has no place for this pupil, or null.
     * A pupil already placed there (a promotion run again) needs no new place (round 4, H4).
     */
    private function noPlaceIn(int $classId, StudentEnrollment $enrollment, AcademicSession $nextSession): ?string
    {
        $class = \App\Models\ClassSection::find($classId);
        if (! $class || ! $class->isFullFor($nextSession->id)) {
            return null;
        }
        $alreadyThere = StudentEnrollment::where('student_id', $enrollment->student_id)->where('academic_session_id', $nextSession->id)
            ->where('class_section_id', $classId)->exists();

        return $alreadyThere ? null : __(':class is full: :max places in :year', ['class' => $class->name, 'max' => $class->max_students, 'year' => $nextSession->name]);
    }

    /** The pupil's stream in the class they go to; false when it has to be chosen first. */
    private function streamIn(int $classId, array $decision, StudentEnrollment $enrollment): int|false|null
    {
        return ClassSection::with('form.streams')->findOrFail($classId)
            ->streamFor((int) ($decision['stream_id'] ?? 0) ?: null, $enrollment->stream_id);
    }

    /**
     * Place a student into the next session's first term.
     *
     * Idempotent: the unique key is (student, session, term), so re-running a
     * promotion returns the existing row rather than failing halfway through.
     */
    private function enroll(StudentEnrollment $from, int $classSectionId, ?int $streamId, AcademicSession $session, Term $term): void
    {
        $enrollment = StudentEnrollment::firstOrCreate(
            [
                'student_id' => $from->student_id,
                'academic_session_id' => $session->id,
                'term_id' => $term->id,
            ],
            [
                // Stamped explicitly: BelongsToBranch does not stamp branch_id
                // while an admin is in All-Branches mode, which would orphan the
                // row from every scoped query.
                'branch_id' => $from->branch_id,
                'class_section_id' => $classSectionId,
                'stream_id' => $streamId,
                'residence_type' => $from->residence_type,
                'enrollment_date' => $session->start_date,
                'status' => 'active',
            ]
        );

        // Without this the student is enrolled but registered for no subjects, so
        // marks entry and report cards show them with an empty subject list.
        $enrollment->syncCoreSubjects();
    }

    private function name(StudentEnrollment $enrollment): string
    {
        return trim(($enrollment->student?->first_name ?? '').' '.($enrollment->student?->last_name ?? ''))
            ?: '#'.$enrollment->id;
    }
}
