<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\PerformanceFollowUp;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Term;
use App\Models\User;
use App\Services\Academic\FollowUps;
use App\Services\Academic\Performance;
use App\Services\Academic\PerformanceFindings;
use App\Services\TeachingScope;
use App\Support\Refusal;
use App\Support\SchoolCsv;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * How the marks of a term or a sequence come out, what needs looking at, and
 * what the school does about it (paxhitestbed's Performance page).
 */
class PerformanceController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'academic-analytics';

    /** @return array<int, \Illuminate\Routing\Controllers\Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('academic-analytics.export', ['pdf', 'csv']),
            static::can(FollowUps::RIGHT, ['storeFollowUp']),
        ];
    }

    public function index(Request $request)
    {
        $of = $this->performance($request);
        $findings = $of ? (new PerformanceFindings($of)) : null;
        $show = in_array($request->query('show'), ['open', 'closed', 'all'], true) ? $request->query('show') : 'open';
        $followUps = $of ? FollowUps::of($of, $show) : collect();

        return view('admin.analytics.performance', $this->filters($request, $of) + [
            'of' => $of,
            'findings' => $findings?->all() ?? collect(),
            'lists' => $findings?->lists() ?? [],
            'followUps' => $followUps,
            'inHand' => $of ? FollowUps::openKeys(FollowUps::of($of, 'open')) : [],
            'show' => $show,
            'mayFollow' => FollowUps::may($request->user()),
            'staff' => FollowUps::may($request->user()) ? User::query()->staff()->where('is_active', true)->orderBy('first_name')->get() : collect(),
        ]);
    }

    /** The page on paper: tables only, as DomPDF draws them. */
    public function pdf(Request $request)
    {
        $of = $this->performance($request);
        abort_if($of === null, 404);
        $findings = new PerformanceFindings($of);

        return Pdf::loadView('admin.analytics.performance-pdf', [
            'of' => $of,
            'findings' => $findings->all(),
            'atRisk' => $findings->atRisk(),
            'followUps' => FollowUps::of($of, 'open'),
            'school' => SchoolSetting::current(),
        ])->setPaper('a4')->download('performance-'.str($of->scopeLine())->slug().'-'.now()->format('Y-m-d').'.pdf');
    }

    /** One table of the page as a CSV that Excel opens: students, subjects, classes, teachers or findings. */
    public function csv(Request $request): StreamedResponse
    {
        $of = $this->performance($request);
        abort_if($of === null, 404);
        $part = in_array($request->query('part'), ['students', 'subjects', 'classes', 'teachers', 'findings'], true) ? $request->query('part') : 'students';
        $rows = $this->rows($of, $part);

        return response()->streamDownload(function () use ($rows) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF"); // so Excel reads the accents
            foreach ($rows as $row) {
                SchoolCsv::put($handle, $row);
            }
            fclose($handle);
        }, 'performance-'.$part.'-'.str($of->scopeLine())->slug().'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function storeFollowUp(Request $request, FollowUps $followUps)
    {
        $data = $request->validate([
            'about' => ['required', Rule::in(['student', 'subject', 'sheet', 'class'])],
            'kind' => ['nullable', 'string', 'max:24'],
            'student_id' => ['nullable', 'integer', 'exists:students,id'],
            'class_section_id' => ['nullable', 'integer', 'exists:class_sections,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'target_sequence_id' => ['nullable', 'integer', 'exists:sequences,id'],
            'action' => ['required', Rule::in(array_keys(PerformanceFollowUp::ACTIONS))],
            'reason' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:2000'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'due_on' => ['nullable', 'date'],
        ]);
        $of = $this->performance($request);
        abort_if($of === null, 404);

        try {
            $followUps->start($of, [
                'about' => $data['about'], 'kind' => $data['kind'] ?? null, 'student_id' => $data['student_id'] ?? null,
                'class_section_id' => $data['class_section_id'] ?? null, 'subject_id' => $data['subject_id'] ?? null,
                'sequence_id' => $data['target_sequence_id'] ?? null,
            ], $data, $request->user());
        } catch (\RuntimeException $e) {
            return back()->withErrors(['follow_up' => Refusal::says($e)])->withInput();
        }

        return back()->with('success', $data['action'] === 'send_back' ? __('Follow-up recorded and the marks sent back to the teacher.') : __('Follow-up recorded.'));
    }

    public function closeFollowUp(Request $request, PerformanceFollowUp $followUp, FollowUps $followUps)
    {
        abort_unless(FollowUps::mayClose($followUp, $request->user()), 403);
        abort_if($followUp->status !== PerformanceFollowUp::OPEN, 422, __('This follow-up is already closed.'));
        $data = $request->validate([
            'done' => ['required', 'boolean'],
            'outcome' => ['required', 'string', 'max:2000'],
        ]);
        $followUps->close($followUp, (bool) $data['done'], $data['outcome'], $request->user());

        return back()->with('success', __('Follow-up closed.'));
    }

    /** The figures asked for, or null when the school has no term yet. */
    private function performance(Request $request): ?Performance
    {
        $term = ($id = $request->integer('term_id')) ? Term::find($id) : (Term::where('is_current', true)->first() ?? Term::orderBy('term_number')->first());
        if (! $term) {
            return null;
        }
        $sequence = ($id = $request->integer('sequence_id')) ? Sequence::find($id) : null;
        $classSectionId = $request->integer('class_section_id') ?: null;
        if ($classSectionId && ! app(TeachingScope::class)->canUseSection($request->user(), $classSectionId)) {
            abort(403, __('This class is not one of yours.'));
        }

        return new Performance($term, $sequence, $request->integer('form_id') ?: null, $classSectionId, $request->user());
    }

    private function filters(Request $request, ?Performance $of): array
    {
        $scope = app(TeachingScope::class);
        $user = $request->user();
        $formId = $request->integer('form_id') ?: null;

        return [
            'terms' => Term::orderBy('term_number')->get(),
            'forms' => $scope->scopeForms(Form::active()->forCurrentLevel()->ordered(), $user)->get(),
            'sections' => $scope->scopeSections(ClassSection::where('class_sections.is_active', true)
                ->whereHas('form', fn ($q) => $q->forCurrentLevel())
                ->when($formId, fn ($q) => $q->where('form_id', $formId)), $user)->orderBy('name')->get(),
            'sequences' => $of ? $of->termSequences() : collect(),
            'formId' => $formId,
            'classSectionId' => $request->integer('class_section_id') ?: null,
        ];
    }

    /** @return array<int, array<int, mixed>> */
    private function rows(Performance $of, string $part): array
    {
        $sex = fn (?string $g) => match ($g) { 'male' => __('Boy'), 'female' => __('Girl'), default => '' };

        return match ($part) {
            'students' => array_merge([[__('Class'), __('Rank'), __('Matricule'), __('Name'), __('Sex'), __('Average'), __('Subjects marked'), __('Subjects failed'), __('Before'), __('Change')]],
                $of->students()->map(fn ($s) => [$s->section_name, $s->rank ? $s->rank.'/'.$s->of : '', $s->matricule, $s->name, $sex($s->sex), $s->avg, $s->in, $s->failed, $s->before, $s->change])->values()->all()),
            'subjects' => array_merge([[__('Class'), __('Subject'), __('Teacher'), __('Marks'), __('Of'), __('Average'), __('Pass rate %'), __('Against their other subjects'), __('Boys'), __('Girls'), __('Highest'), __('Lowest')]],
                $of->subjects()->map(fn ($c) => [$c->section_name, $c->subject_name, $c->teacher['name'] ?? '', $c->n, $c->expected, $c->avg, $c->rate, $c->against, $c->m['avg'], $c->f['avg'], $c->high, $c->low])->values()->all()),
            'classes' => array_merge([[__('Class'), __('Students'), __('Average'), __('Pass rate %'), __('Highest'), __('Lowest'), __('Boys'), __('Girls'), __('Best')]],
                $of->classes()->map(fn ($c) => [$c->name, $c->students, $c->avg, $c->rate, $c->high, $c->low, $c->m['avg'], $c->f['avg'], $c->best])->values()->all()),
            'teachers' => array_merge([[__('Teacher'), __('Teaches'), __('Marks'), __('Average'), __('Pass rate %'), __('Against their other subjects'), __('Still to come')]],
                $of->teachers()->map(fn ($t) => [$t->name, implode('; ', $t->taught), $t->n, $t->avg, $t->rate, $t->against, $t->waiting->map(fn ($c) => $c->subject_name.' ('.$c->section_name.')')->implode('; ')])->values()->all()),
            default => array_merge([[__('Group'), __('Finding'), __('Detail')]],
                (new PerformanceFindings($of))->all()->flatMap(fn ($f) => $f['lines']->map(fn ($l) => [__(PerformanceFindings::GROUPS[$f['group']]), $f['title'], $l['text']]))->values()->all()),
        };
    }
}
