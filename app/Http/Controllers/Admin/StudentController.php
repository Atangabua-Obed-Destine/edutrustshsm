<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StudentController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'student';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('student.view', ['history', 'historyPdf']),
            static::can('student.view', ['getFormStreams', 'getFormSections']),
        ];
    }

    public function index(Request $request)
    {
        $currentSession = AcademicSession::current();
        $query = Student::with(['guardian', 'currentEnrollment.classSection.form']);

        // Search
        if ($search = trim((string) $request->input('search'))) {
            // Every word must match somewhere, so "Marie Ngono" and
            // "Ngono Marie" both find her, as does part of a matricule.
            // And by a parent's phone number, which is often what the
            // person at the desk has.
            \App\Support\Search::apply($query, $search, ['student_id', 'first_name', 'last_name', 'other_names', 'guardian.guardian_phone']);
        }

        // Filter by status
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        // Filter by class
        if ($classId = $request->input('class_section_id')) {
            $query->whereHas('currentEnrollment', fn ($q) => $q->where('class_section_id', $classId));
        }

        // Scope to the active school level (via the student's current class's form)
        $schoolLevel = \App\Support\LevelContext::current();
        $query->whereHas('currentEnrollment.classSection.form', fn ($q) => $q->where('school_level', $schoolLevel));

        $classSections = ClassSection::where('is_active', true)
            ->whereHas('form', fn ($q) => $q->where('school_level', $schoolLevel))
            ->with('form')->orderBy('name')->get();

        $list = $this->studentList($request)->filters([
            __('Search') => $search ?: null,
            __('Status') => $status ? __(ucfirst($status)) : null,
            __('Class') => $classId ? $classSections->firstWhere('id', (int) $classId)?->name : null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $students = $list->paginate($query);

        return view('admin.students.index', compact('students', 'classSections', 'currentSession', 'list'));
    }

    /** The student list's columns: what sorts, and what an export writes. */
    private function studentList(Request $request): \App\Support\Listing
    {
        // The class this year, as a value the list can sort on.
        $currentClass = fn () => \App\Models\StudentEnrollment::query()
            ->join('class_sections', 'class_sections.id', '=', 'student_enrollments.class_section_id')
            ->join('academic_sessions', 'academic_sessions.id', '=', 'student_enrollments.academic_session_id')
            ->whereColumn('student_enrollments.student_id', 'students.id')
            ->where('academic_sessions.is_current', true)
            ->where('student_enrollments.status', 'active')
            ->select('class_sections.name')
            ->limit(1);

        return new \App\Support\Listing($request, 'students', __('Students'), [
            'student_id' => ['label' => __('Student ID'), 'sort' => 'students.student_id', 'value' => fn ($s) => $s->student_id],
            'name' => ['label' => __('Name'), 'sort' => ['students.last_name', 'students.first_name'], 'value' => fn ($s) => $s->full_name],
            'gender' => ['label' => __('Gender'), 'sort' => 'students.gender', 'value' => fn ($s) => __(ucfirst((string) $s->gender))],
            'class' => ['label' => __('Class'), 'sort' => fn ($q, $dir) => $q->orderBy($currentClass(), $dir)->orderBy('students.last_name'),
                'value' => fn ($s) => $s->currentEnrollment?->classSection?->name],
            'phone' => ['label' => __('Guardian Phone'), 'value' => fn ($s) => $s->guardian?->emergency_contact_phone],
            'status' => ['label' => __('Status'), 'sort' => 'students.status', 'value' => fn ($s) => __(ucfirst((string) $s->status))],
        ], default: 'name');
    }

    public function create()
    {
        $currentSession = AcademicSession::current();
        $settings = SchoolSetting::current();
        $batches = Batch::where('is_active', true)->orderBy('name')->get();
        $forms = Form::active()->forCurrentLevel()->ordered()->get();
        $terms = Term::orderBy('term_number')->get();

        // The sub-levels of whichever school level the admin is working in —
        // nursery/primary, or the secondary cycles.
        $schoolLevel = \App\Support\LevelContext::current();
        $levels = Form::subLevelsFor($schoolLevel);

        // The class dropdown is filtered by education system as well as level,
        // so a school whose classes are all French would open on an empty list
        // with nothing to say why. Start on a system that actually has classes.
        $educationSystem = $forms->contains('education_system', 'english')
            ? 'english'
            : ($forms->first()->education_system ?? 'english');

        return view('admin.students.create', compact(
            'currentSession', 'settings', 'batches', 'forms', 'terms',
            'levels', 'schoolLevel', 'educationSystem'
        ));
    }

    public function store(Request $request)
    {
        // Determine cycle for conditional document validation
        $formModel = $request->input('form_id') ? Form::find($request->input('form_id')) : null;
        $isSecondCycle = $formModel && $formModel->level === 'second_cycle';
        $hasStreams = $formModel && $formModel->has_streams;
        // A class that is one stream (Lower Sixth Science) decides the pupil's stream.
        if ($sectionStream = \App\Models\ClassSection::whereKey((int) $request->input('class_section_id'))->value('stream_id')) {
            $request->merge(['stream_id' => $sectionStream]);
        }

        // The section and stream have to belong to the form being admitted into.
        // The screen guarantees that by resetting them whenever the form changes,
        // but a replayed or hand-made POST does not, and the result would be a
        // pupil sitting in another form's class with that form's subjects.
        $formId = $formModel?->id ?? 0;

        $validated = $request->validate([
            // Tab 1: Admission & Class
            'batch_id'          => ['required', 'exists:batches,id'],
            'admission_date'    => ['required', 'date'],
            'form_id'           => ['required', 'exists:forms,id'],
            'stream_id'         => [
                $hasStreams ? 'required' : 'nullable',
                Rule::exists('form_stream', 'stream_id')->where('form_id', $formId),
            ],
            'class_section_id'  => [
                'required',
                Rule::exists('class_sections', 'id')->where('form_id', $formId),
            ],
            'term_id'           => ['required', 'exists:terms,id'],
            'residence_type'    => ['required', 'in:day,boarding,half_boarding'],
            // Tab 2: Personal Information
            'first_name'        => ['required', 'string', 'max:100'],
            'last_name'         => ['required', 'string', 'max:100'],
            'other_names'       => ['nullable', 'string', 'max:100'],
            'date_of_birth'     => ['required', 'date', 'before:today'],
            'gender'            => ['required', 'in:male,female'],
            'blood_group'       => ['nullable', 'string', 'max:5'],
            'nationality'       => ['nullable', 'string', 'max:100'],
            'place_of_birth'    => ['nullable', 'string', 'max:150'],
            'region_of_origin'  => ['nullable', 'string', 'max:100'],
            'religion'          => ['nullable', 'string', 'max:50'],
            // Tab 3: Contact & Address
            'phone'             => ['nullable', 'string', 'max:20'],
            'email'             => ['nullable', 'email', 'max:100'],
            'home_address'      => ['nullable', 'string', 'max:500'],
            'town'              => ['nullable', 'string', 'max:100'],
            'previous_school'   => ['nullable', 'string', 'max:200'],
            'previous_class'    => ['nullable', 'string', 'max:100'],
            // Tab 4: Family & Guardians
            'father_name'       => ['nullable', 'string', 'max:150'],
            'father_phone'      => ['nullable', 'string', 'max:20'],
            'father_email'      => ['nullable', 'email', 'max:100'],
            'father_occupation' => ['nullable', 'string', 'max:100'],
            'father_address'    => ['nullable', 'string', 'max:300'],
            'mother_name'       => ['nullable', 'string', 'max:150'],
            'mother_phone'      => ['nullable', 'string', 'max:20'],
            'mother_email'      => ['nullable', 'email', 'max:100'],
            'mother_occupation' => ['nullable', 'string', 'max:100'],
            'mother_address'    => ['nullable', 'string', 'max:300'],
            'guardian_name'     => ['nullable', 'string', 'max:150'],
            'guardian_relationship' => ['nullable', 'string', 'max:50'],
            'guardian_phone'    => ['nullable', 'string', 'max:20'],
            'guardian_email'    => ['nullable', 'email', 'max:100'],
            'emergency_contact_name'         => ['required', 'string', 'max:150'],
            'emergency_contact_phone'        => ['required', 'string', 'max:20'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:50'],
            // Tab 5: Documents
            'photo_file'                => ['nullable', 'image', 'max:2048'],
            'birth_certificate_file'    => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'primary_certificate_file'  => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'gce_ol_certificate_file'   => [$isSecondCycle ? 'required' : 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'transfer_certificate_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'medical_certificate_file'  => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'gce_ol_certificate_file.required' => 'GCE Ordinary Level certificate is required for Second Cycle admission.',
            'stream_id.required' => 'Please select a stream for this form.',
            'stream_id.exists' => __('That stream does not belong to the selected form.'),
            'class_section_id.exists' => __('That section does not belong to the selected form.'),
        ]);

        try {
        $student = DB::transaction(function () use ($validated, $request) {
            // 1. Resolve guardian record — reuse an existing parent (matched by
            //    email; on a shared phone, only once the clerk says it is the
            //    same family) so siblings share ONE guardian account.
            $guardian = app(\App\Services\GuardianResolver::class)->resolve([
                'father_name'       => $validated['father_name'] ?? null,
                'father_phone'      => $validated['father_phone'] ?? null,
                'father_email'      => $validated['father_email'] ?? null,
                'father_occupation' => $validated['father_occupation'] ?? null,
                'father_address'    => $validated['father_address'] ?? null,
                'mother_name'       => $validated['mother_name'] ?? null,
                'mother_phone'      => $validated['mother_phone'] ?? null,
                'mother_email'      => $validated['mother_email'] ?? null,
                'mother_occupation' => $validated['mother_occupation'] ?? null,
                'mother_address'    => $validated['mother_address'] ?? null,
                'guardian_name'     => $validated['guardian_name'] ?? null,
                'guardian_relationship' => $validated['guardian_relationship'] ?? null,
                'guardian_phone'    => $validated['guardian_phone'] ?? null,
                'guardian_email'    => $validated['guardian_email'] ?? null,
                'emergency_contact_name'         => $validated['emergency_contact_name'],
                'emergency_contact_phone'        => $validated['emergency_contact_phone'],
                'emergency_contact_relationship' => $validated['emergency_contact_relationship'] ?? null,
            ], $request->input('same_family'), canAsk: true);

            // 2. Generate student ID: SchoolCode + BatchShortcode + Sequential(0001)
            $studentId = Student::nextMatricule(Batch::findOrFail($validated['batch_id']));

            // 3. Handle file uploads
            $photoPath = $request->hasFile('photo_file')
                ? $request->file('photo_file')->store('students/photos', 'public') : null;
            $birthCertPath = $request->hasFile('birth_certificate_file')
                ? $request->file('birth_certificate_file')->store('students/documents', 'local') : null;
            $primaryCertPath = $request->hasFile('primary_certificate_file')
                ? $request->file('primary_certificate_file')->store('students/documents', 'local') : null;
            $gceOlCertPath = $request->hasFile('gce_ol_certificate_file')
                ? $request->file('gce_ol_certificate_file')->store('students/documents', 'local') : null;
            $transferCertPath = $request->hasFile('transfer_certificate_file')
                ? $request->file('transfer_certificate_file')->store('students/documents', 'local') : null;
            $medicalCertPath = $request->hasFile('medical_certificate_file')
                ? $request->file('medical_certificate_file')->store('students/documents', 'local') : null;

            // 4. Create student record
            $student = Student::create([
                'student_id'          => $studentId,
                'batch_id'            => $validated['batch_id'],
                'first_name'          => $validated['first_name'],
                'last_name'           => $validated['last_name'],
                'other_names'         => $validated['other_names'] ?? null,
                'date_of_birth'       => $validated['date_of_birth'],
                'gender'              => $validated['gender'],
                'blood_group'         => $validated['blood_group'] ?? null,
                'nationality'         => $validated['nationality'] ?? 'Cameroonian',
                'place_of_birth'      => $validated['place_of_birth'] ?? null,
                'region_of_origin'    => $validated['region_of_origin'] ?? null,
                'religion'            => $validated['religion'] ?? null,
                'phone'               => $validated['phone'] ?? null,
                'email'               => $validated['email'] ?? null,
                'home_address'        => $validated['home_address'] ?? null,
                'town'                => $validated['town'] ?? null,
                'previous_school'     => $validated['previous_school'] ?? null,
                'previous_class'      => $validated['previous_class'] ?? null,
                'guardian_id'         => $guardian->id,
                'photo'               => $photoPath,
                'birth_certificate'   => $birthCertPath,
                'primary_certificate' => $primaryCertPath,
                'gce_ol_certificate'  => $gceOlCertPath,
                'transfer_certificate' => $transferCertPath,
                'medical_certificate' => $medicalCertPath,
                'status'              => 'active',
                'admission_date'      => $validated['admission_date'],
            ]);

            // 5. Create enrollment for current session
            $currentSession = AcademicSession::current();
            if ($currentSession) {
                $enrollment = StudentEnrollment::create([
                    'student_id'          => $student->id,
                    'academic_session_id' => $currentSession->id,
                    'term_id'             => $validated['term_id'],
                    'class_section_id'    => $validated['class_section_id'],
                    'stream_id'           => $validated['stream_id'] ?? null,
                    'residence_type'      => $validated['residence_type'],
                    'enrollment_date'     => $validated['admission_date'],
                    'status'              => 'active',
                ]);

                // Register the form's core subjects, or the student arrives
                // enrolled in a class but studying nothing.
                $enrollment->syncCoreSubjects();
            }

            return $student;
        });
        } catch (\App\Exceptions\GuardianMatchNeedsAnswer $question) {
            // Nothing was saved: ask, and keep what was typed.
            return back()->withInput($request->except(['photo_file', 'birth_certificate_file', 'primary_certificate_file', 'gce_ol_certificate_file', 'transfer_certificate_file', 'medical_certificate_file']))
                ->with('guardian_question', $question->question());
        }

        return redirect()->route('admin.students.show', $student)
            ->with('success', "Student registered successfully. Student ID: {$student->student_id}");
    }

    public function show(Student $student)
    {
        $student->load([
            'batch',
            'guardian',
            'enrollments.academicSession',
            'enrollments.classSection.form',
            'enrollments.term',
            'enrollments.stream',
            'currentEnrollment.academicSession',
            'currentEnrollment.classSection.form',
            'currentEnrollment.term',
            'currentEnrollment.stream',
            'currentEnrollment.studentSubjects.subject',
        ]);

        return view('admin.students.show', compact('student'));
    }

    /**
     * One pupil across every term they have been here.
     *
     * Report cards exist per term and nothing put them side by side, so
     * "how has this child been doing" could only be answered by opening six
     * documents at once.
     */
    public function history(Student $student, \App\Services\StudentAcademicHistoryService $history)
    {
        $student->load('guardian');

        return view('admin.students.history', [
            'student' => $student,
            'history' => $history->forStudent($student),
        ]);
    }

    /** The same record as a document, for a transfer or a file. */
    public function historyPdf(Student $student, \App\Services\StudentAcademicHistoryService $history)
    {
        return \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.students.history-pdf', [
            'student' => $student,
            'history' => $history->forStudent($student),
            'school' => SchoolSetting::current(),
        ])->setPaper('a4')->download('academic-record-'.str($student->student_id)->slug().'.pdf');
    }

    public function edit(Student $student)
    {
        $student->load(['guardian', 'currentEnrollment']);
        $currentSession = AcademicSession::current();
        $classSections = ClassSection::where('is_active', true)->whereHas('form', fn($q) => $q->forCurrentLevel())->with('form')->orderBy('name')->get();

        return view('admin.students.edit', compact('student', 'classSections', 'currentSession'));
    }

    public function update(Request $request, Student $student)
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'other_names' => ['nullable', 'string', 'max:100'],
            'date_of_birth' => ['required', 'date', 'before:today'],
            'gender' => ['required', 'in:male,female'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'place_of_birth' => ['nullable', 'string', 'max:150'],
            'religion' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:100'],
            'home_address' => ['nullable', 'string', 'max:500'],
            'status' => ['required', 'in:active,graduated,withdrawn,suspended,expelled'],
            // Guardian
            'father_name' => ['nullable', 'string', 'max:150'],
            'father_phone' => ['nullable', 'string', 'max:20'],
            'father_email' => ['nullable', 'email', 'max:100'],
            'father_occupation' => ['nullable', 'string', 'max:100'],
            'father_address' => ['nullable', 'string', 'max:300'],
            'mother_name' => ['nullable', 'string', 'max:150'],
            'mother_phone' => ['nullable', 'string', 'max:20'],
            'mother_email' => ['nullable', 'email', 'max:100'],
            'mother_occupation' => ['nullable', 'string', 'max:100'],
            'mother_address' => ['nullable', 'string', 'max:300'],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'guardian_relationship' => ['nullable', 'string', 'max:50'],
            'guardian_phone' => ['nullable', 'string', 'max:20'],
            'guardian_email' => ['nullable', 'email', 'max:100'],
            'emergency_contact_name' => ['required', 'string', 'max:150'],
            'emergency_contact_phone' => ['required', 'string', 'max:20'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:50'],
            // Enrollment
            'class_section_id' => ['nullable', 'exists:class_sections,id'],
            'residence_type' => ['nullable', 'in:day,boarding,half_boarding'],
        ]);

        DB::transaction(function () use ($validated, $student) {
            // Update student
            $student->update([
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'other_names' => $validated['other_names'] ?? null,
                'date_of_birth' => $validated['date_of_birth'],
                'gender' => $validated['gender'],
                'nationality' => $validated['nationality'] ?? 'Cameroonian',
                'place_of_birth' => $validated['place_of_birth'] ?? null,
                'religion' => $validated['religion'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'home_address' => $validated['home_address'] ?? null,
                'status' => $validated['status'],
            ]);

            // Update guardian
            if ($student->guardian) {
                $student->guardian->update([
                    'father_name' => $validated['father_name'] ?? null,
                    'father_phone' => $validated['father_phone'] ?? null,
                    'father_email' => $validated['father_email'] ?? null,
                    'father_occupation' => $validated['father_occupation'] ?? null,
                    'father_address' => $validated['father_address'] ?? null,
                    'mother_name' => $validated['mother_name'] ?? null,
                    'mother_phone' => $validated['mother_phone'] ?? null,
                    'mother_email' => $validated['mother_email'] ?? null,
                    'mother_occupation' => $validated['mother_occupation'] ?? null,
                    'mother_address' => $validated['mother_address'] ?? null,
                    'guardian_name' => $validated['guardian_name'] ?? null,
                    'guardian_relationship' => $validated['guardian_relationship'] ?? null,
                    'guardian_phone' => $validated['guardian_phone'] ?? null,
                    'guardian_email' => $validated['guardian_email'] ?? null,
                    'emergency_contact_name' => $validated['emergency_contact_name'],
                    'emergency_contact_phone' => $validated['emergency_contact_phone'],
                    'emergency_contact_relationship' => $validated['emergency_contact_relationship'] ?? null,
                ]);
            }

            // Update enrollment if class changed
            if ($validated['class_section_id'] ?? null) {
                $enrollment = $student->currentEnrollment;
                if ($enrollment) {
                    // Do NOT derive stream_id from the section: class_sections has no
                    // stream_id column, so this used to write null and silently wipe
                    // the student's stream (breaking subject sync and fee resolution).
                    // The edit form has no stream field, so preserve what's there.
                    $moved = (int) $enrollment->class_section_id !== (int) $validated['class_section_id'];
                    $enrollment->update([
                        'class_section_id' => $validated['class_section_id'],
                        'residence_type' => $validated['residence_type'] ?? $enrollment->residence_type,
                    ]);
                    // A pupil moved to another class takes that class's
                    // subjects and is billed anything its structure adds.
                    // Fees already billed are left as they are.
                    if ($moved) {
                        $enrollment->unsetRelation('classSection');
                        $enrollment->syncCoreSubjects();
                        $enrollment->syncFees();
                    }
                }
            }
        });

        return redirect()->route('admin.students.show', $student)
            ->with('success', 'Student updated successfully.');
    }

    // ===== AJAX Endpoints for cascading dropdowns =====

    public function getFormStreams(Form $form)
    {
        return response()->json(
            $form->streams()->where('is_active', true)->get(['streams.id', 'streams.name', 'streams.code'])
        );
    }

    public function getFormSections(Form $form)
    {
        return response()->json(
            ClassSection::where('form_id', $form->id)
                ->where('is_active', true)
                ->orderBy('section')
                ->get(['id', 'name', 'section'])
        );
    }
}
