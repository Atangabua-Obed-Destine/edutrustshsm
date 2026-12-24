<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\PaymentPlan;
use App\Models\PaymentPlanInstallment;
use App\Models\Student;
use App\Models\StudentFee;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PaymentPlanController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'payment-plan';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('payment-plan.view', ['studentFees', 'searchStudents']),
            static::can('payment-plan.cancel', ['cancel']),
        ];
    }

    public function index(Request $request)
    {
        $query = PaymentPlan::with([
            'studentFee.enrollment.student',
            'studentFee.enrollment.classSection',
            'studentFee.enrollment.academicSession',
            'studentFee.feeCategory',
            'installments',
        ]);

        if ($request->status === 'overdue') {
            $query->overdue();
        } elseif ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('studentFee.enrollment.student', fn ($q) => \App\Support\Search::apply($q, $search, ['student_id', 'first_name', 'last_name', 'other_names', 'guardian.guardian_phone']));
        }

        $list = $this->planList($request)->filters([
            __('Status') => $request->filled('status') ? __(ucfirst((string) $request->status)) : null,
            __('Search') => $request->filled('search') ? $request->search : null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $plans = $list->paginate($query);

        return view('admin.fees.payment-plans.index', compact('plans', 'list'));
    }

    /** The payment plan list's columns: what sorts, and what an export writes. */
    private function planList(Request $request): \App\Support\Listing
    {
        // The pupil's name, and what has been paid, as values the list can sort on.
        $student = fn (string $column) => StudentFee::query()
            ->join('student_enrollments', 'student_enrollments.id', '=', 'student_fees.student_enrollment_id')
            ->join('students', 'students.id', '=', 'student_enrollments.student_id')
            ->whereColumn('student_fees.id', 'payment_plans.student_fee_id')
            ->select('students.'.$column)
            ->limit(1);
        $paid = fn () => PaymentPlanInstallment::query()
            ->whereColumn('payment_plan_installments.payment_plan_id', 'payment_plans.id')
            ->selectRaw('COALESCE(SUM(payment_plan_installments.paid_amount), 0)');
        $remaining = function ($q, $dir) use ($paid) {
            $sub = $paid()->toBase();
            $q->orderByRaw('payment_plans.total_amount - ('.$sub->toSql().') '.($dir === 'desc' ? 'desc' : 'asc'), $sub->getBindings());
        };

        return new \App\Support\Listing($request, 'payment-plans', __('Payment Plans'), [
            'student' => ['label' => __('Student'), 'sort' => fn ($q, $dir) => $q->orderBy($student('last_name'), $dir)->orderBy($student('first_name'), $dir),
                'value' => fn ($p) => $p->studentFee?->enrollment?->student?->full_name],
            'student_id' => ['label' => __('Student ID'), 'value' => fn ($p) => $p->studentFee?->enrollment?->student?->student_id],
            'fee' => ['label' => __('Fee'), 'value' => fn ($p) => $p->studentFee?->feeCategory?->name],
            'session' => ['label' => __('Session'), 'value' => fn ($p) => $p->studentFee?->enrollment?->academicSession?->name],
            'total' => ['label' => __('Total Amount'), 'sort' => 'payment_plans.total_amount', 'money' => true, 'value' => fn ($p) => $p->total_amount],
            'installments' => ['label' => __('Installments'), 'sort' => 'payment_plans.number_of_installments',
                'value' => fn ($p) => $p->installments->where('status', 'paid')->count().'/'.$p->number_of_installments],
            'paid' => ['label' => __('Paid'), 'sort' => fn ($q, $dir) => $q->orderBy($paid(), $dir), 'money' => true, 'value' => fn ($p) => $p->paid_amount],
            'remaining' => ['label' => __('Remaining'), 'sort' => $remaining,'money' => true, 'value' => fn ($p) => $p->remaining_amount],
            'progress' => ['label' => __('Progress'), 'value' => fn ($p) => $p->progress.'%'],
            'status' => ['label' => __('Status'), 'sort' => 'payment_plans.status', 'value' => fn ($p) => __(ucfirst((string) $p->status))],
            'overdue' => ['label' => __('Overdue'), 'money' => true, 'value' => fn ($p) => $p->overdue_amount],
            // Newest first, as the list always opened.
            'created' => ['label' => __('Created'), 'sort' => 'payment_plans.created_at', 'value' => fn ($p) => $p->created_at],
        ], default: 'created', defaultDir: 'desc');
    }

    public function create()
    {
        // Sent back with an error: the agreement as it was typed.
        $typed = ($fee = StudentFee::with('enrollment.student')->find(old('student_fee_id'))) ? [
            'student' => $this->found($fee->enrollment?->student),
            'fee' => $fee->id,
            'lines' => array_values((array) old('installments')),
        ] : null;

        return view('admin.fees.payment-plans.create', compact('typed'));
    }

    /** AJAX: pupils by name, matricule or the parent's phone. */
    public function searchStudents(Request $request)
    {
        $asked = trim((string) $request->input('q'));
        if (mb_strlen($asked) < 2) {
            return response()->json([]);
        }

        return response()->json(
            \App\Support\Search::apply(Student::where('status', 'active'), $asked, ['student_id', 'first_name', 'last_name', 'other_names', 'guardian.guardian_phone'])
                ->with('lastEnrollment.classSection')
                ->orderBy('first_name')->limit(15)->get()
                ->map(fn (Student $s) => $this->found($s))
        );
    }

    /** @return array{id: int, name: string, about: string}|null */
    private function found(?Student $student): ?array
    {
        return $student ? [
            'id' => $student->id,
            'name' => $student->full_name,
            'about' => collect([$student->student_id, $student->lastEnrollment?->classSection?->name])->filter()->join(' · '),
        ] : null;
    }

    /**
     * AJAX: Get unpaid/partial fees for a student.
     */
    public function studentFees(Student $student)
    {
        $fees = StudentFee::whereHas('enrollment', function ($q) use ($student) {
                $q->where('student_id', $student->id);
            })
            ->whereIn('status', ['unpaid', 'partial'])
            ->whereDoesntHave('paymentPlan', function ($q) {
                $q->whereIn('status', ['active']);
            })
            ->with(['feeCategory', 'enrollment.academicSession', 'enrollment.term', 'enrollment.classSection'])
            ->get();

        return response()->json($fees->map(function ($fee) {
            return [
                'id' => $fee->id,
                'label' => $fee->feeCategory->name
                    . ' — ' . ($fee->enrollment->academicSession->name ?? '')
                    . ' ' . ($fee->enrollment->term->name ?? '')
                    . ' (' . ($fee->enrollment->classSection->name ?? '') . ')',
                'original_amount' => (float) $fee->original_amount,
                'discount_amount' => (float) $fee->discount_amount,
                'waiver_amount'   => (float) $fee->waiver_amount,
                'fine_amount'     => (float) $fee->fine_amount,
                'net_amount'      => (float) $fee->net_amount,
                'paid_amount'     => (float) $fee->paid_amount,
                'balance'         => (float) $fee->balance,
            ];
        }));
    }

    public function store(Request $request)
    {
        $request->validate([
            'student_fee_id'          => 'required|exists:student_fees,id',
            'notes'                   => 'nullable|string|max:1000',
            'installments'            => 'required|array|min:2|max:24',
            'installments.*.amount'   => 'required|numeric|min:1',
            'installments.*.due_date' => 'required|date',
        ]);

        // Verify the fee still qualifies
        $fee = StudentFee::findOrFail($request->student_fee_id);
        if (PaymentPlan::where('student_fee_id', $fee->id)->where('status', 'active')->exists()) {
            return back()->withInput()->withErrors(['student_fee_id' => __('This fee already has a payment plan. Cancel it before making another.')]);
        }
        if ((float) $fee->balance <= 0) {
            return back()->withInput()->withErrors(['student_fee_id' => __('Nothing is owed on this fee.')]);
        }

        // An agreement is about what is owed, neither more nor less.
        $lines = collect($request->installments)->values();
        if (abs($lines->sum('amount') - (float) $fee->balance) > 0.01) {
            return back()->withInput()->withErrors(['installments' => __('The instalments add up to :sum, and this fee still owes :owed.', [
                'sum' => format_amount((float) $lines->sum('amount')).' FCFA', 'owed' => format_amount((float) $fee->balance).' FCFA',
            ])]);
        }
        $dates = $lines->map(fn ($line) => \Carbon\Carbon::parse($line['due_date'])->startOfDay());
        if ($dates->sliding(2)->contains(fn ($pair) => $pair->last()->lte($pair->first()))) {
            return back()->withInput()->withErrors(['installments' => __('Each instalment must be due after the one before it.')]);
        }

        DB::transaction(function () use ($request, $fee, $lines) {
            $plan = PaymentPlan::create([
                'student_fee_id'         => $fee->id,
                'total_amount'           => $fee->balance,
                'number_of_installments' => $lines->count(),
                'notes'                  => $request->notes,
                'status'                 => 'active',
                'created_by'             => Auth::id(),
            ]);

            foreach ($lines as $i => $inst) {
                PaymentPlanInstallment::create([
                    'payment_plan_id'    => $plan->id,
                    'installment_number' => $i + 1,
                    'amount'             => $inst['amount'],
                    'due_date'           => $inst['due_date'],
                ]);
            }
        });

        return redirect()->route('admin.payment-plans.index')
            ->with('success', __('The payment plan is made.'));
    }

    public function show(PaymentPlan $paymentPlan)
    {
        $paymentPlan->load([
            'studentFee.enrollment.student',
            'studentFee.enrollment.classSection',
            'studentFee.enrollment.academicSession',
            'studentFee.enrollment.term',
            'studentFee.feeCategory',
            'installments.payment',
            'creator',
        ]);

        return view('admin.fees.payment-plans.show', compact('paymentPlan'));
    }

    public function cancel(PaymentPlan $paymentPlan)
    {
        if ($paymentPlan->status !== 'active') {
            return back()->with('error', __('Only an active plan can be cancelled.'));
        }

        DB::transaction(function () use ($paymentPlan) {
            $paymentPlan->update(['status' => 'cancelled']);
            $paymentPlan->installments()
                ->whereIn('status', ['pending', 'partial', 'overdue'])
                ->update(['status' => 'cancelled']);
        });

        return back()->with('success', __('The payment plan is cancelled. The fee is owed as before.'));
    }
}
