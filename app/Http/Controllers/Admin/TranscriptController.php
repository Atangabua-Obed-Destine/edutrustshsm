<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\IssuedDocument;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\TranscriptKind;
use App\Services\Academic\Transcript;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Validation\Rule;

/**
 * Transcripts: the school says which it gives out (an O Level one over Form 1
 * to 5, a relevé de notes over 6e to 3e, a TVEE or CAP one…), and prints them
 * for one pupil or a whole class (App\Services\Academic\Transcript).
 *
 * Setting them up is the school settings' business; printing one shows every
 * mark of every year, so it needs the right to see report cards.
 */
class TranscriptController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'school-settings';

    public function __construct(private Transcript $transcripts) {}

    protected static function extraMiddleware(): array
    {
        return [
            static::can('school-settings.edit', ['store', 'update', 'destroy']),
            static::can('report-card.view', ['student', 'classPrint', 'print']),
        ];
    }

    public function index()
    {
        return view('admin.transcripts.index', [
            'kinds' => TranscriptKind::orderBy('name')->get(),
            'forms' => Form::where('is_active', true)->where('level', '!=', 'nursery')->orderBy('display_order')->get(),
            'exams' => TranscriptKind::EXAMS,
        ]);
    }

    public function store(Request $request)
    {
        TranscriptKind::create($this->validated($request));

        return back()->with('success', __('The transcript is set up. Print it from a student\'s page or for a whole class below.'));
    }

    public function update(Request $request, TranscriptKind $transcript)
    {
        $transcript->update($this->validated($request));

        return back()->with('success', __('The transcript is saved.'));
    }

    public function destroy(TranscriptKind $transcript)
    {
        // The register keeps what each printed copy said; only the setting goes.
        $transcript->delete();

        return back()->with('success', __('The transcript is removed. Copies already printed stay in the register.'));
    }

    /** One pupil's transcript. */
    public function student(Student $student, TranscriptKind $transcript)
    {
        return $this->pdf([$student], $transcript, $student->student_id);
    }

    /** The screen to print for a class, with its years and classes. */
    public function print(Request $request)
    {
        $kinds = TranscriptKind::where('is_active', true)->orderBy('name')->get();

        return view('admin.transcripts.print', [
            'kinds' => $kinds,
            'sessions' => AcademicSession::orderByDesc('start_date')->get(),
            'current' => AcademicSession::current(),
            'sections' => ClassSection::with('form')->get()
                ->filter(fn (ClassSection $s) => $kinds->contains(fn (TranscriptKind $k) => $k->covers($s->form_id)))
                ->sortBy(fn (ClassSection $s) => [$s->form?->display_order, $s->name])
                ->values(),
        ]);
    }

    /** Every pupil of a class in a year, one transcript each, in one file. */
    public function classPrint(Request $request)
    {
        $data = $request->validate([
            'transcript_kind_id' => ['required', 'integer', Rule::exists('transcript_kinds', 'id')],
            'class_section_id' => ['required', 'integer', Rule::exists('class_sections', 'id')],
            'academic_session_id' => ['required', 'integer', Rule::exists('academic_sessions', 'id')],
        ]);

        $kind = TranscriptKind::findOrFail($data['transcript_kind_id']);
        $section = ClassSection::findOrFail($data['class_section_id']);
        $students = $this->transcripts->classList($section->id, (int) $data['academic_session_id']);

        if ($students->isEmpty()) {
            return back()->with('warning', __(':class has nobody on its list in that year.', ['class' => $section->name]));
        }

        return $this->pdf($students->all(), $kind, $section->name);
    }

    /** @param list<Student> $students */
    private function pdf(array $students, TranscriptKind $kind, string $name)
    {
        // Printed in the transcript's own language, whatever the screen is in.
        $was = app()->getLocale();
        app()->setLocale($kind->language);

        try {
            $pages = collect($students)->map(function (Student $student) use ($kind) {
                $page = $this->transcripts->for($student, $kind);
                $page['issued'] = IssuedDocument::issue(IssuedDocument::TRANSCRIPT, $student, [
                    __('Document') => $kind->name,
                    __('Student') => $student->full_name,
                    __('Matricule') => $student->student_id,
                    __('Date of birth') => $student->date_of_birth?->format('d/m/Y'),
                    __('Years') => collect($page['years'])->map(fn ($y) => trim($y['form'].' '.$y['session']))->implode(', '),
                ]);

                return $page;
            });

            $wide = $pages->max(fn ($p) => count($p['years'])) > 4;
            $file = $this->slug($kind->name.'-'.$name);

            return Pdf::loadView('admin.documents.transcript', [
                'pages' => $pages,
                'kind' => $kind,
                'school' => SchoolSetting::current(),
            ])->setPaper('a4', $wide ? 'landscape' : 'portrait')->stream($file.'.pdf');
        } finally {
            app()->setLocale($was);
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'exam_name' => ['nullable', 'string', 'max:120'],
            'series_label' => ['nullable', 'string', 'max:40'],
            'language' => ['required', Rule::in(TranscriptKind::LANGUAGES)],
            'form_ids' => ['required', 'array', 'min:1'],
            'form_ids.*' => ['integer', Rule::exists('forms', 'id')],
            'footer_note' => ['nullable', 'string', 'max:1000'],
        ], [
            'form_ids.required' => __('Tick the classes this transcript covers.'),
        ]);

        $data['form_ids'] = array_values(array_unique(array_map('intval', $data['form_ids'])));
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }

    private function slug(string $value): string
    {
        return trim(preg_replace('/-+/', '-', preg_replace('/[^A-Za-z0-9]+/', '-', $value)), '-') ?: 'transcript';
    }
}
