<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\ClassSection;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Services\StudentExitService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * Pupils leaving, and the roll of those who have left.
 *
 * Recording an exit is gated separately from editing a pupil: it takes them
 * off every class list in the school, which is not the same act as correcting
 * a spelling.
 */
class StudentExitController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'student-exit';

    public function __construct(private StudentExitService $exits) {}

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('student-exit.readmit', ['returning', 'readmit']),
            // Reading the certificate is reading the record.
            static::can('student-exit.view', ['certificate']),
        ];
    }

    /** The archive: everyone who has left. */
    public function index(Request $request)
    {
        $query = Student::with(['guardian', 'enrollments.classSection.form'])
            ->whereIn('status', [
                StudentExitService::GRADUATED,
                StudentExitService::WITHDRAWN,
                StudentExitService::EXPELLED,
            ]);

        if ($search = $request->input('search')) {
            \App\Support\Search::apply($query, $search, ['student_id', 'first_name', 'last_name', 'other_names', 'guardian.guardian_phone']);
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($year = $request->input('year')) {
            $query->whereYear('withdrawal_date', $year);
        }

        $list = $this->archiveList($request)->filters([
            __('Search') => $search ?: null,
            __('How they left') => $status ? __(ucfirst((string) $status)) : null,
            __('Year') => $year ?: null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        return view('admin.students.archive', [
            'students' => $list->paginate($query),
            'list' => $list,
            // Grouped in PHP rather than with YEAR(), which is MySQL's and
            // would fail on any other engine.
            'years' => Student::whereNotNull('withdrawal_date')
                ->pluck('withdrawal_date')
                ->map(fn ($date) => (int) $date->format('Y'))
                ->unique()->sortDesc()->values(),
            'filters' => $request->only(['search', 'status', 'year']),
        ]);
    }

    /** The former pupils list's columns: what sorts, and what an export writes. */
    private function archiveList(Request $request): \App\Support\Listing
    {
        // The class of the last enrolment, as a value the list can sort on.
        $lastClass = fn () => \App\Models\StudentEnrollment::query()
            ->join('class_sections', 'class_sections.id', '=', 'student_enrollments.class_section_id')
            ->whereColumn('student_enrollments.student_id', 'students.id')
            ->orderByDesc('student_enrollments.enrollment_date')
            ->select('class_sections.name')
            ->limit(1);

        $last = fn (Student $s) => $s->enrollments->sortByDesc('enrollment_date')->first();

        return new \App\Support\Listing($request, 'former-pupils', __('Former Pupils'), [
            'student_id' => ['label' => __('Student ID'), 'sort' => 'students.student_id', 'value' => fn ($s) => $s->student_id],
            'name' => ['label' => __('Pupil'), 'sort' => ['students.last_name', 'students.first_name'],
                'value' => fn ($s) => trim($s->first_name.' '.$s->last_name)],
            'class' => ['label' => __('Last class'), 'sort' => fn ($q, $dir) => $q->orderBy($lastClass(), $dir)->orderBy('students.last_name'),
                'value' => fn ($s) => $last($s)?->classSection?->name],
            'status' => ['label' => __('How they left'), 'sort' => 'students.status',
                'value' => fn ($s) => $s->status === 'withdrawn' && $s->destination_school ? __('Transferred') : __(ucfirst((string) $s->status))],
            'destination' => ['label' => __('Destination school'), 'value' => fn ($s) => $s->destination_school],
            'last_day' => ['label' => __('Last day'),
                'sort' => fn ($q, $dir) => $q->orderBy('students.withdrawal_date', $dir)->orderBy('students.last_name'),
                'value' => fn ($s) => $s->withdrawal_date ? \Illuminate\Support\Carbon::parse($s->withdrawal_date) : null],
            'note' => ['label' => __('Note'), 'value' => fn ($s) => $s->withdrawal_reason],
        ], default: 'last_day', defaultDir: 'desc');
    }

    /** The form for recording that one pupil has left. */
    public function create(Student $student)
    {
        abort_if($this->exits->hasLeft($student), 404);

        $student->load('currentEnrollment.classSection.form');

        return view('admin.students.exit', [
            'student' => $student,
            // Null when they are in no class: nothing to say about it then.
            'lastClass' => $student->currentEnrollment?->classSection?->form?->isFinalOfLevel(),
            'types' => StudentExitService::types(),
            'balance' => $this->exits->outstandingBalance($student),
            'ahead' => $this->exits->billedAhead($student),
        ]);
    }

    public function store(Request $request, Student $student)
    {
        abort_if($this->exits->hasLeft($student), 404);

        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(StudentExitService::types()))],
            'left_on' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['nullable', 'string', 'max:500'],
            'destination_school' => ['nullable', 'required_if:type,transferred', 'string', 'max:200'],
        ], [
            'destination_school.required_if' => __('Name the school the pupil is transferring to.'),
            'left_on.before_or_equal' => __('A pupil cannot have left on a future date.'),
        ]);

        $this->exits->record(
            $student,
            $validated['type'],
            $validated['left_on'],
            $validated['reason'] ?? null,
            $validated['destination_school'] ?? null
        );

        $name = $student->first_name.' '.$student->last_name;
        $owes = $this->exits->outstandingBalance($student);
        $done = [__(':name has been taken off the class lists.', ['name' => $name])];
        if ($this->exits->nextYear['done']) {
            $done[] = __('Taken off the bill: :fees.', ['fees' => implode('; ', $this->exits->nextYear['done'])]);
        }
        if ($owes > 0) {
            $done[] = __('They still owe :amount and stay on the list of who owes.', ['amount' => format_amount($owes).' FCFA']);
        }
        $back = redirect()->route('admin.students.show', $student)->with('success', implode(' ', $done));

        return $this->exits->nextYear['left'] === [] ? $back
            : $back->with('warning', __('Still on the bill for a year they will not start: :fees', ['fees' => implode(' ', $this->exits->nextYear['left'])]));
    }

    /**
     * Which class a pupil comes back into: asked, never guessed. Also for a
     * pupil of the school who is in no class.
     */
    public function returning(Student $student)
    {
        abort_unless($this->exits->hasLeft($student) || $student->isWithoutPlace(), 404);

        return view('admin.students.return', [
            'student' => $student,
            'place' => $this->exits->placeToReturnTo($student),
            'left' => $this->exits->hasLeft($student),
            'classes' => $classes = $this->classes(),
            // The classes whose pupils each have a stream of their own.
            'streams' => $classes->filter(fn (ClassSection $c) => ! $c->stream_id && $c->form->has_streams)
                ->mapWithKeys(fn (ClassSection $c) => [$c->id => $c->form->streams->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values()]),
        ]);
    }

    public function readmit(Request $request, Student $student)
    {
        $left = $this->exits->hasLeft($student);
        abort_unless($left || $student->isWithoutPlace(), 404);

        $classes = $this->classes();
        $class = $classes->firstWhere('id', (int) $request->input('class_section_id'));
        $needsStream = $class && ! $class->stream_id && $class->form->has_streams && $class->form->streams->isNotEmpty();
        $data = $request->validate([
            'class_section_id' => ['required', Rule::in($classes->pluck('id'))],
            'residence_type' => ['required', 'in:day,boarding,half_boarding'],
            'stream_id' => $needsStream ? ['required', Rule::in($class->form->streams->pluck('id'))] : ['nullable'],
        ], [
            'class_section_id.*' => __('Choose the class the pupil is in from now on.'),
            'stream_id.*' => __('Choose the stream: it decides their subjects and fees.'),
        ]);

        $year = $this->exits->placeToReturnTo($student)['year'];
        if ($year && $class->isFullFor($year->id)) {
            return back()->withInput()->withErrors(['class_section_id' => __(':class is full: :max places this year. Choose another class, or raise its places under Classes.', ['class' => $class->name, 'max' => $class->max_students])]);
        }

        try {
            $place = $this->exits->readmit($student, $class, $data['residence_type'], $needsStream ? (int) $data['stream_id'] : null);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        $owes = (float) $place->fees()->sum('balance');
        $done = __(':name is in :class for :year, :term.', ['name' => $student->first_name.' '.$student->last_name,
            'class' => $place->classSection->name, 'year' => $place->academicSession->name, 'term' => $place->term->name])
            .' '.__('Owing for that year: :amount.', ['amount' => format_amount($owes).' FCFA']);
        if ($place->bill_review && $request->user()->hasPermission('assignment-history.edit')) {
            return redirect()->route('admin.bill-review.edit', $place)->with('success', $done);
        }

        return redirect()->route('admin.students.show', $student)->with('success', $done);
    }

    private function classes()
    {
        return ClassSection::where('is_active', true)->with('form.streams')
            ->whereHas('form', fn ($q) => $q->whereIn('school_level', \App\Support\LevelContext::options()))
            ->get()->sortBy(fn (ClassSection $c) => [$c->form->display_order, $c->name])->values();
    }

    /** The certificate a pupil leaves with. */
    public function certificate(Student $student)
    {
        abort_unless($this->exits->hasLeft($student), 404);

        $student->load(['guardian', 'enrollments.academicSession', 'enrollments.classSection.form']);
        $last = $student->enrollments
            ->sortByDesc(fn ($e) => $e->academicSession?->start_date ?? $e->enrollment_date)
            ->first();

        // Every copy printed goes in the register with its own serial.
        $issued = \App\Models\IssuedDocument::issue(\App\Models\IssuedDocument::LEAVING_CERTIFICATE, $student, [
            __('Pupil') => $student->first_name.' '.$student->last_name,
            __('Matricule') => $student->student_id,
            __('Date of birth') => $student->date_of_birth?->format('d/m/Y'),
            __('Last class') => $last?->classSection?->name,
            __('Academic Year') => $last?->academicSession?->name,
            __('Date left') => $student->withdrawal_date?->format('d/m/Y'),
        ]);

        return Pdf::loadView('admin.students.leaving-certificate', [
            'student' => $student,
            'school' => SchoolSetting::current(),
            'last' => $last,
            'issued' => $issued,
        ])->setPaper('a4')->download('leaving-certificate-'.str($student->student_id)->slug().'.pdf');
    }
}
