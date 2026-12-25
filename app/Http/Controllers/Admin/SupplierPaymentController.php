<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Concerns\RequiresReview;
use App\Http\Controllers\Controller;
use App\Models\PaymentAccount;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\Accounting\SupplierPayables;
use App\Services\Accounting\SupplierPayablesPreview;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Paying suppliers: recorded and voided through the review dialog. */
class SupplierPaymentController extends Controller implements HasMiddleware
{
    use AuthorizesModule;
    use RequiresReview;

    protected static string $access = 'supplier-bill';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('supplier-bill.view|supplier-bill.pay|supplier-bill.void', ['index', 'show']),
            static::can('supplier-bill.pay', ['create', 'preview', 'store']),
            static::can('supplier-bill.void', ['previewVoid', 'void']),
        ];
    }

    public function __construct(private SupplierPayables $payables, private SupplierPayablesPreview $preview)
    {
    }

    public function index(Request $request)
    {
        $payments = SupplierPayment::with(['supplier', 'paymentAccount'])
            ->when($request->integer('supplier_id'), fn ($q, $v) => $q->where('supplier_id', $v))
            ->when($request->input('status') === 'void', fn ($q) => $q->whereNotNull('voided_at'))
            ->when($request->input('status') === 'posted', fn ($q) => $q->whereNull('voided_at'))
            ->orderByDesc('payment_date')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        return view('admin.accounting.payables.payments.index', [
            'payments' => $payments,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create(Request $request)
    {
        $supplier = $request->integer('supplier_id') ? Supplier::find($request->integer('supplier_id')) : null;
        $open = $supplier ? $this->payables->openBills($supplier->id) : collect();
        $billId = $request->integer('bill_id');

        return view('admin.accounting.payables.payments.create', [
            'supplier' => $supplier,
            'suppliers' => Supplier::where('is_active', true)->orWhere('id', $supplier?->id)->orderBy('name')->get(['id', 'name']),
            'open' => $open,
            'owedBySupplier' => $this->payables->owedBySupplier(),
            'paymentAccounts' => PaymentAccount::active()->orderBy('title')->get(),
            'methods' => IncomeController::METHODS,
            'chosenBill' => $billId && $open->firstWhere('id', $billId) ? $billId : null,
        ]);
    }

    /** The review: the payment run for real and rolled back, from the form as it stands. */
    public function preview(Request $request)
    {
        $validator = Validator::make($request->all(), $this->rules());
        if ($validator->fails()) {
            $p = ['title' => __('Record supplier payment'), 'ok' => false, 'problems' => $validator->errors()->all(),
                'warnings' => [], 'summary' => [], 'entries' => [], 'effects' => [], 'notes' => []];

            return $this->previewResponse($p);
        }

        $data = $validator->validated();
        $p = $this->preview->pay($this->payload($data), auth()->id());
        if ($why = \App\Support\MoneyPlace::doubt($data['payment_method'] ?? null, $data['payment_account_id'])) {
            $p['warnings'][] = $why;
        }

        return $this->previewResponse($p);
    }

    public function store(Request $request)
    {
        $this->requireReview($request);
        $data = $request->validate($this->rules());
        \App\Support\ClosedMonth::refuseNew($data['payment_date']);

        try {
            $payment = $this->payables->pay($this->payload($data), auth()->id());
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.supplier-payments.show', $payment)
            ->with('success', __('Payment :number recorded and posted.', ['number' => $payment->number]));
    }

    /** The payment; ?print=1 for the voucher on the letterhead, for signatures and the file. */
    public function show(Request $request, SupplierPayment $payment)
    {
        $payment->load(['supplier', 'allocations.bill', 'paymentAccount', 'cashAccount', 'journalEntry.lines.account', 'voidJournalEntry', 'creator', 'voider']);

        $view = $request->boolean('print') ? 'admin.accounting.payables.payments.voucher' : 'admin.accounting.payables.payments.show';

        return view($view, [
            'payment' => $payment,
            'owed' => $this->payables->owedFor($payment->allocations->pluck('supplier_bill_id')->all()),
        ]);
    }

    public function previewVoid(SupplierPayment $payment)
    {
        return $this->previewResponse($this->preview->voidPayment($payment, auth()->id()));
    }

    public function void(Request $request, SupplierPayment $payment)
    {
        $this->requireReview($request);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        try {
            $payment = $this->payables->voidPayment($payment, auth()->id(), trim($data['reason']));
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.supplier-payments.show', $payment)
            ->with('success', __('Payment :number voided and reversed.', ['number' => $payment->number]));
    }

    private function rules(): array
    {
        return [
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_account_id' => ['required', 'exists:payment_accounts,id'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            'allocation_mode' => ['nullable', 'in:oldest,chosen'],
            'allocations' => ['nullable', 'array'],
            'allocations.*' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /** Chosen bills only when the person chose them; otherwise oldest due first. */
    private function payload(array $data): array
    {
        if (($data['allocation_mode'] ?? 'oldest') !== 'chosen') {
            unset($data['allocations']);
        }

        return $data;
    }
}
