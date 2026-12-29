<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Room;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class ClassSectionController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'class-section';

    public function index()
    {
        $classSections = ClassSection::with(['form', 'stream', 'classTeacher', 'room'])
            ->whereHas('form', fn($q) => $q->forCurrentLevel())
            ->orderBy('form_id')
            ->orderBy('section')
            ->get();

        return view('admin.class-sections.index', compact('classSections'));
    }

    public function create()
    {
        $forms = Form::forCurrentLevel()->ordered()->get();
        $teachers = User::holdingRole('teacher')->where('is_active', true)->orderBy('first_name')->get();
        $rooms = Room::where('is_active', true)->orderBy('name')->get();
        $streams = \App\Models\Stream::where('is_active', true)->whereHas('forms', fn ($q) => $q->forCurrentLevel())->with('forms')->orderBy('name')->get();

        return view('admin.class-sections.create', compact('forms', 'teachers', 'rooms', 'streams'));
    }

    /** "Form 1 A already exists", rather than "The section has already been taken". */
    private function sectionExists(Request $request): string
    {
        $form = \App\Models\Form::find((int) $request->input('form_id'))?->name ?? '';

        return __(':form :section already exists.', ['form' => $form, 'section' => strtoupper((string) $request->input('section'))]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'form_id' => ['required', 'exists:forms,id'],
            // One section letter per form (cs_form_section_unique): a second
            // "Form 1 A" used to end on the server-error page (paxhitestbed round 4, H2).
            'section' => ['required', 'string', 'max:5', \Illuminate\Validation\Rule::unique('class_sections', 'section')->where('form_id', (int) $request->input('form_id'))],
            'name' => ['required', 'string', 'max:100'],
            'class_teacher_id' => ['nullable', 'exists:users,id'],
            'room_id' => ['nullable', 'exists:rooms,id'],
            'max_students' => ['required', 'integer', 'min:1', 'max:200'],
            // A stream the class's form actually has.
            'stream_id' => ['nullable', \Illuminate\Validation\Rule::exists('form_stream', 'stream_id')->where('form_id', (int) $request->input('form_id'))],
        ], ['section.unique' => $this->sectionExists($request), 'stream_id.exists' => __('This class does not have that stream. Choose one of its own streams, or Any stream.')]);
        $validated['stream_id'] = $validated['stream_id'] ?? null;

        ClassSection::create($validated);

        return redirect()->route('admin.class-sections.index')
            ->with('success', __('Class section created successfully.'));
    }

    public function edit(ClassSection $classSection)
    {
        $forms = Form::forCurrentLevel()->ordered()->get();
        $teachers = User::holdingRole('teacher')->where('is_active', true)->orderBy('first_name')->get();
        $rooms = Room::where('is_active', true)->orderBy('name')->get();
        $streams = \App\Models\Stream::where('is_active', true)->whereHas('forms', fn ($q) => $q->forCurrentLevel())->with('forms')->orderBy('name')->get();

        return view('admin.class-sections.edit', compact('classSection', 'forms', 'teachers', 'rooms', 'streams'));
    }

    public function update(Request $request, ClassSection $classSection)
    {
        $validated = $request->validate([
            'form_id' => ['required', 'exists:forms,id'],
            'section' => ['required', 'string', 'max:5', \Illuminate\Validation\Rule::unique('class_sections', 'section')->where('form_id', (int) $request->input('form_id'))->ignore($classSection->id)],
            'name' => ['required', 'string', 'max:100'],
            'class_teacher_id' => ['nullable', 'exists:users,id'],
            'room_id' => ['nullable', 'exists:rooms,id'],
            'max_students' => ['required', 'integer', 'min:1', 'max:200'],
            // A stream the class's form actually has.
            'stream_id' => ['nullable', \Illuminate\Validation\Rule::exists('form_stream', 'stream_id')->where('form_id', (int) $request->input('form_id'))],
        ], ['section.unique' => $this->sectionExists($request), 'stream_id.exists' => __('This class does not have that stream. Choose one of its own streams, or Any stream.')]);
        $validated['stream_id'] = $validated['stream_id'] ?? null;

        // Every subject, coefficient, sequence and fee of a class comes from
        // its form: last year's results would be read as another form's
        // (round 4, A4).
        if ((int) $validated['form_id'] !== (int) $classSection->form_id && $classSection->studentEnrollments()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['form_id' => __(':class has had pupils, so it stays in :form: their marks, fees and report cards belong to it. Create a new class section instead.', [
                'class' => $classSection->name, 'form' => $classSection->form?->name ?? '?',
            ])]);
        }

        $classSection->update($validated);

        return redirect()->route('admin.class-sections.index')
            ->with('success', __('Class section updated successfully.'));
    }

    public function destroy(ClassSection $classSection)
    {
        // Deleting a section cascades through its enrolments into fees,
        // receipts, marks and attendance. A class that ever held a pupil is
        // deactivated, never deleted.
        if ($classSection->studentEnrollments()->exists()) {
            return back()->with('error', __('This section has had pupils enrolled, so it cannot be deleted: their fees, receipts and marks hang off it. Deactivate it instead.'));
        }

        if (\App\Models\StaffHourlyAttendance::where('class_section_id', $classSection->id)->exists()) {
            return back()->with('error', __('Lessons given in this class are in the register of staff paid by the hour, so it cannot be deleted. Deactivate it instead.'));
        }

        $classSection->delete();

        return redirect()->route('admin.class-sections.index')
            ->with('success', __('Class section deleted successfully.'));
    }
}
