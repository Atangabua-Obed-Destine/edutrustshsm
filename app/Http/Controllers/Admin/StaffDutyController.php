<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\StaffDuty;
use App\Models\Subject;
use App\Models\User;
use App\Services\MarkDuties;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Staff Duties: who types the marks of classes they do not teach, as on
 * paxhitestbed. The office collects the paper mark sheets from the teachers
 * and types them in. See App\Services\MarkDuties.
 */
class StaffDutyController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'class-section';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('class-section.view', ['index']),
            static::can('class-section.edit', ['store', 'destroy']),
        ];
    }

    public function index()
    {
        $forms = Form::active()->forCurrentLevel()->where('level', '!=', 'nursery')->ordered()
            ->with(['classSections' => fn ($q) => $q->where('is_active', true)->orderBy('name')])->get();

        return view('admin.staff-duties.index', [
            'duties' => StaffDuty::with(['user', 'form', 'classSection', 'subject', 'user'])->where('duty', StaffDuty::MARKS)->get()
                ->sortBy(fn ($d) => [$d->user?->full_name, $d->form_id ?? $d->classSection?->form_id, $d->class_section_id ?? 0])->groupBy('user_id'),
            'staff' => User::where('is_active', true)->orderBy('first_name')->orderBy('last_name')->get()->reject(fn (User $u) => $u->role === 'super_admin' || $u->isAdmin())->values(),
            'forms' => $forms,
            'subjects' => Subject::where('is_active', true)->whereHas('forms', fn ($q) => $q->whereIn('forms.id', $forms->pluck('id')))->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['required', Rule::exists('users', 'id')->where('is_active', true)],
            'forms' => ['nullable', 'array'],
            'forms.*' => ['integer', 'exists:forms,id'],
            'sections' => ['nullable', 'array'],
            'sections.*' => ['integer', 'exists:class_sections,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'teacher_keeps_entry' => ['nullable', 'boolean'],
        ], [], ['user_id' => __('Member of staff')]);

        // A whole class level takes in its classes: a class ticked under a level ticked is not asked twice.
        $forms = array_values(array_unique(array_map('intval', $data['forms'] ?? [])));
        $sections = ClassSection::whereIn('id', $data['sections'] ?? [])->whereNotIn('form_id', $forms ?: [0])->pluck('id')->all();
        if ($forms === [] && $sections === []) {
            return back()->withInput()->with('error', __('Tick the classes this person types the marks of.'));
        }
        $keeps = $request->boolean('teacher_keeps_entry');
        $scopes = array_merge(array_map(fn ($f) => ['form_id' => $f, 'class_section_id' => null], $forms),
            array_map(fn ($s) => ['form_id' => null, 'class_section_id' => (int) $s], $sections));

        DB::transaction(function () use ($data, $scopes, $keeps) {
            foreach ($scopes as $where) {
                StaffDuty::updateOrCreate(
                    ['user_id' => $data['user_id'], 'duty' => StaffDuty::MARKS, 'subject_id' => $data['subject_id'] ?? null] + $where,
                    ['teacher_keeps_entry' => $keeps, 'created_by' => auth()->id()]
                );
            }
        });
        app(MarkDuties::class)->forget();

        return redirect()->route('admin.staff-duties.index')->with('success', __('Duty given. :name now sees these mark sheets on Marks Entry.', ['name' => User::find($data['user_id'])->full_name]));
    }

    public function destroy(StaffDuty $staffDuty)
    {
        $staffDuty->delete();
        app(MarkDuties::class)->forget();

        return redirect()->route('admin.staff-duties.index')->with('success', __('Duty removed.'));
    }
}
