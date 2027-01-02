<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\ClassSection;
use App\Models\GceCandidate;
use App\Models\GcePriorResult;
use App\Models\GceRegistrationSession;
use App\Models\GceSubject;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\GceRegistrationService;
use App\Support\SchoolCsv;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Candidate entries for a GCE series: who is sitting, in what subjects, and
 * what the school owes the Board for them.
 */
class GceCandidateController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'gce-registration';

    private ?bool $seesOutsidersMemo = null;

    public function __construct(private GceRegistrationService $registration) {}

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('gce-registration.edit', ['setStatus', 'collection']),
            static::can('gce-registration.export', ['exportCsv', 'entrySlip', 'entryList']),
            static::can('gce-registration.view|gce-registration.edit|gce-money.collect|gce-money.manage', ['followUp']),
            // Whoever takes GCE money opens the entry to take it.
            static::can('gce-registration.view|gce-registration.create|gce-registration.edit|gce-registration.delete|gce-money.collect|gce-money.manage', ['index']),
            static::can('gce-registration.edit|gce-money.collect|gce-money.manage', ['edit']),
            static::can('gce-registration.create|gce-external.enter', ['create']),
            static::can('gce-registration.create|gce-registration.edit', ['priorResults', 'addPriorResult', 'removePriorResult']),
        ];
    }

    public function index(Request $request, GceRegistrationSession $session)
    {
        $all = $session->candidates()
            ->with(['student:id,student_id,first_name,other_names,last_name', 'external', 'subjects:id,code,name'])
            ->get()
            ->sortBy('candidate_number')
            ->values();

        $show = (string) $request->input('show');
        $candidates = $all
            ->when($request->input('status'), fn ($c, $status) => $c->where('status', $status))
            ->when($show === 'unpaid', fn ($c) => $c->reject(fn ($x) => $x->isPaid() || $x->status === 'withdrawn'))
            ->when($show === 'unsent', fn ($c) => $c->where('status', 'draft'))
            ->when($show === 'documents', fn ($c) => $c->filter(fn ($x) => $x->isExternal() && $x->external?->missingDocuments()))
            ->when($show === 'external', fn ($c) => $c->filter->isExternal())
            ->values();

        return view('admin.gce.candidates.index', [
            'session' => $session->load('forms'),
            'candidates' => $candidates,
            'show' => $show,
            'totals' => [
                'candidates' => $all->count(),
                'entries' => $all->sum(fn ($c) => $c->subjects->count()),
                'fees' => $all->sum(fn ($c) => (float) $c->fee_amount),
                'paid' => $all->sum(fn ($c) => (float) $c->amount_paid),
            ],
            'counts' => [
                'unpaid' => $all->reject(fn ($x) => $x->isPaid() || $x->status === 'withdrawn')->count(),
                'unsent' => $all->where('status', 'draft')->count(),
                'documents' => $all->filter(fn ($x) => $x->isExternal() && $x->external?->missingDocuments())->count(),
                'external' => $all->filter->isExternal()->count(),
            ],
            // Who is still missing is the question that matters while a series
            // is open, so it sits on the same screen as who is entered.
            'outstanding' => $this->registration->eligible($session)->count(),
        ]);
    }

    public function create(Request $request, GceRegistrationSession $session)
    {
        $session->load('forms');

        return view('admin.gce.candidates.create', [
            'session' => $session,
            'eligible' => $this->registration->eligible($session, $request->input('class_section_id')),
            'gceSubjects' => GceSubject::active()->forLevel($session->level)->orderBy('code')->get(),
            'classSections' => ClassSection::whereIn('form_id', $session->forms->pluck('id'))
                ->where('is_active', true)->orderBy('name')->get(),
            'externals' => \App\Support\GceCentre::enabled()
                ? \App\Models\GceExternalCandidate::whereNotIn('id', $session->candidates()->whereNotNull('gce_external_candidate_id')->pluck('gce_external_candidate_id'))
                    ->orderBy('last_name')->orderBy('first_name')->get()
                : collect(),
        ]);
    }

    public function store(Request $request, GceRegistrationSession $session)
    {
        $validated = $request->validate([
            'student_id' => ['required', 'exists:students,id'],
            'student_enrollment_id' => ['nullable', 'exists:student_enrollments,id'],
            'gce_subject_ids' => ['required', 'array', 'min:1'],
            'gce_subject_ids.*' => ['required', 'exists:gce_subjects,id'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
            'o_level_equivalent' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $candidate = $this->registration->register(
                $session,
                Student::findOrFail($validated['student_id']),
                $validated['gce_subject_ids'],
                isset($validated['student_enrollment_id'])
                    ? StudentEnrollment::find($validated['student_enrollment_id'])
                    : null,
                $validated
            );
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.gce.candidates.index', $session)
            ->with('success', __('Entered :name as candidate :number.', [
                'name' => $candidate->person_name,
                'number' => $candidate->candidate_number,
            ]));
    }

    public function edit(GceCandidate $candidate)
    {
        $candidate->load(['student', 'external', 'subjects', 'registrationSession', 'feeLines', 'payments.takenBy', 'payments.reversedBy']);
        $money = app(\App\Services\GceMoney::class);

        return view('admin.gce.candidates.edit', [
            'candidate' => $candidate,
            'session' => $candidate->registrationSession,
            'gceSubjects' => GceSubject::active()->forLevel($candidate->registrationSession->level)->orderBy('code')->get(),
            'paid' => $money->paidOn($candidate),
            'postedPaid' => $money->paidOn($candidate, posted: true),
            'movable' => $money->movable($candidate),
            'boxes' => \App\Models\PaymentAccount::active()->orderBy('title')->get(),
            // An outside entry is changed only by someone who may enter outside candidates.
            'mayChange' => ! $candidate->isExternal() || auth()->user()->can('gce-external.enter'),
        ]);
    }

    public function update(Request $request, GceCandidate $candidate)
    {
        $this->outsideNeedsRight($candidate);
        $validated = $request->validate([
            'gce_subject_ids' => ['required', 'array', 'min:1'],
            'gce_subject_ids.*' => ['required', 'exists:gce_subjects,id'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
            'o_level_equivalent' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->registration->updateSubjects($candidate, $validated['gce_subject_ids'], $validated);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.gce.candidates.index', $candidate->gce_registration_session_id)
            ->with('success', __('Entry updated.'));
    }

    public function setStatus(Request $request, GceCandidate $candidate)
    {
        $this->outsideNeedsRight($candidate);
        $validated = $request->validate([
            'status' => ['required', 'in:draft,submitted,confirmed,withdrawn'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->registration->setStatus($candidate, $validated['status'], $validated['reason'] ?? null);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('Entry is now :status.', ['status' => __(ucfirst($validated['status']))]));
    }

    /** The result slip and certificate: received from the Board, and who collected them, when, with what ID. */
    public function collection(Request $request, GceCandidate $candidate)
    {
        $validated = $request->validate([
            'slip_received_on' => ['nullable', 'date', 'before_or_equal:today'],
            'certificate_received_on' => ['nullable', 'date', 'before_or_equal:today'],
            'collected_by' => ['nullable', 'string', 'max:150', 'required_with:collected_on'],
            'collected_on' => ['nullable', 'date', 'before_or_equal:today', 'required_with:collected_by'],
            'collected_id_shown' => ['nullable', 'string', 'max:100', 'required_with:collected_by'],
        ]);

        $handedNow = filled($validated['collected_by'] ?? null) && $candidate->collected_by === null;
        $candidate->update($validated + ['handed_over_by' => $handedNow ? auth()->id() : $candidate->handed_over_by]);

        return back()->with('success', __('Saved.'));
    }

    /** Every open series: what is still to do. */
    public function followUp()
    {
        $series = GceRegistrationSession::whereIn('status', ['open', 'closed', 'submitted'])
            ->with(['candidates.external', 'candidates.student'])
            ->orderByDesc('exam_year')->orderBy('level')->get()
            ->map(fn ($s) => [
                'session' => $s,
                'unpaid' => $s->candidates->reject(fn ($c) => $c->isPaid() || $c->status === 'withdrawn')->count(),
                'unsent' => $s->candidates->where('status', 'draft')->count(),
                'owingConfirmed' => $s->candidates->filter(fn ($c) => $c->status === 'confirmed' && ! $c->isPaid())->count(),
                'documents' => $s->candidates->filter(fn ($c) => $c->isExternal() && $c->external?->missingDocuments())->count(),
                'uncollected' => $s->candidates->filter(fn ($c) => $c->certificate_received_on && ! $c->collected_by)->count(),
                'held' => app(\App\Services\GceMoney::class)->held($s),
            ]);

        return view('admin.gce.follow-up', ['series' => $series]);
    }

    public function destroy(GceCandidate $candidate)
    {
        $this->outsideNeedsRight($candidate);
        $sessionId = $candidate->gce_registration_session_id;

        if (in_array($candidate->status, ['confirmed', 'submitted'], true)) {
            return back()->with('error', __('This entry has gone to the Board. Withdraw it rather than deleting it.'));
        }

        // Money taken stays with its entry: its receipts and ledger entries name it.
        if ($candidate->payments()->exists()) {
            return back()->with('error', __('Money has been recorded for this entry, so it cannot be removed. Withdraw it instead.'));
        }

        $candidate->delete();

        return redirect()->route('admin.gce.candidates.index', $sessionId)
            ->with('success', __('Entry removed.'));
    }

    // ----------------------------------------------------------------- output

    /** The file the school actually sends to the Board. */
    public function exportCsv(GceRegistrationSession $session): StreamedResponse
    {
        $candidates = $session->candidates()
            ->with(['student', 'external', 'subjects', 'enrollment.classSection'])
            ->get()
            ->sortBy('candidate_number');

        $filename = 'gce-'.$session->exam_year.'-'.$session->level.'-'.__('entries').'.csv';

        return response()->streamDownload(function () use ($session, $candidates) {
            $out = fopen('php://output', 'w');

            // Excel reads UTF-8 as Latin-1 without this, mangling accented names.
            fwrite($out, "\xEF\xBB\xBF");

            // The columns come from config/gce.php, so they can follow the
            // Board's own template once the school has a copy of it.
            $columns = config('gce.export_columns');
            SchoolCsv::put($out, array_map(fn ($c) => __($c), array_keys($columns)));

            foreach ($candidates as $candidate) {
                SchoolCsv::put($out, array_map(fn ($field) => $this->cell($candidate, $session, $field), array_values($columns)));
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** The slip a candidate signs and keeps. */
    public function entrySlip(GceCandidate $candidate)
    {
        abort_if($candidate->isExternal() && ! $this->seesOutsiders(), 403);
        $candidate->load(['student', 'external', 'subjects', 'registrationSession', 'enrollment.classSection', 'feeLines']);

        return Pdf::loadView('admin.gce.entry-slip', [
            'candidate' => $candidate,
            'session' => $candidate->registrationSession,
            'school' => SchoolSetting::current(),
        ])->setPaper('a4', 'portrait')->stream('gce-entry-'.str($candidate->candidate_number)->replace('/', '-')->slug().'.pdf');
    }

    /** The full entry list, for the file copy and the noticeboard. */
    public function entryList(GceRegistrationSession $session)
    {
        $candidates = $session->candidates()
            ->with(['student', 'external', 'subjects', 'enrollment.classSection'])
            ->get()
            ->sortBy('candidate_number');

        return Pdf::loadView('admin.gce.entry-list', [
            'session' => $session,
            'candidates' => $candidates,
            'school' => SchoolSetting::current(),
        ])->setPaper('a4', 'landscape')->stream('gce-entry-list-'.$session->exam_year.'.pdf');
    }

    /** One cell of the CSV, by the field named in config/gce.php. */
    private function cell(GceCandidate $candidate, GceRegistrationSession $session, string $field): mixed
    {
        $person = $candidate->person();
        $external = $candidate->isExternal();
        // An outside person's ID card and birth details only for who may see outside candidates.
        $private = $external && ! ($this->seesOutsidersMemo ??= $this->seesOutsiders());
        if ($private && in_array($field, ['date_of_birth', 'place_of_birth', 'id_card_number'], true)) {
            return null;
        }

        return match ($field) {
            'centre_number' => $session->centre_number ?: \App\Support\GceCentre::number(),
            'candidate_number' => $candidate->candidate_number,
            'matricule' => $external ? null : $person?->student_id,
            'kind' => $external ? __('External') : __('School'),
            'surname' => $person?->last_name,
            'other_names' => trim(($person?->first_name ?? '').' '.($person?->other_names ?? '')),
            'date_of_birth' => $person?->date_of_birth?->format('Y-m-d'),
            'place_of_birth' => $person?->place_of_birth,
            'gender' => $person?->gender,
            'id_card_number' => $external ? $person?->id_card_number : null,
            'class' => $candidate->enrollment?->classSection?->name,
            'subject_count' => $candidate->subjects->count(),
            // One cell of codes: one row per candidate, not one per subject.
            'subject_codes' => $candidate->subjects->pluck('code')->join(' '),
            'fee' => (float) $candidate->fee_amount,
            'paid' => (float) $candidate->amount_paid,
            'status' => $candidate->status,
            default => null,
        };
    }

    /** An outside candidate's entry is changed only by who may enter outside candidates. */
    private function outsideNeedsRight(GceCandidate $candidate, string $right = 'gce-external.enter'): void
    {
        abort_if($candidate->isExternal() && ! auth()->user()->can($right), 403);
    }

    /** Whether outside candidates' ID card and birth details may be shown to this person. */
    private function seesOutsiders(): bool
    {
        $user = auth()->user();

        return $user->can('gce-external.view') || $user->can('gce-external.enter');
    }

    /** A pupil's earlier GCE results, so A Level entries can count the O Level passes. */
    public function priorResults(Student $student)
    {
        return view('admin.gce.prior-results', [
            'student' => $student,
            'results' => GcePriorResult::where('student_id', $student->id)->orderBy('exam_year')->orderBy('subject')->get(),
            'boardSubjects' => GceSubject::active()->orderBy('name')->get(['name', 'level']),
        ]);
    }

    public function addPriorResult(Request $request, Student $student)
    {
        $data = $request->validate([
            'exam_year' => ['required', 'integer', 'min:1970', 'max:'.now()->year],
            'level' => ['required', Rule::in(['o_level', 'a_level'])],
            'subject' => ['required', 'string', 'max:150'],
            'grade' => ['required', 'string', 'max:5'],
        ]);
        GcePriorResult::create(['student_id' => $student->id, 'subject' => trim($data['subject']), 'grade' => strtoupper(trim($data['grade']))] + $data);

        return back()->with('success', __('Result added.'));
    }

    public function removePriorResult(Student $student, GcePriorResult $result)
    {
        abort_unless((int) $result->student_id === (int) $student->id, 404);
        $result->delete();

        return back()->with('success', __('Removed.'));
    }

}
