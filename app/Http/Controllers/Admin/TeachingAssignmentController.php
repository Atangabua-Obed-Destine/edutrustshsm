<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\TeacherSubjectAssignment;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\TeachingScope;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

/**
 * Who teaches what, this year: one screen, every class down the page, the
 * class teacher and a teacher per subject.
 *
 * It is what decides what a teacher sees when they log in. A teacher with
 * no class and no subject here sees nothing to mark, so the page also says
 * which classes still have subjects nobody teaches.
 */
class TeachingAssignmentController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'class-section';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('class-section.view', ['index']),
            static::can('class-section.edit', ['update', 'fillFromTimetable']),
        ];
    }

    public function index(Request $request, TeachingScope $scope)
    {
        $session = AcademicSession::current();

        $sections = ClassSection::with(['form', 'classTeacher'])
            ->where('is_active', true)
            ->whereHas('form', fn ($q) => $q->forCurrentLevel()->where('is_active', true))
            ->get()
            ->sortBy(fn ($s) => [$s->form->display_order, $s->name])
            ->values();

        // A Sixth Form class that is one stream lists only that stream's subjects.
        $subjectsBySection = $sections->mapWithKeys(fn ($s) => [$s->id => $s->curriculum()]);

        $assigned = $session
            ? TeacherSubjectAssignment::where('academic_session_id', $session->id)->get()
                ->groupBy('class_section_id')->map(fn ($rows) => $rows->pluck('user_id', 'subject_id'))
            : collect();

        $teachers = User::where('is_active', true)->holdingRole('teacher', 'admin', 'super_admin')
            ->orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'role']);

        $gaps = $scope->withGaps($sections, $session)->count();

        // What the class schedule says, so the two can be compared on the page.
        $timetable = $this->timetableTeachers($session);
        $canFill = $sections->contains(fn ($s) => $subjectsBySection[$s->id]->contains(
            fn ($subject) => ! $assigned->get($s->id, collect())->get($subject->id) && $this->fillable($s, $subject->id, $timetable)
        ));

        return view('admin.teaching-assignments.index', [
            'session' => $session,
            'sections' => $sections,
            'subjectsBySection' => $subjectsBySection,
            'assigned' => $assigned,
            'teachers' => $teachers,
            'gaps' => $gaps,
            'timetable' => $timetable,
            'canFill' => $canFill,
            'open' => $request->integer('section') ?: null,
        ]);
    }

    /**
     * Fills the empty boxes from the class schedule: for each subject nobody
     * is named for yet, the teacher who has most of its periods. A box that
     * already names someone is left as it is.
     */
    public function fillFromTimetable(TeachingScope $scope)
    {
        $session = AcademicSession::current();
        abort_unless($session, 422, __('No current academic year is set.'));

        $timetable = $this->timetableTeachers($session);
        $filled = 0;

        $sections = ClassSection::with('form')->where('is_active', true)
            ->whereHas('form', fn ($q) => $q->forCurrentLevel()->where('is_active', true))
            ->whereIn('id', array_keys($timetable))->get();

        DB::transaction(function () use ($sections, $session, $timetable, &$filled) {
            foreach ($sections as $section) {
                $taken = TeacherSubjectAssignment::where('academic_session_id', $session->id)
                    ->where('class_section_id', $section->id)->pluck('subject_id')->map(fn ($v) => (int) $v)->flip();

                foreach ($section->curriculum() as $subject) {
                    if ($taken->has((int) $subject->id) || ! ($userId = $this->fillable($section, (int) $subject->id, $timetable))) {
                        continue;
                    }
                    TeacherSubjectAssignment::create([
                        'academic_session_id' => $session->id, 'class_section_id' => $section->id,
                        'subject_id' => (int) $subject->id, 'user_id' => $userId, 'branch_id' => $section->branch_id,
                    ]);
                    $filled++;
                }
            }
        });

        $scope->forget();

        return redirect()->route('admin.teaching-assignments.index')->with(
            $filled ? 'success' : 'warning',
            $filled
                ? trans_choice('{1} :count subject filled in from the class schedule.|[2,*] :count subjects filled in from the class schedule.', $filled, ['count' => $filled])
                : __('The class schedule has no teacher for any subject that is still empty here.')
        );
    }

    /**
     * class section id => subject id => [teacher id => periods a week], most periods first.
     *
     * @return array<int, array<int, array<int, int>>>
     */
    private function timetableTeachers(?AcademicSession $session): array
    {
        if (! $session) {
            return [];
        }

        $out = [];
        foreach (TimetableEntry::where('academic_session_id', $session->id)
            ->selectRaw('class_section_id, subject_id, teacher_id, COUNT(*) as periods')
            ->groupBy('class_section_id', 'subject_id', 'teacher_id')->get() as $row) {
            $out[(int) $row->class_section_id][(int) $row->subject_id][(int) $row->teacher_id] = (int) $row->periods;
        }
        foreach ($out as &$subjects) {
            foreach ($subjects as &$teachers) {
                arsort($teachers);
            }
        }

        return $out;
    }

    /**
     * The teacher to copy into an empty box, or null. In a primary class an
     * empty box already means the class teacher, so the class teacher is
     * never copied in there.
     */
    private function fillable(ClassSection $section, int $subjectId, array $timetable): ?int
    {
        $userId = array_key_first($timetable[$section->id][$subjectId] ?? []);

        if (! $userId || ($section->form->school_level === 'nursery_primary' && $userId === (int) $section->class_teacher_id)) {
            return null;
        }

        return $userId;
    }

    public function update(Request $request, ClassSection $classSection, TeachingScope $scope)
    {
        $session = AcademicSession::current();
        abort_unless($session, 422, __('No current academic year is set.'));

        $data = $request->validate([
            'class_teacher_id' => ['nullable', 'exists:users,id'],
            'subjects' => ['nullable', 'array'],
            'subjects.*' => ['nullable', 'exists:users,id'],
        ]);

        $formSubjects = $classSection->curriculum()->pluck('id')->map(fn ($v) => (int) $v)->flip();

        DB::transaction(function () use ($classSection, $session, $data, $formSubjects) {
            $classSection->update(['class_teacher_id' => $data['class_teacher_id'] ?? null]);

            foreach ((array) ($data['subjects'] ?? []) as $subjectId => $userId) {
                if (! $formSubjects->has((int) $subjectId)) {
                    continue;
                }

                $match = ['academic_session_id' => $session->id, 'class_section_id' => $classSection->id, 'subject_id' => (int) $subjectId];

                if ($userId) {
                    TeacherSubjectAssignment::updateOrCreate($match, ['user_id' => (int) $userId, 'branch_id' => $classSection->branch_id]);
                } else {
                    TeacherSubjectAssignment::where($match)->delete();
                }
            }
        });

        $scope->forget();

        return redirect()->route('admin.teaching-assignments.index', ['section' => $classSection->id])
            ->with('success', __(':class saved.', ['class' => $classSection->name]));
    }
}
