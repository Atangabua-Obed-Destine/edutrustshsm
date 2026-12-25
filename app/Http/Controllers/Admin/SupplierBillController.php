<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Concerns\RequiresReview;
use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Services\Accounting\SupplierPayables;
use App\Services\Accounting\SupplierPayablesPreview;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Supplier bills: drafts entered and changed freely, approved and voided
 * through the review dialog, and the aging of what is owed.
 */
class SupplierBillController extends Controller implements HasMiddleware
{
    use AuthorizesModule;
    use RequiresReview;

    protected static string $access = 'supplier-bill';

    private const READERS = 'supplier-bill.view|supplier-bill.create|supplier-bill.approve|supplier-bill.pay|supplier-bill.void';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can(self::READERS, ['index', 'show', 'aging']),
            static::can('supplier-bill.create', ['create', 'store', 'edit', 'update', 'destroy']),
            static::can('supplier-bill.approve', ['previewApprove', 'approve']),
            static::can('supplier-bill.void', ['previewVoid', 'void']),
        ];
    }

    public function __construct(private SupplierPayables $payables, private SupplierPayablesPreview $preview)
    {
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:draft,approved,void,unpaid'],
            'supplier_id' => ['nullable', 'integer'],
            'overdue' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $open = $this->payables->openBills();
        $today = now()->toDateString();
        $overdueIds = $open->filter(fn ($b) => \Carbon\Carbon::parse($b->due_date)->toDateString() < $today)->pluck('id')->all();

        $bills = SupplierBill::with('supplier')
            ->when($filters['supplier_id'] ?? null, fn ($q, $v) => $q->where('supplier_id', $v))
            ->when(in_array($filters['status'] ?? null, ['draft', 'approved', 'void'], true), fn ($q) => $q->where('status', $filters['status']))
            ->when(($filters['status'] ?? null) === 'unpaid', fn ($q) => $q->whereIn('id', $open->pluck('id')->all() ?: [0]))
            ->when($request->boolean('overdue'), fn ($q) => $q->whereIn('id', $overdueIds ?: [0]))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('number', 'like', "%{$v}%")
                ->orWhere('supplier_reference', 'like', "%{$v}%")->orWhere('description', 'like', "%{$v}%")))
            ->orderByDesc('bill_date')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        return view('admin.accounting.payables.bills.index', [
            'bills' => $bills,
            'payables' => $this->payables,
            'owed' => $this->payables->owedFor($bills->getCollection()->where('status', SupplierBill::APPROVED)->pluck('id')->all()),
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'totalOwed' => round($open->sum('owed'), 2),
            'overdueOwed' => round($open->whereIn('id', $overdueIds)->sum('owed'), 2),
            'overdueCount' => count($overdueIds),
            'draftCount' => SupplierBill::where('status', SupplierBill::DRAFT)->count(),
        ]);
    }

    public function create(Request $request)
    {
        $bill = new SupplierBill([
            'kind' => SupplierBill::KIND_BILL,
            'supplier_id' => $request->integer('supplier_id') ?: null,
        ]);

        return view('admin.accounting.payables.bills.form', $this->formData($bill));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        try {
            $bill = $this->payables->saveDraft($data, auth()->id());
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return $this->afterSave($request, $bill, __('Draft bill :number saved. It posts nothing until it is approved.', ['number' => $bill->number]));
    }

    public function show(SupplierBill $bill)
    {
        $bill->load(['supplier', 'lines.category', 'lines.account', 'allocations.payment', 'journalEntry', 'voidJournalEntry', 'creator', 'approver', 'voider']);
        $owed = $this->payables->owedOn($bill);

        // For a draft: what each line would post to, so a missing mapping
        // shows before anyone tries to approve.
        $mapped = [];
        if ($bill->isDraft() && ! $bill->isOpeningBalance()) {
            foreach ($bill->lines as $line) {
                $mapped[$line->id] = $this->payables->expenseAccountFor($line->expense_category_id);
            }
        }

        return view('admin.accounting.payables.bills.show', [
            'bill' => $bill,
            'owed' => $owed,
            'state' => $this->payables->paymentState($bill, $owed),
            'duplicate' => $bill->isVoid() ? null : $this->payables->duplicateOf($bill),
            'mapped' => $mapped,
        ]);
    }

    public function edit(SupplierBill $bill)
    {
        if (! $bill->isDraft()) {
            return redirect()->route('admin.supplier-bills.show', $bill)
                ->with('error', __('Only a draft bill can be changed. Void an approved bill and enter it again.'));
        }

        return view('admin.accounting.payables.bills.form', $this->formData($bill->load('lines')));
    }

    public function update(Request $request, SupplierBill $bill)
    {
        $data = $this->validated($request);

        try {
            $bill = $this->payables->saveDraft($data, auth()->id(), $bill);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return $this->afterSave($request, $bill, __('Draft bill :number saved.', ['number' => $bill->number]));
    }

    public function destroy(SupplierBill $bill)
    {
        try {
            $this->payables->deleteDraft($bill);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.supplier-bills.index')->with('success', __('Draft bill :number deleted.', ['number' => $bill->number]));
    }

    public function previewApprove(SupplierBill $bill)
    {
        return $this->previewResponse($this->preview->approve($bill, auth()->id()));
    }

    public function approve(Request $request, SupplierBill $bill)
    {
        $this->requireReview($request);

        try {
            $bill = $this->payables->approve($bill, auth()->id());
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.supplier-bills.show', $bill)
            ->with('success', __('Bill :number approved and posted.', ['number' => $bill->number]));
    }

    public function previewVoid(SupplierBill $bill)
    {
        return $this->previewResponse($this->preview->voidBill($bill, auth()->id()));
    }

    public function void(Request $request, SupplierBill $bill)
    {
        $this->requireReview($request);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        try {
            $bill = $this->payables->voidBill($bill, auth()->id(), trim($data['reason']));
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.supplier-bills.show', $bill)
            ->with('success', __('Bill :number voided and reversed.', ['number' => $bill->number]));
    }

    /** What is owed by how far past due, against the 401 balance; ?print=1 for the printed copy. */
    public function aging(Request $request)
    {
        $data = $request->validate(['as_of' => ['nullable', 'date']]);
        $aging = $this->payables->aging($data['as_of'] ?? null);
        $view = $request->boolean('print') ? 'admin.accounting.payables.bills.aging-print' : 'admin.accounting.payables.bills.aging';

        return view($view, ['aging' => $aging, 'buckets' => $this->bucketLabels()]);
    }

    /** @return array<string, string> */
    private function bucketLabels(): array
    {
        return [
            'current' => __('Not yet due'),
            'd1_30' => __('1 to 30 days'),
            'd31_60' => __('31 to 60 days'),
            'd61_90' => __('61 to 90 days'),
            'over_90' => __('Over 90 days'),
        ];
    }

    private function formData(SupplierBill $bill): array
    {
        return [
            'bill' => $bill,
            'suppliers' => Supplier::where(fn ($q) => $q->where('is_active', true)->orWhere('id', $bill->supplier_id))->orderBy('name')->get(),
            'categories' => ExpenseCategory::where(fn ($q) => $q->where('status', true)
                ->orWhereIn('id', $bill->exists ? $bill->lines->pluck('expense_category_id')->filter()->all() : []))
                ->orderBy('title')->get(['id', 'title']),
            'mappedCategories' => DB::table('default_account_mappings')->where('mapping_type', SupplierPayables::MAPPING_TYPE)
                ->where('status', 'active')->whereNotNull('debit_account_id')->pluck('category_id')->map(fn ($id) => (int) $id)->all(),
            'openingAccounts' => $this->payables->openingAccounts(),
            'defaultOpeningAccountId' => $this->payables->defaultOpeningAccountId(),
        ];
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'kind' => ['required', 'in:'.SupplierBill::KIND_BILL.','.SupplierBill::KIND_OPENING],
            'supplier_reference' => ['nullable', 'string', 'max:100'],
            'bill_date' => ['required', 'date', 'before_or_equal:today'],
            'due_date' => ['nullable', 'date', 'after_or_equal:bill_date'],
            'description' => ['nullable', 'string', 'max:255'],
            'lines' => ['nullable', 'array', 'max:100'],
            'lines.*.expense_category_id' => ['nullable', 'integer', 'exists:expense_categories,id'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0'],
            'opening_account_id' => ['nullable', 'required_if:kind,'.SupplierBill::KIND_OPENING, 'integer'],
            'opening_amount' => ['nullable', 'required_if:kind,'.SupplierBill::KIND_OPENING, 'numeric', 'min:0'],
        ]);
    }

    private function afterSave(Request $request, SupplierBill $bill, string $message)
    {
        $query = $request->input('after') === 'approve' && $request->user()?->can('supplier-bill.approve') ? ['review' => 'approve'] : [];

        return redirect()->route('admin.supplier-bills.show', ['bill' => $bill] + $query)->with('success', $message);
    }
}
