<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Payment;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Support\SchoolCsv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FeeReportController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'fee-report';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('fee-report.view', ['index', 'partial', 'defaulters']),
            static::can('fee-report.export', ['partialCsv', 'defaultersCsv']),
        ];
    }

    public function index(Request $request)
    {
        $currentSession = AcademicSession::current();
        $sessionId = $request->input('session_id', $currentSession?->id);
        $sessions = AcademicSession::orderByDesc('start_date')->get();

        // Every figure on this page covers the same pupils: this year's, at
        // the levels the school runs. Without the level, a primary school's
        // report showed the secondary classes it had closed.
        $inScope = fn ($q) => $q->where('academic_session_id', $sessionId)
            ->whereHas('classSection.form', fn ($f) => $f->forCurrentLevel());

        // Overall stats
        $totalExpected = StudentFee::whereHas('enrollment', $inScope)->sum('net_amount');
        $totalCollected = StudentFee::whereHas('enrollment', $inScope)->sum('paid_amount');
        $totalOutstanding = StudentFee::whereHas('enrollment', $inScope)->sum('balance');
        $totalDiscounts = StudentFee::whereHas('enrollment', $inScope)->sum('discount_amount');

        $collectionRate = $totalExpected > 0 ? round(($totalCollected / $totalExpected) * 100, 1) : 0;

        // Collection by category
        $byCategory = StudentFee::select(
                'fee_category_id',
                DB::raw('SUM(net_amount) as expected'),
                DB::raw('SUM(paid_amount) as collected'),
                DB::raw('SUM(balance) as outstanding'),
                DB::raw('COUNT(*) as student_count')
            )
            ->whereHas('enrollment', $inScope)
            ->groupBy('fee_category_id')
            ->with('feeCategory')
            ->get();

        // Collection by class. Enrollments are loaded once rather than one query
        // per student.
        $byClass = StudentFee::select(
                'student_enrollment_id',
                DB::raw('SUM(net_amount) as expected'),
                DB::raw('SUM(paid_amount) as collected'),
                DB::raw('SUM(balance) as outstanding')
            )
            ->whereHas('enrollment', $inScope)
            ->groupBy('student_enrollment_id')
            ->get();

        $enrollments = StudentEnrollment::with('classSection')
            ->whereIn('id', $byClass->pluck('student_enrollment_id'))
            ->get()
            ->keyBy('id');

        $classStats = [];
        foreach ($byClass as $row) {
            $enrollment = $enrollments->get($row->student_enrollment_id);
            if (! $enrollment || ! $enrollment->classSection) {
                continue;
            }
            $className = $enrollment->classSection->name;
            if (! isset($classStats[$className])) {
                $classStats[$className] = ['expected' => 0, 'collected' => 0, 'outstanding' => 0, 'students' => 0];
            }
            $classStats[$className]['expected'] += $row->expected;
            $classStats[$className]['collected'] += $row->collected;
            $classStats[$className]['outstanding'] += $row->outstanding;
            $classStats[$className]['students']++;
        }
        ksort($classStats);

        // Money actually received: a reversed receipt stays on file but is not
        // money, and counting it would overstate collections.
        // A receipt paid from a pupil's credit brought no new money: the cash
        // arrived when the credit was made. Counting it twice overstated
        // collections by every overpayment later used.
        $received = fn () => Payment::whereHas('enrollment', $inScope)
            ->where('verification_status', 'verified')
            ->whereNotIn('payment_method', Payment::NON_CASH_METHODS);

        $byMethod = $received()
            ->select('payment_method', DB::raw('SUM(amount) as total'), DB::raw('COUNT(*) as count'))
            ->groupBy('payment_method')
            ->get();

        // Grouped by month in PHP: DATE_FORMAT is MySQL-only, and this screen
        // could not run on any other database. The same months as the day book.
        $monthlyTrend = Payment::whereHas('enrollment', $inScope)
            ->joinSub(\App\Support\FeeReceipts::moved(), 'moved', 'moved.id', '=', 'payments.id')
            ->selectRaw('payments.amount * moved.sign as amount, moved.moved_on')
            ->toBase()->get()
            ->groupBy(fn ($p) => substr((string) $p->moved_on, 0, 7))
            ->map(fn ($payments, $month) => (object) [
                'month' => $month,
                'total' => $payments->sum('amount'),
                'count' => $payments->count(),
            ])
            ->sortKeys()
            ->values();

        // Defaulters (students with outstanding balance)
        $defaulters = StudentFee::with(['enrollment.student', 'enrollment.classSection.form'])
            // Whoever owes, pupils who left included (round 4, M3).
            ->whereHas('enrollment', $inScope)
            ->where('balance', '>', 0)
            ->get()
            ->groupBy('enrollment.student_id')
            ->map(function ($fees) {
                $first = $fees->first();

                return [
                    'student' => $first->enrollment->student,
                    'class' => $first->enrollment->classSection->name ?? 'N/A',
                    'total_balance' => $fees->sum('balance'),
                    'total_fees' => $fees->sum('net_amount'),
                    'total_paid' => $fees->sum('paid_amount'),
                ];
            })
            ->sortByDesc('total_balance')
            ->take(50);

        return view('admin.fees.reports.index', compact(
            'sessions', 'sessionId', 'totalExpected', 'totalCollected',
            'totalOutstanding', 'totalDiscounts', 'collectionRate',
            'byCategory', 'classStats', 'byMethod', 'monthlyTrend', 'defaulters'
        ));
    }

    /**
     * Fees that have been started but not finished.
     *
     * Follows the reference system's partial payment report: the families who
     * are paying, just not all of it, which is a different conversation from
     * the ones who have paid nothing.
     */
    public function partial(Request $request)
    {
        $query = $this->partialQuery($request);

        $stats = (clone $query)->toBase()
            ->selectRaw('COUNT(*) as fees, COALESCE(SUM(net_amount), 0) as due, COALESCE(SUM(paid_amount), 0) as paid, COALESCE(SUM(balance), 0) as remaining')
            ->first();

        $query
            ->with(['enrollment.student', 'enrollment.classSection', 'enrollment.academicSession', 'feeCategory'])
            ->withCount(['allocations as receipts_count' => fn ($q) => $q->whereHas('payment', fn ($p) => $p->where('verification_status', 'verified'))]);

        $sessionId = $this->sessionId($request);
        $list = $this->partialList($request)->filters([
            __('Session') => $sessionId ? AcademicSession::whereKey($sessionId)->value('name') : null,
            __('Class') => $request->input('class_section_id') ? ClassSection::whereKey($request->input('class_section_id'))->value('name') : null,
            __('Fee Category') => $request->input('fee_category_id') ? FeeCategory::whereKey($request->input('fee_category_id'))->value('name') : null,
            __('Search') => $request->input('search'),
        ]);

        // A download is an export, whichever button asked for it.
        if ($request->filled('export') && ! $request->user()?->can('fee-report.export')) {
            abort(403);
        }

        if ($download = $list->export($query)) {
            return $download;
        }

        $fees = $list->paginate($query);

        return view('admin.fees.reports.partial', [
            'fees' => $fees,
            'list' => $list,
            'stats' => $stats,
            'sessions' => AcademicSession::orderByDesc('start_date')->get(['id', 'name']),
            'sessionId' => $sessionId,
            'sections' => ClassSection::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'categories' => FeeCategory::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** The partial payment list's columns: what sorts, and what an export writes. */
    private function partialList(Request $request): \App\Support\Listing
    {
        // The pupil's name and class, and the fee's name, as values the list can sort on.
        $student = fn (string $column) => StudentEnrollment::query()
            ->join('students', 'students.id', '=', 'student_enrollments.student_id')
            ->whereColumn('student_enrollments.id', 'student_fees.student_enrollment_id')
            ->select('students.'.$column)
            ->limit(1);
        $class = fn () => StudentEnrollment::query()
            ->join('class_sections', 'class_sections.id', '=', 'student_enrollments.class_section_id')
            ->whereColumn('student_enrollments.id', 'student_fees.student_enrollment_id')
            ->select('class_sections.name')
            ->limit(1);
        $category = fn () => FeeCategory::query()
            ->whereColumn('fee_categories.id', 'student_fees.fee_category_id')
            ->select('fee_categories.name')
            ->limit(1);

        return new \App\Support\Listing($request, 'partial-payments', __('Partial Payments'), [
            'student' => ['label' => __('Student'), 'sort' => fn ($q, $dir) => $q->orderBy($student('last_name'), $dir)->orderBy($student('first_name'), $dir),
                'value' => fn ($f) => $f->enrollment?->student?->full_name],
            'student_id' => ['label' => __('Student ID'), 'value' => fn ($f) => $f->enrollment?->student?->student_id],
            'session' => ['label' => __('Session'), 'value' => fn ($f) => $f->enrollment?->academicSession?->name],
            'class' => ['label' => __('Class'), 'sort' => fn ($q, $dir) => $q->orderBy($class(), $dir),
                'value' => fn ($f) => $f->enrollment?->classSection?->name],
            'category' => ['label' => __('Fee Category'), 'sort' => fn ($q, $dir) => $q->orderBy($category(), $dir),
                'value' => fn ($f) => $f->feeCategory?->name],
            'total' => ['label' => __('Total'), 'sort' => 'student_fees.net_amount', 'money' => true, 'value' => fn ($f) => $f->net_amount],
            'paid' => ['label' => __('Paid'), 'sort' => 'student_fees.paid_amount', 'money' => true, 'value' => fn ($f) => $f->paid_amount],
            'remaining' => ['label' => __('Remaining'), 'sort' => 'student_fees.balance', 'money' => true, 'value' => fn ($f) => $f->balance],
            // Oldest due date first, fees with none at the end, as the report always read.
            'due_date' => ['label' => __('Due Date'), 'sort' => fn ($q, $dir) => $q->orderByRaw('student_fees.due_date IS NULL')->orderBy('student_fees.due_date', $dir),
                'value' => fn ($f) => $f->due_date],
            'payments' => ['label' => __('Payments'), 'sort' => 'receipts_count', 'value' => fn ($f) => (int) $f->receipts_count],
        ], default: 'due_date');
    }

    /**
     * Who still owes, class by class, with a number to call: the list a
     * bursar prints before a PTA meeting or a fee drive. Every pupil, not
     * the top fifty; one row per pupil, not per fee.
     */
    public function defaulters(Request $request)
    {
        [$rows, $sections, $sectionId] = $this->defaulterRows($request);

        return view('admin.fees.reports.defaulters', [
            'rows' => $rows,
            'sections' => $sections,
            'sectionId' => $sectionId,
            'school' => \App\Models\SchoolSetting::current(),
            'session' => AcademicSession::current(),
            'mayWrite' => \App\Services\WhatsApp\MessageWriter::allowed($request->user(), 'reminder'),
        ]);
    }

    public function defaultersCsv(Request $request): StreamedResponse
    {
        [$rows] = $this->defaulterRows($request);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            SchoolCsv::put($out, [__('Class'), __('Matricule'), __('Name'), __('Parent / Guardian'), __('Phone'), __('Total Fees'), __('Paid'), __('Arrears from earlier years'), __('Balance'), __('Left the school')]);
            foreach ($rows as $r) {
                SchoolCsv::put($out, [$r['class'], $r['matricule'], $r['name'], $r['parent'], $r['phone'], $r['fees'], $r['paid'], $r['arrears'], $r['balance'], $r['left'] ? __('Yes') : '']);
            }
            fclose($out);
        }, 'defaulters-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection, 2: ?int} */
    private function defaulterRows(Request $request): array
    {
        $session = AcademicSession::current();
        $sectionId = $request->integer('class_section_id') ?: null;

        $sections = \App\Models\ClassSection::with('form')->where('is_active', true)
            ->whereHas('form', fn ($f) => $f->forCurrentLevel())->get()
            ->sortBy(fn ($s) => [$s->form->display_order, $s->name])->values();

        // From the debts, not from the class lists: this year's fees and
        // whatever is unpaid from earlier years, whoever owes it. A pupil who
        // cleared this year but owes last year's is on the list, and so is one
        // who left owing (round 4, M3). Next year's fees are not due yet.
        $sessions = AcademicSession::where('start_date', '<=', $session?->start_date ?? '9999-12-31')->select('id');
        $debts = StudentFee::query()
            ->join('student_enrollments as se', 'se.id', '=', 'student_fees.student_enrollment_id')
            ->whereIn('se.academic_session_id', $sessions)
            ->groupBy('se.student_id', 'se.academic_session_id')
            ->selectRaw('se.student_id, se.academic_session_id, SUM(student_fees.net_amount) as net, SUM(student_fees.paid_amount) as paid, SUM(CASE WHEN student_fees.balance > 0 THEN student_fees.balance ELSE 0 END) as owed')
            ->get()->groupBy('student_id')
            ->filter(fn ($years) => (float) $years->sum('owed') > 0);

        $level = \App\Support\LevelContext::current();

        // The class to look for them in: this year's, or the last one they had.
        $places = \App\Models\StudentEnrollment::with(['student.guardian', 'classSection.form', 'academicSession'])
            ->latestOfYear()
            ->whereIn('academic_session_id', $sessions)
            ->whereIn('student_id', \App\Models\StudentEnrollment::whereIn('id', StudentFee::where('balance', '>', 0)->select('student_enrollment_id'))->select('student_id'))
            ->get()
            ->sortByDesc(fn ($e) => $e->academicSession?->start_date)->unique('student_id')
            ->filter(fn ($e) => $debts->has($e->student_id)
                && $e->classSection?->form?->school_level === $level
                && (! $sectionId || (int) $e->class_section_id === $sectionId));

        $rows = $places
            ->map(function ($e) use ($debts, $session) {
                $s = $e->student;
                $g = $s?->guardian;
                $now = $debts[$e->student_id]->where('academic_session_id', $session?->id);
                $old = (float) $debts[$e->student_id]->where('academic_session_id', '!=', $session?->id)->sum('owed');

                return [
                    'order' => [$e->classSection?->form?->display_order ?? 0, $e->classSection?->name, $s?->last_name, $s?->first_name],
                    'class' => $e->classSection?->name,
                    'student' => $s?->id,
                    'matricule' => $s?->student_id,
                    'name' => (string) $s?->full_name,
                    'parent' => $g?->guardian_name ?: $g?->mother_name ?: $g?->father_name ?: $g?->emergency_contact_name,
                    'phone' => $g?->guardian_phone ?: $g?->mother_phone ?: $g?->father_phone ?: $g?->emergency_contact_phone,
                    'fees' => (float) $now->sum('net'),
                    'paid' => (float) $now->sum('paid'),
                    'arrears' => $old,
                    'balance' => (float) $now->sum('owed') + $old,
                    'left' => $s?->hasLeft() || ! in_array($e->status, \App\Models\StudentEnrollment::YEAR_ROLL_STATUSES, true),
                    // Their last class, when they are in none this year.
                    'last_year' => (int) $e->academic_session_id === (int) $session?->id ? null : $e->academicSession?->name,
                ];
            })
            ->sortBy('order')
            ->values();

        return [$rows, $sections, $sectionId];
    }

    public function partialCsv(Request $request): StreamedResponse
    {
        $fees = $this->partialQuery($request)
            ->with(['enrollment.student', 'enrollment.classSection', 'enrollment.academicSession', 'feeCategory'])
            ->withCount(['allocations as receipts_count' => fn ($q) => $q->whereHas('payment', fn ($p) => $p->where('verification_status', 'verified'))])
            ->orderByRaw('due_date IS NULL')
            ->orderBy('due_date')
            ->get();

        return response()->streamDownload(function () use ($fees) {
            $out = fopen('php://output', 'w');

            // Excel reads UTF-8 as Latin-1 without this, mangling accented names.
            fwrite($out, "\xEF\xBB\xBF");

            SchoolCsv::put($out, [
                __('Student ID'), __('Student Name'), __('Session'), __('Class'), __('Fee Category'),
                __('Total Amount'), __('Paid Amount'), __('Remaining Balance'), __('Due Date'), __('Payments Count'),
            ]);

            foreach ($fees as $fee) {
                SchoolCsv::put($out, [
                    $fee->enrollment?->student?->student_id,
                    $fee->enrollment?->student?->full_name,
                    $fee->enrollment?->academicSession?->name,
                    $fee->enrollment?->classSection?->name,
                    $fee->feeCategory?->name,
                    number_format((float) $fee->net_amount, 2, '.', ''),
                    number_format((float) $fee->paid_amount, 2, '.', ''),
                    number_format((float) $fee->balance, 2, '.', ''),
                    $fee->due_date?->format('Y-m-d'),
                    $fee->receipts_count,
                ]);
            }

            fclose($out);
        }, 'partial-payments-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Partially paid fees with the screen's filters applied. */
    private function partialQuery(Request $request): Builder
    {
        $request->validate([
            'session_id' => ['nullable', 'exists:academic_sessions,id'],
            'class_section_id' => ['nullable', 'exists:class_sections,id'],
            'fee_category_id' => ['nullable', 'exists:fee_categories,id'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $sessionId = $this->sessionId($request);

        return StudentFee::query()
            // Started but not finished — by the numbers rather than the stored
            // status, so a fee whose status was never recalculated still shows.
            ->where('paid_amount', '>', 0)
            ->where('balance', '>', 0.005)
            ->whereHas('enrollment', function ($q) use ($request, $sessionId) {
                $q->when($sessionId, fn ($e) => $e->where('academic_session_id', $sessionId))
                    ->when($request->input('class_section_id'), fn ($e, $id) => $e->where('class_section_id', $id));
            })
            ->when($request->input('fee_category_id'), fn ($q, $id) => $q->where('fee_category_id', $id))
            ->when($request->input('search'), function ($q, $search) {
                $q->whereHas('enrollment.student', fn ($s) => \App\Support\Search::apply($s, $search, ['student_id', 'first_name', 'last_name', 'other_names', 'guardian.guardian_phone']));
            });
    }

    private function sessionId(Request $request): ?int
    {
        return $request->has('session_id')
            ? ($request->input('session_id') ? (int) $request->input('session_id') : null)
            : AcademicSession::current()?->id;
    }
}
