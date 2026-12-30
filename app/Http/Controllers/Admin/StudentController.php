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
        $query = Student::with(['guardian', 'currentEnrollment', 'openEnrollment.classSection', 'openEnrollment.academicSession', 'nextEnrollment.classSection', 'nextEnrollment.academicSession', 'lastEnrollment.classSection']);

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

        // By the pupil's place (round 4, A6): this year's class, last year's
        // while they await promotion, next year's if they start then. Pupils
        // who left have none: asked for by status, they are found by the
        // last class they sat in.
        $schoolLevel = \App\Support\LevelContext::current();
        $classId = $request->input('class_section_id');
        $placed = fn (\Closure $where) => in_array($status, ['graduated', 'withdrawn', 'expelled'], true)
            ? $query->whereHas('lastEnrollment', $where) : $query->placedIn($where);
        $inLevel = fn ($q) => $q->whereHas('classSection.form', fn ($q) => $q->where('school_level', $schoolLevel));
        // In no class at all: of the level they were last in, or of either.
        $unplaced = fn ($q) => $q->withoutPlace()->where(fn ($q) => $q->whereHas('lastEnrollment', $inLevel)->orWhereDoesntHave('enrollments'));
        if ($classId === 'none') {
            $query->where($unplaced);
        } elseif ($classId) {
            $placed(fn ($q) => $q->where('class_section_id', $classId));
            $placed($inLevel);
        } elseif ($status && ! in_array($status, ['active', 'suspended'], true)) {
            $placed($inLevel);
        } else {
            $query->where(fn ($q) => $q->placedIn($inLevel)->orWhere($unplaced));
        }

        // Who still has to bring which paper (round 4, P13).
        if ($owes = (string) $request->input('owes')) {
            $query->owingPaper($owes)->with(['openEnrollment.classSection.form', 'nextEnrollment.classSection.form']);
        }

        $classSections = ClassSection::where('is_active', true)
            ->whereHas('form', fn ($q) => $q->where('school_level', $schoolLevel))
            ->with('form')->orderBy('name')->get();

        $list = $this->studentList($request)->filters([
            __('Search') => $search ?: null,
            __('Status') => $status ? __(ucfirst($status)) : null,
            __('Class') => $classId === 'none' ? __('In no class') : ($classId ? $classSections->firstWhere('id', (int) $classId)?->name : null),
            __('Still to bring') => $owes ? (Student::paperLabels()[$owes] ?? __('Any paper')) : null,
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
            ->whereColumn('student_enrollments.student_id', 'students.id')
            ->onRoll()
            ->select('class_sections.name')
            ->limit(1);

        return new \App\Support\Listing($request, 'students', __('Students'), [
            'student_id' => ['label' => __('Student ID'), 'sort' => 'students.student_id', 'value' => fn ($s) => $s->student_id],
            'name' => ['label' => __('Name'), 'sort' => ['students.last_name', 'students.first_name'], 'value' => fn ($s) => $s->full_name],
            'gender' => ['label' => __('Gender'), 'sort' => 'students.gender', 'value' => fn ($s) => __(ucfirst((string) $s->gender))],
            'class' => ['label' => __('Class'), 'sort' => fn ($q, $dir) => $q->orderBy($currentClass(), $dir)->orderBy('students.last_name'),
                'value' => fn ($s) => $s->openEnrollment || $s->nextEnrollment || $s->hasLeft()
                    ? ($s->openEnrollment ?? $s->nextEnrollment ?? $s->lastEnrollment)?->classSection?->name : __('In no class')],
            'phone' => ['label' => __('Guardian Phone'), 'value' => fn ($s) => $s->guardian?->emergency_contact_phone],
            'status' => ['label' => __('Status'), 'sort' => 'students.status', 'value' => fn ($s) => __(ucfirst((string) $s->status))],
        ] + ($request->filled('owes') ? [
            'owes' => ['label' => __('Still to bring'), 'value' => fn ($s) => implode(', ', $s->papersOwed())],
        ] : []), default: 'name');
    }

    public function create()
    {
        // Said before five steps are filled in, not after.
        if (! $currentSession = AcademicSession::current()) {
            return redirect()->route('admin.students.index')->with('error', __('No school year is open. Set one as current first, or the pupil would be in no class.'));
        }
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
        $educationSystem = Form::systemOf($forms);

        return view('admin.students.create', compact(
            'currentSession', 'settings', 'batches', 'forms', 'terms',
            'levels', 'schoolLevel', 'educationSystem'
        ));
    }

    /** What the school should know in an emergency. @return array<string, array<int, string>> */
    private static function healthRules(): array
    {
        return [
            'allergies' => ['nullable', 'string', 'max:1000'],
            'medical_conditions' => ['nullable', 'string', 'max:1000'],
            'special_needs' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** The files of a pupil's record; none is ever required (round 4, P13). @return array<string, array<int, string>> */
    private static function paperRules(): array
    {
        $paper = ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'];

        return ['photo_file' => ['nullable', 'image', 'max:2048']] + array_fill_keys([
            'birth_certificate_file', 'primary_certificate_file', 'gce_ol_certificate_file', 'transfer_certificate_file', 'medical_certificate_file',
        ], $paper);
    }

    /** Keeps the files sent with the form. @return array<string, string> column => path */
    private function storePapers(Request $request): array
    {
        $kept = [];
        foreach (array_keys(self::paperRules()) as $box) {
            if ($request->hasFile($box)) {
                $column = substr($box, 0, -5);
                $kept[$column] = $column === 'photo'
                    ? $request->file($box)->store('students/photos', 'public')
                    : $request->file($box)->store('students/documents', 'local');
            }
        }

        return $kept;
    }

    public function store(Request $request)
    {
        $formModel = $request->input('form_id') ? Form::find($request->input('form_id')) : null;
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
            'phone'             => ['nullable', 'string', 'max:20', new \App\Rules\PhoneNumber],
            'email'             => ['nullable', 'email', 'max:100'],
            'home_address'      => ['nullable', 'string', 'max:500'],
            'town'              => ['nullable', 'string', 'max:100'],
            'previous_school'   => ['nullable', 'string', 'max:200'],
            'previous_class'    => ['nullable', 'string', 'max:100'],
            // Tab 4: Family & Guardians
            'father_name'       => ['nullable', 'string', 'max:150'],
            'father_phone'      => ['nullable', 'string', 'max:20', new \App\Rules\PhoneNumber],
            'father_email'      => ['nullable', 'email', 'max:100'],
            'father_occupation' => ['nullable', 'string', 'max:100'],
            'father_address'    => ['nullable', 'string', 'max:300'],
            'mother_name'       => ['nullable', 'string', 'max:150'],
            'mother_phone'      => ['nullable', 'string', 'max:20', new \App\Rules\PhoneNumber],
            'mother_email'      => ['nullable', 'email', 'max:100'],
            'mother_occupation' => ['nullable', 'string', 'max:100'],
            'mother_address'    => ['nullable', 'string', 'max:300'],
            'guardian_name'     => ['nullable', 'string', 'max:150'],
            'guardian_relationship' => ['nullable', 'string', 'max:50'],
            'guardian_phone'    => ['nullable', 'string', 'max:20', new \App\Rules\PhoneNumber],
            'guardian_email'    => ['nullable', 'email', 'max:100'],
            'emergency_contact_name'         => ['required', 'string', 'max:150'],
            'emergency_contact_phone'        => ['required', 'string', 'max:20', new \App\Rules\PhoneNumber],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:50'],
            // Tab 5: Documents
        ] + self::healthRules() + self::paperRules(), [
            'stream_id.required' => __('Please select a stream for this form.'),
            'stream_id.exists' => __('That stream does not belong to the selected form.'),
            'class_section_id.exists' => __('That section does not belong to the selected form.'),
        ]);

        // Dates a school can believe, and a place in the class (round 4, H4).
        $keep = $request->except(['photo_file', 'birth_certificate_file', 'primary_certificate_file', 'gce_ol_certificate_file', 'transfer_certificate_file', 'medical_certificate_file']);
        if ($dateProblems = \App\Support\PupilDates::problems($validated['date_of_birth'], $validated['admission_date'], $formModel?->level, $formModel?->name, \App\Support\PupilDates::currentYearStart())) {
            return back()->withErrors(['date_of_birth' => $dateProblems])->withInput($keep);
        }
        $section = \App\Models\ClassSection::find($validated['class_section_id']);
        $year = AcademicSession::current();
        if (! $year) {
            return back()->withInput($keep)->with('error', __('No school year is open. Set one as current first, or the pupil would be in no class.'));
        }
        if ($section && $section->isFullFor($year->id)) {
            return back()->withErrors(['class_section_id' => __(':class is full: :max places this year. Choose another class, or raise its places under Classes.', ['class' => $section->name, 'max' => $section->max_students])])->withInput($keep);
        }

        // The same child registered twice: stop until the clerk opens the
        // record already there or says this is another child (round 4, H4).
        if (! $request->boolean('another_child')
            && ($already = \App\Support\PupilAlreadyRegistered::find($validated['first_name'], $validated['last_name'], $validated['date_of_birth']))) {
            return back()->withInput($request->except(['photo_file', 'birth_certificate_file', 'primary_certificate_file', 'gce_ol_certificate_file', 'transfer_certificate_file', 'medical_certificate_file']))
                ->with('pupil_exists', \App\Support\PupilAlreadyRegistered::describe($already));
        }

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

            // 3. Create student record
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
                'status'              => 'active',
                'admission_date'      => $validated['admission_date'],
            ] + \Illuminate\Support\Arr::only($validated, array_keys(self::healthRules())) + $this->storePapers($request));

            // 4. Create enrollment for current session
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

            // What the parent ticked on the paper form.
            if ($request->boolean('whatsapp_agreed') && \App\Models\WhatsAppConsent::numbers($guardian) !== []) {
                \App\Models\WhatsAppConsent::answer($guardian, true, 'form', by: $request->user()?->id);
            }

            return $student;
        }, attempts: 3);
        } catch (\App\Exceptions\GuardianMatchNeedsAnswer $question) {
            // Nothing was saved: ask, and keep what was typed.
            return back()->withInput($request->except(['photo_file', 'birth_certificate_file', 'primary_certificate_file', 'gce_ol_certificate_file', 'transfer_certificate_file', 'medical_certificate_file']))
                ->with('guardian_question', $question->question());
        }

        return redirect()->route('admin.students.show', $student)
            ->with('success', __('Pupil registered. Matricule: :id', ['id' => $student->student_id]));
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
            'nextEnrollment.classSection',
            'nextEnrollment.academicSession',
        ]);

        // In no class at all: offer to put them in one.
        $withoutPlace = ! $student->currentEnrollment && $student->isWithoutPlace();

        return view('admin.students.show', compact('student', 'withoutPlace'));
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
        // Their own class is always in the list: left out (a level the school
        // no longer runs, a class retired), the page saved them into the first one.
        $classSections = ClassSection::where(fn ($q) => $q->where('is_active', true)->whereHas('form', fn ($f) => $f->forCurrentLevel()))
            ->orWhere('id', $student->currentEnrollment?->class_section_id)->with('form.streams')->orderBy('name')->get();
        $streams = \App\Models\Stream::whereIn('id', $classSections->flatMap(fn ($c) => $c->streamChoices())->unique())->orderBy('name')->get();

        // The parent details below are the family's, shared by every child on it:
        // say so, so a correction meant for one child is not made to all (R6).
        $sharedWith = $student->guardian
            ? $student->guardian->students()->where('students.id', '!=', $student->id)->orderBy('first_name')->get()
            : collect();

        // Numbers on file that are not one dialable number: warned, not blocked (round 4, H4).
        $oddPhones = collect([
            __('Pupil phone') => $student->phone,
            __("Father's phone") => $student->guardian?->father_phone,
            __("Mother's phone") => $student->guardian?->mother_phone,
            __('Guardian phone') => $student->guardian?->guardian_phone,
            __('Emergency contact phone') => $student->guardian?->emergency_contact_phone,
        ])->filter(fn ($v) => filled($v) && ! \App\Rules\PhoneNumber::check($v));

        return view('admin.students.edit', compact('student', 'classSections', 'streams', 'currentSession', 'sharedWith', 'oddPhones'));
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
            'phone' => ['nullable', 'string', 'max:20', new \App\Rules\PhoneNumber($student->phone)],
            'email' => ['nullable', 'email', 'max:100'],
            'home_address' => ['nullable', 'string', 'max:500'],
            // Leaving is recorded on its own screen, with the date and the
            // reason: set from here, the pupil stayed in the class and on
            // the bill, and no certificate could be dated (round 4).
            'status' => ['required', \Illuminate\Validation\Rule::in($student->hasLeft() ? [$student->status] : ['active', 'suspended'])],
            // Guardian
            'father_name' => ['nullable', 'string', 'max:150'],
            'father_phone' => ['nullable', 'string', 'max:20', new \App\Rules\PhoneNumber($student->guardian?->father_phone)],
            'father_email' => ['nullable', 'email', 'max:100'],
            'father_occupation' => ['nullable', 'string', 'max:100'],
            'father_address' => ['nullable', 'string', 'max:300'],
            'mother_name' => ['nullable', 'string', 'max:150'],
            'mother_phone' => ['nullable', 'string', 'max:20', new \App\Rules\PhoneNumber($student->guardian?->mother_phone)],
            'mother_email' => ['nullable', 'email', 'max:100'],
            'mother_occupation' => ['nullable', 'string', 'max:100'],
            'mother_address' => ['nullable', 'string', 'max:300'],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'guardian_relationship' => ['nullable', 'string', 'max:50'],
            'guardian_phone' => ['nullable', 'string', 'max:20', new \App\Rules\PhoneNumber($student->guardian?->guardian_phone)],
            'guardian_email' => ['nullable', 'email', 'max:100'],
            'emergency_contact_name' => ['required', 'string', 'max:150'],
            'emergency_contact_phone' => ['required', 'string', 'max:20', new \App\Rules\PhoneNumber($student->guardian?->emergency_contact_phone)],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:50'],
            // Enrollment
            'class_section_id' => ['nullable', 'exists:class_sections,id'],
            'stream_id' => ['nullable', 'exists:streams,id'],
            'residence_type' => ['nullable', 'in:day,boarding,half_boarding'],
            // What was not at hand on the first day (round 4, P9).
            'blood_group' => ['nullable', 'string', 'max:5'],
            'region_of_origin' => ['nullable', 'string', 'max:100'],
            'town' => ['nullable', 'string', 'max:100'],
            'previous_school' => ['nullable', 'string', 'max:200'],
            'previous_class' => ['nullable', 'string', 'max:100'],
            'take_off' => ['nullable', 'array'],
            'take_off.*' => ['string', \Illuminate\Validation\Rule::in(array_map(fn ($box) => substr($box, 0, -5), array_keys(self::paperRules())))],
        ] + self::healthRules() + self::paperRules(), [
            'status.in' => $student->hasLeft()
                ? __('This pupil has left. Use "Bring back into a class" on their page.')
                : __('A pupil who leaves is recorded with "Record leaving" on their page, with the date and the reason.'),
        ]);

        // Once next year's place is made, a class or residence changed here
        // would not reach it: undo the decision first (round 4).
        $place = $student->currentEnrollment;
        if ($place && ($closed = $place->closedReason())
            && ((int) ($validated['class_section_id'] ?? 0 ?: $place->class_section_id) !== (int) $place->class_section_id
                || ($validated['residence_type'] ?? $place->residence_type) !== $place->residence_type)) {
            return back()->withInput()->withErrors(['class_section_id' => $closed]);
        }

        // Moved into a class with several streams, the pupil needs one of
        // them: their subjects and fees follow from it.
        $streamId = $place?->stream_id;
        if ($place && ($class = \App\Models\ClassSection::with('form.streams')->find($validated['class_section_id'] ?? $place->class_section_id))) {
            $chosen = (int) ($validated['stream_id'] ?? 0) ?: null;
            $fits = $class->streamFor($chosen, $place->stream_id);
            if ((int) $class->id !== (int) $place->class_section_id) {
                if ($fits === false) {
                    return back()->withInput()->withErrors(['stream_id' => __('Please select a stream for this form.')]);
                }
                $streamId = $fits;
            } elseif ($chosen && $chosen === $fits) {
                $streamId = $fits;
            }
            if ($streamId !== $place->stream_id && ($closed = $place->closedReason())) {
                return back()->withInput()->withErrors(['class_section_id' => $closed]);
            }
        }

        // Moving into a full class is refused; a pupil staying in an overfull
        // class can still be saved (round 4, H4).
        $currentClassId = $student->currentEnrollment?->class_section_id;
        if (! empty($validated['class_section_id']) && (int) $validated['class_section_id'] !== (int) $currentClassId
            && ($target = \App\Models\ClassSection::find($validated['class_section_id']))
            && ($year = AcademicSession::current()) && $target->isFullFor($year->id)) {
            return back()->withInput()->withErrors(['class_section_id' => __(':class is full: :max places this year. Choose another class, or raise its places under Classes.', ['class' => $target->name, 'max' => $target->max_students])]);
        }

        // A corrected birth date must still fit the pupil's class (round 4, H4).
        $placed = \App\Models\ClassSection::with('form')->find($validated['class_section_id'] ?? $student->currentEnrollment?->class_section_id);
        if ($student->date_of_birth?->toDateString() !== \Illuminate\Support\Carbon::parse($validated['date_of_birth'])->toDateString()
            && ($dateProblems = \App\Support\PupilDates::problems($validated['date_of_birth'], $student->admission_date, $placed?->form?->level, $placed?->form?->name, \App\Support\PupilDates::currentYearStart()))) {
            return back()->withErrors(['date_of_birth' => $dateProblems])->withInput();
        }

        // A paper put on the wrong pupil. A file chosen for the same box takes its place.
        $off = array_diff($validated['take_off'] ?? [], array_map(fn ($box) => substr($box, 0, -5), array_keys($request->allFiles())));
        $files = array_filter($student->only($off));

        $familyChanged = false;
        DB::transaction(function () use ($validated, $student, $request, $off, $streamId, &$familyChanged) {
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
            ]
                // Boxes the page did not have are left as they are on file.
                + \Illuminate\Support\Arr::only($validated, ['blood_group', 'region_of_origin', 'town', 'previous_school', 'previous_class', ...array_keys(self::healthRules())])
                + array_fill_keys($off, null) + $this->storePapers($request));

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
                $familyChanged = $student->guardian->wasChanged();
            }

            // Update enrollment if class changed
            if ($validated['class_section_id'] ?? null) {
                $enrollment = $student->currentEnrollment;
                if ($enrollment) {
                    $leaves = (int) $enrollment->class_section_id;
                    $moved = $leaves !== (int) $validated['class_section_id'];
                    $enrollment->update([
                        'class_section_id' => $validated['class_section_id'],
                        'stream_id' => $streamId,
                        'residence_type' => $validated['residence_type'] ?? $enrollment->residence_type,
                    ]);
                    // Their subjects follow, and a bill that no longer fits
                    // is put up for review: StudentEnrollmentObserver.
                    if ($moved) {
                        foreach ([$leaves, (int) $enrollment->class_section_id] as $class) {
                            \App\Support\ResultsOutOfDate::rosterChanged($class, $enrollment->academic_session_id, $enrollment->term_id,
                                __(':name changed class', ['name' => $student->full_name]));
                        }
                    }
                }
            }
        });

        foreach ($files as $paper => $path) {
            // An application the pupil came from shows the same file.
            $needed = Student::withoutGlobalScopes()->where($paper, $path)->exists()
                || \App\Models\AdmissionApplication::withoutGlobalScopes()->where($paper, $path)->exists();
            $needed || \Illuminate\Support\Facades\Storage::disk($paper === 'photo' ? 'public' : 'local')->delete($path);
        }

        $done = __('Pupil updated.');
        // One family record for all its children: say whose it also is.
        if ($familyChanged && ($others = $student->guardian->students()->where('students.id', '!=', $student->id)->orderBy('first_name')->get())->isNotEmpty()) {
            $done .= ' '.__('The family details changed for :names too.', ['names' => $others->map(fn ($c) => $c->full_name)->implode(', ')]);
        }
        $place = $student->currentEnrollment;
        foreach (['dropped' => __('No longer takes: :subjects.'), 'added' => __('Now also takes: :subjects.')] as $what => $line) {
            if ($names = $place?->subjectsChanged[$what] ?? []) {
                $done .= ' '.str_replace(':subjects', implode(', ', $names), $line);
            }
        }

        // The change of class or residence leaves a question about the bill:
        // answered now by whoever may, waiting on the fee screens otherwise.
        if ($place?->bill_review && $place->wasChanged(['class_section_id', 'stream_id', 'residence_type'])) {
            if ($request->user()->hasPermission('assignment-history.edit')) {
                return redirect()->route('admin.bill-review.edit', $place)->with('success', $done);
            }

            return redirect()->route('admin.students.show', $student)->with('success', $done)
                ->with('warning', __('The bill is still the one of the old class or residence. It now waits for whoever keeps the fees, who decides what changes on it.'));
        }

        return redirect()->route('admin.students.show', $student)->with('success', $done);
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
