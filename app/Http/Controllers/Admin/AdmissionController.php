<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\AdmissionStep;
use App\Models\Batch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Stream;
use App\Models\Term;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class AdmissionController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'admission';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('admission.view', ['index', 'show', 'sectionsByForm', 'streamsByForm']),
            static::can('admission.accept', ['accept', 'updateStatus', 'step']),
            static::can('admission.reject', ['reject']),
            static::can('admission.enrol', ['enrol']),
        ];
    }

    /**
     * Applications list with filters.
     */
    public function index(Request $request)
    {
        $query = AdmissionApplication::with(['applicant', 'form', 'stream', 'academicSession']);

        // Filter by status
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        // Filter by form
        if ($formId = $request->input('form_id')) {
            $query->where('form_id', $formId);
        }

        // Filter by stream
        if ($streamId = $request->input('stream_id')) {
            $query->where('stream_id', $streamId);
        }

        // Search by application number or name
        if ($search = $request->input('search')) {
            \App\Support\Search::apply($query, $search, ['application_number', 'first_name', 'last_name', 'phone', 'email', 'guardian_phone', 'father_phone', 'mother_phone', 'guardian_email']);
        }

        // Filter by academic session
        if ($sessionId = $request->input('academic_session_id')) {
            $query->where('academic_session_id', $sessionId);
        }

        $forms = Form::active()->forCurrentLevel()->ordered()->get();
        $streams = Stream::where('is_active', true)->orderBy('name')->get();
        $sessions = AcademicSession::orderByDesc('is_current')->orderByDesc('start_date')->get();
        $currentSession = AcademicSession::current();

        $list = $this->applicationList($request)->filters([
            __('Session') => $sessionId ? $sessions->firstWhere('id', (int) $sessionId)?->name : null,
            __('Status') => $status ? (new AdmissionApplication)->forceFill(['status' => $status])->status_badge['label'] : null,
            __('Class') => $formId ? $forms->firstWhere('id', (int) $formId)?->name : null,
            __('Stream') => $streamId ? $streams->firstWhere('id', (int) $streamId)?->name : null,
            __('Search') => $search ?: null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $applications = $list->paginate($query);

        // Stats (scoped to selected session or all)
        $statsQuery = AdmissionApplication::query();
        if ($sessionId) {
            $statsQuery->where('academic_session_id', $sessionId);
        }
        $stats = [
            'total'        => (clone $statsQuery)->count(),
            'pending'      => (clone $statsQuery)->where('status', 'pending')->count(),
            'under_review' => (clone $statsQuery)->where('status', 'under_review')->count(),
            'accepted'     => (clone $statsQuery)->where('status', 'accepted')->count(),
            'rejected'     => (clone $statsQuery)->where('status', 'rejected')->count(),
            'enrolled'     => (clone $statsQuery)->where('status', 'enrolled')->count(),
        ];

        return view('admin.admissions.index', compact('applications', 'forms', 'streams', 'sessions', 'currentSession', 'stats', 'list'));
    }

    /** The applications list's columns: what sorts, and what an export writes. */
    private function applicationList(Request $request): \App\Support\Listing
    {
        $session = fn () => DB::table('academic_sessions')->select('start_date')
            ->whereColumn('academic_sessions.id', 'admission_applications.academic_session_id')->limit(1);
        $form = fn () => DB::table('forms')->select('display_order')
            ->whereColumn('forms.id', 'admission_applications.form_id')->limit(1);
        $stream = fn () => DB::table('streams')->select('name')
            ->whereColumn('streams.id', 'admission_applications.stream_id')->limit(1);

        return new \App\Support\Listing($request, 'applications', __('Admission Applications'), [
            'number' => ['label' => __('Application #'), 'sort' => 'admission_applications.application_number',
                'value' => fn ($a) => $a->application_number],
            'name' => ['label' => __('Applicant'), 'sort' => ['admission_applications.last_name', 'admission_applications.first_name'],
                'value' => fn ($a) => $a->full_name],
            'gender' => ['label' => __('Gender'), 'value' => fn ($a) => $a->gender ? __(ucfirst((string) $a->gender)) : null],
            'date_of_birth' => ['label' => __('Date of Birth'), 'value' => fn ($a) => $a->date_of_birth],
            'session' => ['label' => __('Session'), 'sort' => fn ($q, $dir) => $q->orderBy($session(), $dir),
                'value' => fn ($a) => $a->academicSession?->name],
            'class' => ['label' => __('Class'), 'sort' => fn ($q, $dir) => $q->orderBy($form(), $dir),
                'value' => fn ($a) => $a->form?->name],
            'stream' => ['label' => __('Stream'), 'sort' => fn ($q, $dir) => $q->orderBy($stream(), $dir),
                'value' => fn ($a) => $a->stream?->name],
            'status' => ['label' => __('Status'), 'sort' => 'admission_applications.status',
                'value' => fn ($a) => $a->status_badge['label']],
            'date' => ['label' => __('Date'), 'sort' => 'admission_applications.created_at', 'value' => fn ($a) => $a->created_at],
        ], default: 'date', defaultDir: 'desc', defaultPerPage: 20);
    }

    /**
     * Review a single application.
     */
    public function show(AdmissionApplication $application)
    {
        $application->load(['applicant', 'form', 'stream', 'academicSession', 'reviewer', 'student']);

        // Data needed if admin wants to enroll
        $forms = Form::active()->forCurrentLevel()->ordered()->get();
        $streams = Stream::where('is_active', true)->orderBy('name')->get();
        $batches = Batch::where('is_active', true)->orderBy('name')->get();
        $classSections = $application->form_id
            ? ClassSection::where('form_id', $application->form_id)->where('is_active', true)->orderBy('name')->get()
            : collect();
        $terms = Term::orderBy('term_number')->get();
        $years = AcademicSession::openForAdmission();

        return view('admin.admissions.show', compact('application', 'forms', 'streams', 'batches', 'classSections', 'terms', 'years'));
    }

    /**
     * An application whose pupil is on the roll is finished. A page opened
     * before that still has its buttons, and could reopen it and enrol the
     * same child twice (round 4, P8).
     */
    private function finished(AdmissionApplication $application): ?\Illuminate\Http\RedirectResponse
    {
        return $application->status === 'enrolled' || $application->student_id !== null
            ? back()->with('error', __('This application has already been enrolled.')) : null;
    }

    /**
     * Update the status (under_review, etc.).
     */
    public function updateStatus(Request $request, AdmissionApplication $application)
    {
        if ($finished = $this->finished($application)) {
            return $finished;
        }
        $validated = $request->validate([
            'status'      => ['required', 'in:pending,under_review'],
            'admin_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $application->update([
            'status'      => $validated['status'],
            'admin_notes' => $validated['admin_notes'] ?? $application->admin_notes,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return back()->with('success', __('Application status updated to :status.', ['status' => str_replace('_', ' ', $validated['status'])]));
    }

    /**
     * Sign off, waive or send back one step before the decision.
     *
     * Steps are taken in order; a step can be sent back once signed off,
     * which clears it and every later one. Waiving and sending back say why.
     */
    public function step(Request $request, AdmissionApplication $application)
    {
        $validated = $request->validate([
            'step' => ['required', 'in:'.implode(',', AdmissionApplication::STEPS)],
            'outcome' => ['required', 'in:done,waived,returned'],
            'note' => ['nullable', 'required_if:outcome,waived,returned', 'string', 'max:1000'],
            'score' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], ['note.required_if' => __('Say why.')]);

        if (in_array($application->status, ['accepted', 'enrolled', 'rejected'], true)) {
            return back()->with('error', __('A decision has already been taken on this application.'));
        }

        $standing = $application->stepStanding();
        $step = $validated['step'];

        if ($validated['outcome'] === AdmissionStep::RETURNED) {
            if (! $standing[$step]) {
                return back()->with('error', __('That step has not been signed off, so there is nothing to send back.'));
            }
        } elseif ($application->nextStep() !== $step) {
            return back()->with('error', __('Steps are taken in order. The next one is: :step.', [
                'step' => AdmissionApplication::stepLabels()[$application->nextStep()] ?? '—',
            ]));
        }

        AdmissionStep::create([
            'branch_id' => $application->branch_id,
            'admission_application_id' => $application->id,
            'step' => $step,
            'outcome' => $validated['outcome'],
            'note' => $validated['note'] ?? null,
            'score' => $step === 'assessment' ? ($validated['score'] ?? null) : null,
            'decided_by' => auth()->id(),
            'decided_at' => now(),
        ]);

        if ($application->status === 'pending') {
            $application->update(['status' => 'under_review', 'reviewed_by' => auth()->id(), 'reviewed_at' => now()]);
        }

        return back()->with('success', __(':step: :outcome.', [
            'step' => AdmissionApplication::stepLabels()[$step],
            'outcome' => match ($validated['outcome']) {
                AdmissionStep::DONE => __('done'),
                AdmissionStep::WAIVED => __('not required'),
                default => __('sent back'),
            },
        ]));
    }

    /**
     * Accept the application.
     */
    public function accept(Request $request, AdmissionApplication $application)
    {
        if ($finished = $this->finished($application)) {
            return $finished;
        }

        // Accepting is the last step, after the others are signed off or
        // waived: the reference system's chain, not a single click.
        if (! $application->stepsComplete()) {
            return back()->with('error', __('Finish the admission steps first. Next: :step.', [
                'step' => AdmissionApplication::stepLabels()[$application->nextStep()],
            ]));
        }

        $typed = $request->validate(['admin_notes' => ['nullable', 'string', 'max:2000']]);
        $application->update([
            'status'      => 'accepted',
            'admin_notes' => array_key_exists('admin_notes', $typed) ? $typed['admin_notes'] : $application->admin_notes,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return back()->with('success', __('Application accepted. You can now enrol this student.'));
    }

    /**
     * Reject the application.
     */
    public function reject(Request $request, AdmissionApplication $application)
    {
        if ($finished = $this->finished($application)) {
            return $finished;
        }
        $validated = $request->validate([
            'admin_notes' => ['required', 'string', 'max:2000'],
        ]);

        $application->update([
            'status'      => 'rejected',
            'admin_notes' => $validated['admin_notes'],
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return back()->with('success', __('Application has been rejected.'));
    }

    /**
     * AJAX: Get sections for a form.
     */
    public function sectionsByForm(Form $form)
    {
        $sections = ClassSection::where('form_id', $form->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json($sections);
    }

    /**
     * AJAX: Get streams for a form.
     */
    public function streamsByForm(Form $form)
    {
        if (!$form->has_streams) {
            return response()->json([]);
        }

        $streams = $form->streams()->where('is_active', true)->orderBy('name')->get(['streams.id', 'streams.name']);
        return response()->json($streams);
    }

    /**
     * Enrol an accepted application → creates Student + Enrollment.
     */
    public function enrol(Request $request, AdmissionApplication $application)
    {
        if ($finished = $this->finished($application)) {
            return $finished;
        }
        if ($application->status !== 'accepted') {
            return back()->with('error', __('Only accepted applications can be enrolled.'));
        }

        // Into the year applied for; an application left over from a year
        // that has ended, into this one.
        $years = AcademicSession::openForAdmission();
        if ($years->isEmpty()) {
            return back()->withInput()->with('error', __('No school year is open. Set one as current first, or the pupil would be in no class.'));
        }

        // Admin may override form/stream placement
        $overrideFormId = $request->input('form_id', $application->form_id);
        $formModel = Form::find($overrideFormId);
        $hasStreams = $formModel && $formModel->has_streams;
        // A class that is one stream (Lower Sixth Science) decides the pupil's stream.
        if ($sectionStream = \App\Models\ClassSection::whereKey((int) $request->input('class_section_id'))->value('stream_id')) {
            $request->merge(['stream_id' => $sectionStream]);
        }

        $validated = $request->validate([
            'academic_session_id' => ['nullable', \Illuminate\Validation\Rule::in($years->pluck('id')->all())],
            'form_id'           => ['required', 'exists:forms,id'],
            'stream_id'         => [$hasStreams ? 'required' : 'nullable', 'exists:streams,id'],
            'batch_id'          => ['required', 'exists:batches,id'],
            'class_section_id'  => ['required', \Illuminate\Validation\Rule::exists('class_sections', 'id')->where('form_id', $formModel?->id ?? 0)],
            'term_id'           => ['required', 'exists:terms,id'],
            'residence_type'    => ['required', 'in:day,boarding,half_boarding'],
            'admission_date'    => ['required', 'date'],
        ], ['class_section_id.exists' => __('That section does not belong to the selected form.')]);
        $year = $years->firstWhere('id', (int) ($validated['academic_session_id'] ?? $application->academic_session_id)) ?? $years->firstWhere('is_current', true) ?? $years->first();
        // A year that has not begun is entered at its first term.
        if (! $year->is_current) {
            $validated['term_id'] = Term::orderBy('term_number')->value('id');
        }

        // Dates a school can believe, and a place in the class (round 4, H4).
        $placedForm = Form::find($validated['form_id']);
        if ($dateProblems = \App\Support\PupilDates::problems($application->date_of_birth, $validated['admission_date'], $placedForm?->level, $placedForm?->name, $year->start_date)) {
            return back()->withErrors(['admission_date' => $dateProblems])->withInput();
        }
        $section = \App\Models\ClassSection::find($validated['class_section_id']);
        if ($section && $section->isFullFor($year->id)) {
            return back()->withErrors(['class_section_id' => $year->is_current
                ? __(':class is full: :max places this year. Choose another class, or raise its places under Classes.', ['class' => $section->name, 'max' => $section->max_students])
                : __(':class is full: :max places in :year', ['class' => $section->name, 'max' => $section->max_students, 'year' => $year->name])])->withInput();
        }

        // An application for a child already on the roll (applied twice, or
        // registered at the desk meanwhile): stop until someone says this is
        // another child (round 4, H4).
        if (! $request->boolean('another_child')
            && ($already = \App\Support\PupilAlreadyRegistered::find($application->first_name, $application->last_name, $application->date_of_birth))) {
            return back()->withInput()->with('pupil_exists', \App\Support\PupilAlreadyRegistered::describe($already));
        }

        $student = DB::transaction(function () use ($application, $validated, $year) {
            // Pressed twice, or by two people: the second finds it done.
            $standing = AdmissionApplication::whereKey($application->id)->lockForUpdate()->first();
            if ($standing?->status !== 'accepted' || $standing->student_id !== null) {
                return null;
            }

            // 1. Resolve guardian — reuse an existing parent (matched by email
            //    in this branch) so siblings share ONE guardian account.
            $guardian = app(\App\Services\GuardianResolver::class)->resolve([
                'father_name'       => $application->father_name,
                'father_phone'      => $application->father_phone,
                'father_email'      => $application->father_email,
                'father_occupation' => $application->father_occupation,
                'father_address'    => $application->father_address,
                'mother_name'       => $application->mother_name,
                'mother_phone'      => $application->mother_phone,
                'mother_email'      => $application->mother_email,
                'mother_occupation' => $application->mother_occupation,
                'mother_address'    => $application->mother_address,
                'guardian_name'     => $application->guardian_name,
                'guardian_relationship' => $application->guardian_relationship,
                'guardian_phone'    => $application->guardian_phone,
                'guardian_email'    => $application->guardian_email,
                'emergency_contact_name'         => $application->emergency_contact_name,
                'emergency_contact_phone'        => $application->emergency_contact_phone,
                'emergency_contact_relationship' => $application->emergency_contact_relationship,
            ]);

            // 2. Generate student ID
            $studentId = Student::nextMatricule(Batch::findOrFail($validated['batch_id']));

            // 3. Create student from application data
            $student = Student::create([
                'student_id'          => $studentId,
                'batch_id'            => $validated['batch_id'],
                'first_name'          => $application->first_name,
                'last_name'           => $application->last_name,
                'other_names'         => $application->other_names,
                'date_of_birth'       => $application->date_of_birth,
                'gender'              => $application->gender,
                'blood_group'         => $application->blood_group,
                'nationality'         => $application->nationality,
                'place_of_birth'      => $application->place_of_birth,
                'region_of_origin'    => $application->region_of_origin,
                'religion'            => $application->religion,
                'phone'               => $application->phone,
                'email'               => $application->email,
                'home_address'        => $application->home_address,
                'town'                => $application->town,
                'previous_school'     => $application->previous_school,
                'previous_class'      => $application->previous_class,
                'guardian_id'         => $guardian->id,
                'photo'               => $application->photo,
                'birth_certificate'   => $application->birth_certificate,
                'primary_certificate' => $application->primary_certificate,
                'gce_ol_certificate'  => $application->gce_ol_certificate,
                'transfer_certificate' => $application->transfer_certificate,
                'medical_certificate' => $application->medical_certificate,
                'status'              => 'active',
                'admission_date'      => $validated['admission_date'],
            ]);

            // 4. Create enrollment
            $enrollFormId = $validated['form_id'];
            $enrollStreamId = $validated['stream_id'] ?? null;
            $enrollment = StudentEnrollment::create([
                'student_id'          => $student->id,
                'academic_session_id' => $year->id,
                'term_id'             => $validated['term_id'],
                'class_section_id'    => $validated['class_section_id'],
                'stream_id'           => $enrollStreamId,
                'residence_type'      => $validated['residence_type'],
                'enrollment_date'     => $validated['admission_date'],
                'status'              => 'active',
            ]);

            // Register the form's core subjects, or the student arrives
            // enrolled in a class but studying nothing.
            $enrollment->syncCoreSubjects();

            // 5. Update application with final placement & mark enrolled
            $standing->update([
                'status'      => 'enrolled',
                'form_id'     => $enrollFormId,
                'stream_id'   => $enrollStreamId,
                'student_id'  => $student->id,
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]);

            return $student;
        }, attempts: 3);

        if (! $student) {
            return back()->with('error', __('This application has already been enrolled.'));
        }

        return redirect()->route('admin.admissions.applications.show', $application)
            ->with('success', __('Student :name enrolled successfully with ID :id.', [
                'name' => $student->full_name,
                'id'   => $student->student_id,
            ]));
    }
}
