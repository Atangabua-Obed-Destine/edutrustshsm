<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Concerns\RequiresReview;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankReconciliation;
use App\Models\ExpenseCategory;
use App\Models\IncomeCategory;
use App\Models\SchoolSetting;
use App\Services\Accounting\BankReconciliationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use RuntimeException;

/**
 * Bank reconciliation screens. Every rule is in BankReconciliationService.
 * Posting a charge or interest and completing go through the review dialog;
 * the server refuses them without the review tick (reviewed=1).
 */
class BankReconciliationController extends Controller implements HasMiddleware
{
    use AuthorizesModule, RequiresReview;

    protected static string $access = 'bank-reconciliation';

    private const ANY = 'bank-reconciliation.view|bank-reconciliation.create|bank-reconciliation.complete|bank-reconciliation.delete';

    public function __construct(private BankReconciliationService $service)
    {
    }

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can(self::ANY, ['report']),
            static::can('bank-reconciliation.create', ['saveTicks', 'previewAdjustment', 'postAdjustment']),
            static::can('bank-reconciliation.complete', ['previewComplete', 'complete']),
        ];
    }

    public function index(Request $request)
    {
        $accounts = $this->service->accounts();
        $status = $accounts->mapWithKeys(fn ($a) => [$a->id => [
            'last' => $this->service->lastCompleted($a->id),
            'open' => $this->service->inProgress($a->id),
            'book' => $this->service->bookBalance($a->id, now()->toDateString()),
            'cash_book' => $this->service->paymentAccountFor($a->id),
        ]]);

        $reconciliations = BankReconciliation::with(['account', 'completedBy'])
            ->when($request->filled('account_id'), fn ($q) => $q->where('chart_of_account_id', (int) $request->input('account_id')))
            ->when(in_array($request->input('status'), [BankReconciliation::STATUS_IN_PROGRESS, BankReconciliation::STATUS_COMPLETED], true),
                fn ($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('statement_date')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        return view('admin.accounting.bank.index', compact('accounts', 'status', 'reconciliations'));
    }

    public function create(Request $request)
    {
        $accounts = $this->service->accounts();
        $defaults = $accounts->mapWithKeys(function ($a) {
            $last = $this->service->lastCompleted($a->id);

            return [$a->id => [
                'last_date' => $last ? format_date($last->statement_date) : null,
                'opening' => $last ? (float) $last->statement_closing_balance : 0.0,
            ]];
        });

        return view('admin.accounting.bank.create', [
            'accounts' => $accounts,
            'defaults' => $defaults,
            'selected' => (int) $request->input('account_id'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'chart_of_account_id' => ['required', 'integer', 'exists:chart_of_accounts,id'],
            'statement_date' => ['required', 'date', 'before_or_equal:today'],
            'statement_closing_balance' => ['required', 'numeric'],
            'statement_opening_balance' => ['nullable', 'numeric'],
            'statement_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $rec = $this->service->create($data, auth()->id());
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        AuditLog::log('created', BankReconciliation::class, $rec->id, null, $rec->toArray());

        return redirect()->route('admin.bank-reconciliations.show', $rec)
            ->with('success', __('Reconciliation started. Tick each line that appears on the statement.'));
    }

    public function show(BankReconciliation $bankReconciliation)
    {
        $rec = $bankReconciliation;
        if (! $rec->isCompleted()) {
            $this->service->recalculate($rec);
        }
        $rec->load(['account', 'completedBy', 'createdBy',
            'items' => fn ($q) => $q->with('line.journalEntry')->orderBy('entry_date')->orderBy('id')]);

        return view('admin.accounting.bank.show', [
            'rec' => $rec,
            'position' => $this->service->position($rec),
            'editable' => ! $rec->isCompleted(),
            'cashBook' => $this->service->paymentAccountFor((int) $rec->chart_of_account_id),
            'expenseCategories' => ExpenseCategory::where('status', true)->orderBy('title')->get(['id', 'title']),
            'incomeCategories' => IncomeCategory::where('status', true)->orderBy('title')->get(['id', 'title']),
        ]);
    }

    public function saveTicks(Request $request, BankReconciliation $bankReconciliation)
    {
        $data = $request->validate([
            'cleared' => ['array'],
            'cleared.*' => ['integer'],
            'statement_closing_balance' => ['required', 'numeric'],
            'statement_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->service->saveTicks($bankReconciliation, $data['cleared'] ?? [], [
                'statement_closing_balance' => $data['statement_closing_balance'],
                'statement_reference' => $data['statement_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.bank-reconciliations.show', $bankReconciliation)->with('success', __('Ticks saved.'));
    }

    public function previewAdjustment(Request $request, BankReconciliation $bankReconciliation)
    {
        return $this->previewResponse(
            $this->service->previewAdjustment($bankReconciliation, $this->adjustmentInput($request), auth()->id())
        );
    }

    public function postAdjustment(Request $request, BankReconciliation $bankReconciliation)
    {
        $this->requireReview($request);
        $data = $this->adjustmentInput($request);

        try {
            $item = $this->service->addAdjustment($bankReconciliation, $data, auth()->id());
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        AuditLog::log('created', BankReconciliation::class, $bankReconciliation->id, null, ['adjustment' => $item->toArray()]);

        return redirect()->route('admin.bank-reconciliations.show', $bankReconciliation)
            ->with('success', $data['kind'] === BankReconciliationService::KIND_CHARGE
                ? __('Bank charges posted and ticked.')
                : __('Bank interest posted and ticked.'));
    }

    public function previewComplete(BankReconciliation $bankReconciliation)
    {
        return $this->previewResponse($this->service->previewComplete($bankReconciliation, auth()->id()));
    }

    public function complete(Request $request, BankReconciliation $bankReconciliation)
    {
        $this->requireReview($request);

        try {
            $rec = $this->service->complete($bankReconciliation, auth()->id());
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        AuditLog::log('completed', BankReconciliation::class, $rec->id, null, $rec->only(['book_balance', 'difference', 'completed_at']));

        return redirect()->route('admin.bank-reconciliations.show', $rec)->with('success', __('Reconciliation completed.'));
    }

    public function destroy(BankReconciliation $bankReconciliation)
    {
        try {
            $this->service->delete($bankReconciliation);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        AuditLog::log('deleted', BankReconciliation::class, $bankReconciliation->id, $bankReconciliation->toArray(), null);

        return redirect()->route('admin.bank-reconciliations.index')->with('success', __('Reconciliation deleted. Nothing posted was changed.'));
    }

    /** The printable report of a completed reconciliation (PDF). */
    public function report(BankReconciliation $bankReconciliation)
    {
        $rec = $bankReconciliation;
        if (! $rec->isCompleted()) {
            return redirect()->route('admin.bank-reconciliations.show', $rec)
                ->with('error', __('Only a completed reconciliation can be printed.'));
        }
        $rec->load(['account', 'completedBy', 'createdBy',
            'items' => fn ($q) => $q->with('line.journalEntry')->orderBy('entry_date')->orderBy('id')]);

        $pdf = Pdf::loadView('admin.accounting.bank.report', [
            'rec' => $rec,
            'position' => $this->service->position($rec),
            'school' => SchoolSetting::current(),
        ])->setPaper('a4');

        return $pdf->stream('bank-reconciliation-'.$rec->account?->account_code.'-'.$rec->statement_date->format('Y-m-d').'.pdf');
    }

    private function adjustmentInput(Request $request): array
    {
        return $request->validate([
            'kind' => ['required', 'in:'.BankReconciliationService::KIND_CHARGE.','.BankReconciliationService::KIND_INTEREST],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'date' => ['required', 'date'],
            'category_id' => ['required', 'integer'],
            'description' => ['nullable', 'string', 'max:120'],
        ]);
    }
}
