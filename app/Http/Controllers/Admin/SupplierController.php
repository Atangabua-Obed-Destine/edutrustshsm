<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Supplier;
use App\Services\Accounting\SupplierPayables;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/** The people the school buys from on credit, and each one's statement. */
class SupplierController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'supplier';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('supplier.view|supplier.create|supplier.edit|supplier-bill.view', ['index']),
            static::can('supplier.view|supplier-bill.view', ['statement']),
            static::can('supplier.create', ['create', 'store']),
            static::can('supplier.edit', ['edit', 'update']),
        ];
    }

    public function __construct(private SupplierPayables $payables)
    {
    }

    public function index(Request $request)
    {
        $suppliers = Supplier::query()
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$request->q.'%')
                ->orWhere('phone', 'like', '%'.$request->q.'%')->orWhere('tax_number', 'like', '%'.$request->q.'%')))
            ->when($request->input('status') === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($request->input('status', 'active') === 'active', fn ($q) => $q->where('is_active', true))
            ->orderBy('name')
            ->paginate(50)->withQueryString();

        return view('admin.accounting.payables.suppliers.index', [
            'suppliers' => $suppliers,
            'owed' => $this->payables->owedBySupplier(),
        ]);
    }

    public function create()
    {
        return view('admin.accounting.payables.suppliers.form', ['supplier' => new Supplier(['is_active' => true])]);
    }

    public function store(Request $request)
    {
        $supplier = Supplier::create($this->validated($request));
        AuditLog::log('created', Supplier::class, $supplier->id, null, $supplier->toArray());

        return redirect()->route('admin.suppliers.index')->with('success', __('Supplier :name added.', ['name' => $supplier->name]));
    }

    public function edit(Supplier $supplier)
    {
        return view('admin.accounting.payables.suppliers.form', compact('supplier'));
    }

    public function update(Request $request, Supplier $supplier)
    {
        $old = $supplier->toArray();
        $supplier->update($this->validated($request));
        AuditLog::log('updated', Supplier::class, $supplier->id, $old, $supplier->fresh()->toArray());

        return redirect()->route('admin.suppliers.index')->with('success', __('Supplier :name saved.', ['name' => $supplier->name]));
    }

    /** Bills and payments with a running balance; ?print=1 for the printed copy. */
    public function statement(Request $request, Supplier $supplier)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $from = $data['from'] ?? (\App\Models\FiscalYear::forDate(now()->toDateString())?->start_date?->toDateString() ?? now()->startOfYear()->toDateString());
        $to = $data['to'] ?? now()->toDateString();

        $view = $request->boolean('print') ? 'admin.accounting.payables.suppliers.statement-print' : 'admin.accounting.payables.suppliers.statement';

        return view($view, [
            'supplier' => $supplier,
            'statement' => $this->payables->statement($supplier->id, $from, $to),
            'owedNow' => round($this->payables->openBills($supplier->id)->sum('owed'), 2),
        ]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'tax_number' => ['nullable', 'string', 'max:64'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'bank_details' => ['nullable', 'string', 'max:255'],
        ]);
        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }
}
