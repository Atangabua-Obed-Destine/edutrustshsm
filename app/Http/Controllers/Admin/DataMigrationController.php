<?php

namespace App\Http\Controllers\Admin;

use App\Exports\DataPack;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\Sequence;
use App\Models\Term;
use App\Services\Migration\EarlierPlaces;
use App\Services\Migration\GoLiveCheck;
use App\Services\Migration\MarkSheetImport;
use App\Services\Migration\NurseryRatingsImport;
use App\Services\Migration\ParentSlips;
use App\Services\Migration\StaffImport;
use App\Services\NurseryAssessmentService;
use App\Services\TermResultCalculator;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Bringing a school that is already running into the system, in any term:
 * the steps in order, the files the school fills in, and the check the head
 * and the bursar sign before the old books are put away.
 */
class DataMigrationController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'data-migration';

    protected static function extraMiddleware(): array
    {
        return [
            static::can('data-migration.view', ['index', 'guide', 'pack', 'marks', 'marksTemplate', 'ratingsTemplate', 'placesTemplate', 'staff', 'staffTemplate', 'parents']),
            static::can('data-migration.import', ['marksUpload', 'ratingsUpload', 'placesUpload', 'results', 'staffUpload', 'slips']),
            static::can('data-migration.sign-off', ['signOff']),
        ];
    }

    public function __construct(private GoLiveCheck $check) {}

    public function index()
    {
        $session = AcademicSession::current();

        return view('admin.data-migration.index', [
            'session' => $session,
            'term' => Term::current(),
            'earlier' => $this->check->earlierTerms(),
            'checks' => $this->check->checks(),
            'figures' => $session ? $this->check->figures($session->id) : null,
            'signed' => GoLiveCheck::signed(),
        ]);
    }

    public function guide()
    {
        return view('admin.data-migration.guide', ['earlier' => $this->check->earlierTerms(), 'term' => Term::current()]);
    }

    public function pack()
    {
        $name = str(config('app.name').' data pack '.now()->format('Y-m-d'))->slug().'.xlsx';

        return Excel::download(new DataPack, $name);
    }

    /** Marks and ratings of the terms that are over, class by class. */
    public function marks(MarkSheetImport $sheets, TermResultCalculator $results)
    {
        $session = AcademicSession::current();
        $earlier = $this->check->earlierTerms();
        $classes = ClassSection::with('form')->orderBy('name')->get();
        $sequences = [];
        foreach ($classes as $class) {
            foreach ($earlier as $term) {
                $sequences[$class->id][$term->id] = NurseryAssessmentService::isNursery($class->form) ? collect() : $results->sequencesFor($class->form_id, $term->id);
            }
        }

        return view('admin.data-migration.marks', [
            'session' => $session, 'earlier' => $earlier, 'classes' => $classes, 'sequences' => $sequences,
            'work' => $session ? collect($this->check->termWork($session->id))->groupBy(fn ($r) => $r['term']->id.'-'.$r['class']->id)->map->first() : collect(),
        ]);
    }

    public function marksTemplate(ClassSection $class, Sequence $sequence, MarkSheetImport $sheets)
    {
        $session = AcademicSession::current() ?? abort(404);

        return $this->csv($sheets->template($class, $sequence, $session->id), str($class->name.' '.$sequence->name)->slug().'.csv');
    }

    public function marksUpload(Request $request, ClassSection $class, Sequence $sequence, MarkSheetImport $sheets)
    {
        $request->validate(['csv_file' => ['required', 'file', 'max:5120']]);
        $session = AcademicSession::current() ?? abort(404);
        $term = $sheets->termOf($class, $sequence);
        if (! $term || ! $this->check->earlierTerms()->contains('id', $term->id)) {
            return back()->with('error', __('Only the sequences of a term that is over are imported here. The current term\'s marks are entered by the teachers.'));
        }
        $done = $sheets->import($class, $sequence, $session->id, $request->file('csv_file')->getRealPath(), (int) auth()->id());
        if ($done['errors']) {
            return back()->with('error', __('Nothing was imported: correct the lines below and send the file again.'))->with('upload_errors', $done['errors']);
        }

        return back()->with('success', __(':class, :sequence: :marks marks for :pupils pupils in :subjects subjects, sent for approval.', [
            'class' => $class->name, 'sequence' => $sequence->name, 'marks' => $done['written'], 'pupils' => $done['pupils'], 'subjects' => $done['subjects'],
        ]));
    }

    public function ratingsTemplate(ClassSection $class, Term $term, NurseryRatingsImport $ratings)
    {
        $session = AcademicSession::current() ?? abort(404);

        return $this->csv($ratings->template($class, $term, $session->id), str($class->name.' '.$term->name)->slug().'.csv');
    }

    public function ratingsUpload(Request $request, ClassSection $class, Term $term, NurseryRatingsImport $ratings)
    {
        $request->validate(['csv_file' => ['required', 'file', 'max:5120']]);
        $session = AcademicSession::current() ?? abort(404);
        if (! $this->check->earlierTerms()->contains('id', $term->id)) {
            return back()->with('error', __('Only a term that is over is imported here.'));
        }
        $done = $ratings->import($class, $term, $session->id, $request->file('csv_file')->getRealPath(), (int) auth()->id());
        if ($done['errors']) {
            return back()->with('error', __('Nothing was imported: correct the lines below and send the file again.'))->with('upload_errors', $done['errors']);
        }

        return back()->with('success', __(':class, :term: :ratings ratings for :children children.', ['class' => $class->name, 'term' => $term->name, 'ratings' => $done['ratings'], 'children' => $done['children']]));
    }

    public function placesTemplate(EarlierPlaces $places)
    {
        return $this->csv($places->template(), 'earlier-places.csv');
    }

    public function placesUpload(Request $request, EarlierPlaces $places)
    {
        $request->validate(['csv_file' => ['required', 'file', 'max:5120']]);
        $done = $places->import($request->file('csv_file')->getRealPath());
        if ($done['errors']) {
            return back()->with('error', __('Nothing was imported: correct the lines below and send the file again.'))->with('upload_errors', $done['errors']);
        }

        return back()->with('success', __(':pupils pupils placed in earlier terms: :places places made, :moved moved, :made pupils registered, :left recorded as gone.', array_diff_key($done, ['errors' => 1])));
    }

    /** Work out the results of a term that is over, for every class whose sheets are approved. */
    public function results(Term $term, TermResultCalculator $calculator)
    {
        $session = AcademicSession::current() ?? abort(404);
        if (! $this->check->earlierTerms()->contains('id', $term->id)) {
            return back()->with('error', __('Only a term that is over is worked out here.'));
        }
        $done = [];
        $waiting = [];
        foreach (collect($this->check->termWork($session->id))->where('term.id', $term->id)->where('nursery', false) as $row) {
            if ($row['approved'] < $row['expected'] || $row['expected'] === 0) {
                $waiting[] = $row['class']->name;

                continue;
            }
            if ($calculator->persist($row['class'], $term, $session->id) > 0) {
                $done[] = $row['class']->name;
            }
        }
        \App\Models\AuditLog::log('earlier_results_worked_out', Term::class, $term->id, null, ['classes' => $done, 'waiting' => $waiting]);

        $message = trans_choice('{0} No class was worked out.|{1} Results worked out for 1 class.|[2,*] Results worked out for :count classes.', count($done), ['count' => count($done)]);
        if ($waiting) {
            $message .= ' '.__('Still waiting for approved sheets: :classes.', ['classes' => implode(', ', $waiting)]);
        }

        return back()->with($done ? 'success' : 'error', $message);
    }

    public function staff()
    {
        return view('admin.data-migration.staff');
    }

    public function staffTemplate(StaffImport $staff)
    {
        return $this->csv($staff->template(), 'staff.csv');
    }

    public function staffUpload(Request $request, StaffImport $staff)
    {
        $request->validate(['csv_file' => ['required', 'file', 'max:5120']]);
        $done = $staff->import($request->file('csv_file')->getRealPath());
        if ($done['errors']) {
            return back()->with('error', __('Nothing was imported: correct the lines below and send the file again.'))->with('upload_errors', $done['errors']);
        }

        // The temporary passwords are shown this once, to be printed and handed out.
        return back()->with('success', trans_choice('{0} Nobody new was added.|{1} 1 member of staff added.|[2,*] :count members of staff added.', count($done['added']), ['count' => count($done['added'])]))
            ->with('staff_added', $done['added'])->with('upload_errors', $done['skipped']);
    }

    public function parents(ParentSlips $slips)
    {
        $parents = $slips->parents();

        return view('admin.data-migration.parents', [
            'classes' => ClassSection::orderBy('name')->get(),
            'all' => $parents->count(),
            'withLogin' => $parents->filter(fn ($g) => ! empty($g->password))->count(),
            'waiting' => $parents->filter(fn ($g) => empty($g->password) && $g->inviteIsValid())->count(),
        ]);
    }

    public function slips(Request $request, ParentSlips $slips)
    {
        $data = $request->validate(['class_section_id' => ['nullable', 'integer', 'exists:class_sections,id']]);

        return view('admin.data-migration.slips', [
            'slips' => $slips->issue($data['class_section_id'] ?? null),
            'school' => \App\Models\SchoolSetting::current(),
            'days' => ParentSlips::DAYS,
        ]);
    }

    public function signOff(Request $request)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:1000']]);
        $session = AcademicSession::current() ?? abort(404);
        $this->check->signOff($session->id, $data['note'], $request->user());

        return back()->with('success', __('The figures are signed. The school now works in this system; the old books are kept as they are.'));
    }

    private function csv(string $body, string $name)
    {
        return response($body, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }
}
