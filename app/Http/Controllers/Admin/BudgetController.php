<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\BudgetRevision;
use App\Models\BudgetAllocation;
use App\Models\Department;
use App\Services\BudgetMatcher;
use App\Services\BudgetSummaryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class BudgetController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'budget';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('budget.approve', ['submitForApproval', 'approve', 'activate', 'close', 'cancel']),
            static::can('budget.revise', ['revise']),
            static::can('budget.view', ['monthly']),
        ];
    }

    public function index(Request $request)
    {
        $query = Budget::with('department')
            ->when($request->type, fn ($q, $v) => $q->where('type', $v))
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->fiscal_year, fn ($q, $v) => $q->where('fiscal_year', $v))
            ->when($request->department_id, fn ($q, $v) => $q->where('department_id', $v));

        $departments = Department::orderBy('name')->get();
        $fiscalYears = Budget::select('fiscal_year')->distinct()->orderByDesc('fiscal_year')->pluck('fiscal_year');

        $label = fn (?string $value) => __(ucfirst(str_replace('_', ' ', (string) $value)));
        $list = new \App\Support\Listing($request, 'budgets', __('Budgets'), [
            'id' => ['label' => __('ID'), 'sort' => 'budgets.id', 'value' => fn ($b) => $b->id],
            'budget_code' => ['label' => __('Budget Code'), 'sort' => 'budgets.budget_code', 'value' => fn ($b) => $b->budget_code],
            'title' => ['label' => __('Title'), 'sort' => 'budgets.title', 'value' => fn ($b) => $b->title],
            'type' => ['label' => __('Type'), 'sort' => 'budgets.type', 'value' => fn ($b) => $label($b->type)],
            'fiscal_year' => ['label' => __('Fiscal Year'), 'sort' => 'budgets.fiscal_year', 'value' => fn ($b) => $b->fiscal_year],
            'department' => ['label' => __('Department'),
                'sort' => fn ($q, $dir) => $q->orderBy(Department::select('name')->whereColumn('departments.id', 'budgets.department_id')->limit(1), $dir),
                'value' => fn ($b) => $b->department?->name],
            'total_amount' => ['label' => __('Total Amount'), 'sort' => 'budgets.total_amount', 'money' => true, 'value' => fn ($b) => $b->total_amount],
            // Spent as a share of the total, the same figure the bar shows ($dir is only ever asc or desc).
            'utilization' => ['label' => __('Utilization'),
                'sort' => fn ($q, $dir) => $q->orderByRaw('CASE WHEN budgets.total_amount > 0 THEN budgets.spent_amount / budgets.total_amount ELSE 0 END '.$dir),
                'value' => fn ($b) => $b->utilization_percentage],
            'status' => ['label' => __('Status'), 'sort' => 'budgets.status', 'value' => fn ($b) => $label($b->status)],
        ], default: 'id', defaultDir: 'desc');

        $list->filters([
            __('Type') => $request->type ? $label($request->type) : null,
            __('Status') => $request->status ? $label($request->status) : null,
            __('Fiscal Year') => $request->fiscal_year,
            __('Department') => $request->department_id ? $departments->firstWhere('id', (int) $request->department_id)?->name : null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $budgets = $list->paginate($query);

        return view('admin.budget.index', compact('budgets', 'departments', 'fiscalYears', 'list'));
    }

    public function create()
    {
        $departments = Department::orderBy('name')->get();
        // Last year's budgets, to start this one from.
        $previous = Budget::whereIn('status', ['active', 'closed'])->orderByDesc('end_date')->get();

        return view('admin.budget.create', compact('departments', 'previous'));
    }

    public function store(Request $request)
    {
        $data = $this->validateBudget($request);
        $seed = $request->validate([
            'seed_from' => ['nullable', 'in:budget,actual'],
            'seed_budget_id' => ['nullable', 'required_with:seed_from', 'exists:budgets,id'],
            'uplift_percent' => ['nullable', 'numeric', 'min:-100', 'max:1000'],
        ]);

        $budget = DB::transaction(function () use ($data, $seed) {
            $budget = Budget::create($data + ['status' => 'draft', 'created_by' => auth()->id()]);

            if (! empty($seed['seed_from'])) {
                $this->seedFrom($budget, Budget::findOrFail($seed['seed_budget_id']), $seed['seed_from'], (float) ($seed['uplift_percent'] ?? 0));
            }

            return $budget;
        });

        return redirect()->route('admin.budget.show', $budget)
            ->with('success', $budget->allocations()->exists()
                ? __('Budget created with :count lines carried forward. Review every figure before submitting.', ['count' => $budget->allocations()->count()])
                : __('Budget created successfully.'));
    }

    /**
     * Start a budget from the one before it.
     *
     * Retyping every line is how figures get mistyped, and a budget is nearly
     * always last year plus a judgement about what changes. `budget` copies
     * what was planned; `actual` copies what was really spent on each line,
     * which is the better base — a plan that was never met is a poor start
     * for the next one. An uplift covers known inflation or fee changes.
     */
    private function seedFrom(Budget $budget, Budget $previous, string $basis, float $upliftPercent): void
    {
        $multiplier = 1 + ($upliftPercent / 100);
        $sum = '0';

        foreach ($previous->allocations()->get() as $line) {
            $amount = $basis === 'actual' ? (float) $line->spent_amount : (float) $line->allocated_amount;
            if ($amount <= 0) {
                continue;
            }

            $amount = round($amount * $multiplier, 2);
            BudgetAllocation::create([
                'budget_id' => $budget->id,
                'expense_category_id' => $line->expense_category_id,
                'department_id' => $line->department_id,
                'title' => $line->title,
                'allocated_amount' => $amount,
                'remaining_amount' => $amount,
                'period' => $line->period,
                'description' => $line->description,
                'created_by' => auth()->id(),
            ]);
            $sum = bcadd($sum, (string) $amount, 2);
        }

        // The envelope cannot be smaller than the lines inside it.
        if (bccomp($sum, (string) $budget->total_amount, 2) > 0) {
            $budget->total_amount = $sum;
            $budget->remaining_amount = $sum;
            $budget->save();
        }

        $budget->calculateAllocatedAmount();
    }

    /** The budget month by month: Budget · Month · Brought forward · Cumulative · Balance. */
    public function monthly(Request $request, Budget $budget, BudgetSummaryService $summary)
    {
        $month = preg_match('/^\\d{4}-\\d{2}$/', (string) $request->input('month'))
            ? Carbon::createFromFormat('Y-m-d', $request->input('month').'-01')
            : now()->min($budget->end_date)->max($budget->start_date);

        return view('admin.budget.monthly', [
            'budget' => $budget,
            'summary' => $summary->monthly($budget, $month),
            'pacing' => $summary->pacing($budget),
        ]);
    }

    public function show(Budget $budget, BudgetSummaryService $summary)
    {
        // An institutional sheet has its own screen; the budget record is
        // still reachable from it for revisions and the approval trail.
        if ($budget->is_institutional && ! request()->boolean('record')) {
            return redirect()->route('admin.budget-sheet.show', $budget);
        }

        $budget->load(['department', 'allocations.expenseCategory', 'allocations.department', 'revisions.requestedBy', 'createdBy', 'approvedBy']);
        $expenses = $budget->expenses()->with('category')->orderByDesc('date')->limit(50)->get();
        $pacing = $budget->status === 'active' ? $summary->pacing($budget) : null;

        return view('admin.budget.show', compact('budget', 'expenses', 'pacing'));
    }

    public function edit(Budget $budget)
    {
        if (! $budget->isEditable()) {
            return redirect()->route('admin.budget.show', $budget)
                ->with('error', __('Only draft or pending budgets can be edited.'));
        }
        $departments = Department::orderBy('name')->get();
        return view('admin.budget.edit', compact('budget', 'departments'));
    }

    public function update(Request $request, Budget $budget)
    {
        if (! $budget->isEditable()) {
            return redirect()->route('admin.budget.show', $budget)
                ->with('error', __('Only draft or pending budgets can be edited.'));
        }

        $data = $this->validateBudget($request);
        $old = $budget->toArray();

        // Keep remaining in step if the total changed pre-activation.
        $data['remaining_amount'] = bcsub((string) $data['total_amount'], (string) $budget->spent_amount, 2);
        $data['updated_by'] = auth()->id();
        $budget->update($data);


        return redirect()->route('admin.budget.show', $budget)
            ->with('success', __('Budget updated successfully.'));
    }

    public function destroy(Budget $budget)
    {
        if ($budget->status !== 'draft') {
            return back()->with('error', __('Only draft budgets can be deleted.'));
        }

        $old = $budget->toArray();
        DB::transaction(function () use ($budget) {
            $budget->allocations()->delete();
            $budget->delete();
        });

        return redirect()->route('admin.budget.index')->with('success', __('Budget deleted.'));
    }

    // ── Lifecycle transitions ──
    public function submitForApproval(Budget $budget)
    {
        return $this->transition($budget, from: ['draft'], to: 'pending_approval', msg: __('Budget submitted for approval.'));
    }

    public function approve(Budget $budget)
    {
        return $this->transition($budget, from: ['pending_approval'], to: 'approved', msg: __('Budget approved.'), extra: [
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);
    }

    public function activate(Budget $budget, BudgetMatcher $matcher)
    {
        $response = $this->transition($budget, from: ['approved'], to: 'active', msg: __('Budget activated.'));

        // Spending from before today that belongs to this period is taken in
        // now, so the budget does not open the year already blind to it.
        if ($budget->fresh()->status === 'active' && ($taken = $matcher->adopt($budget->fresh())) > 0) {
            $response->with('success', __('Budget activated. :count expenses already recorded in its period have been taken in.', ['count' => $taken]));
        }

        return $response;
    }

    public function close(Budget $budget)
    {
        return $this->transition($budget, from: ['active'], to: 'closed', msg: __('Budget closed.'));
    }

    public function cancel(Budget $budget)
    {
        return $this->transition($budget, from: ['draft', 'pending_approval', 'approved', 'active'], to: 'cancelled', msg: __('Budget cancelled.'));
    }

    /** Revise the total of an approved/active budget (apply-immediately, logged). */
    public function revise(Request $request, Budget $budget)
    {
        if (! in_array($budget->status, ['approved', 'active'], true)) {
            return back()->with('error', __('Only approved or active budgets can be revised.'));
        }

        $validated = $request->validate([
            'new_amount' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'max:500'],
            'justification' => ['nullable', 'string', 'max:5000'],
        ]);

        $new = $validated['new_amount'];
        if (bccomp((string) $new, (string) $budget->allocated_amount, 2) < 0) {
            return back()->with('error', __('New total cannot be below the already allocated amount (:amt).', ['amt' => number_format($budget->allocated_amount, 2)]));
        }
        if (bccomp((string) $new, (string) $budget->spent_amount, 2) < 0) {
            return back()->with('error', __('New total cannot be below the already spent amount (:amt).', ['amt' => number_format($budget->spent_amount, 2)]));
        }
        if (bccomp((string) $new, (string) $budget->total_amount, 2) === 0) {
            return back()->with('error', __('New total must differ from the current total.'));
        }

        DB::transaction(function () use ($budget, $validated, $new) {
            $revision = BudgetRevision::create([
                'budget_id' => $budget->id,
                'previous_amount' => $budget->total_amount,
                'new_amount' => $new,
                'reason' => $validated['reason'],
                'justification' => $validated['justification'] ?? null,
                'requested_by' => auth()->id(),
            ]);
            $revision->approve(auth()->id());
            AuditLog::log('revised', Budget::class, $budget->id, ['total' => $revision->previous_amount], ['total' => $revision->new_amount]);
        });

        return back()->with('success', __('Budget total revised successfully.'));
    }

    private function transition(Budget $budget, array $from, string $to, string $msg, array $extra = [])
    {
        if (! in_array($budget->status, $from, true)) {
            return back()->with('error', __('Invalid status transition.'));
        }

        $old = $budget->status;
        $budget->update(['status' => $to] + $extra);
        AuditLog::log('status_changed', Budget::class, $budget->id, ['status' => $old], ['status' => $to]);

        return back()->with('success', $msg);
    }

    private function validateBudget(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:191'],
            'type' => ['required', 'in:annual,departmental,project'],
            'department_id' => ['nullable', 'required_if:type,departmental', 'exists:departments,id'],
            'fiscal_year' => ['required', 'string', 'max:10'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'total_amount' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:5000'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);
    }
}
