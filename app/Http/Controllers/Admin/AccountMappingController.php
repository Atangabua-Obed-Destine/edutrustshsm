<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\PaymentAllocation;
use App\Models\StudentCredit;
use App\Models\StudentCreditRefund;
use App\Models\TransactionMapping;
use App\Services\TransactionAutoMapService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AccountMappingController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'account-mapping';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('account-mapping.view', ['index', 'unmapped']),
            static::can('account-mapping.edit', ['save', 'fillUsual']),
            static::can('account-mapping.post', ['postUnmapped']),
        ];
    }

    public function __construct(private TransactionAutoMapService $mapper)
    {
    }

    public function index()
    {
        $accounts = ChartOfAccount::postable()->orderBy('account_code')->get();
        $mappings = DefaultAccountMapping::get()->keyBy(fn ($m) => $m->mapping_type . ':' . ($m->category_id ?? 'all'));

        $groups = [
            'income' => IncomeCategory::where('status', true)->orderBy('title')->get(['id', 'title']),
            'expense' => ExpenseCategory::where('status', true)->orderBy('title')->get(['id', 'title']),
            // Fee revenue posts per allocation, so each fee category can carry
            // its own rule (tuition vs boarding vs PTA levy).
            'fee_payment' => FeeCategory::where('is_active', true)->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn ($c) => (object) ['id' => $c->id, 'title' => $c->name]),
            // Over-payments held on account, and those credits later applied.
            // Both are catch-all rules — they do not vary by fee category.
            'student_credit' => collect(),
            'credit_applied' => collect(),
            // Last year's unpaid fees, from before the system, as they are
            // collected: DR Cash/Bank -> CR pupils' receivables.
            'arrears_collected' => collect(),
            // Paying credit back to a family: DR Student Advances → CR Cash/Bank.
            'credit_refund' => collect(),
        ];

        $blank = collect($groups)->flatMap(fn ($rows, $type) => $rows->isEmpty() && ! in_array($type, TransactionAutoMapService::PER_CATEGORY, true)
            ? [$type.':all'] : $rows->map(fn ($row) => $type.':'.$row->id))->filter(fn ($key) => ! $mappings->get($key)?->debit_account_id)->count();

        return view('admin.accounting.mappings.index', compact('accounts', 'mappings', 'groups', 'blank'));
    }

    /** Save one mapping rule (type + optional category → debit/credit accounts). */
    public function save(Request $request)
    {
        // The whole page sends bulk=1 even when every row is unchanged and so
        // switched off: that is "nothing changed", not a half-filled single rule.
        if ($request->has('rows') || $request->has('bulk')) {
            return $this->saveAll($request);
        }
        $validated = $request->validate([
            'mapping_type' => ['required', 'in:income,expense,fee_payment,student_credit,credit_applied,credit_refund,arrears_collected'],
            // Income, expense and fee rules are per category: no catch-all.
            'category_id' => ['nullable', 'integer', 'required_if:mapping_type,income,expense,fee_payment'],
            // Detail accounts only: every posting this rule writes would
            // otherwise land on a heading that the reports never read.
            'debit_account_id' => ['required', ChartOfAccount::postableRule()],
            'credit_account_id' => ['required', ChartOfAccount::postableRule(), 'different:debit_account_id'],
        ]);

        // A category that does not exist (a made-up request) is refused (X3).
        $category = ! empty($validated['category_id']) ? (int) $validated['category_id'] : null;
        if (in_array($validated['mapping_type'], ['income', 'expense', 'fee_payment'], true) && ! $this->categoryExists($validated['mapping_type'], $category)) {
            return back()->withInput()->with('error', __('A category on this page no longer exists: reload the page.'));
        }

        // Canteen money credited to suppliers, rent debited to tuition: refused.
        if ($refusal = app(\App\Services\Accounting\AccountRules::class)->bookingRefusal($validated['mapping_type'], $validated['debit_account_id'], $validated['credit_account_id'])) {
            return back()->withInput()->with('error', $refusal);
        }

        DefaultAccountMapping::updateOrCreate(
            ['mapping_type' => $validated['mapping_type'], 'category_id' => $validated['category_id'] ?: null],
            [
                'debit_account_id' => $validated['debit_account_id'],
                'credit_account_id' => $validated['credit_account_id'],
                'status' => 'active',
            ]
        );

        return back()->with('success', __('Mapping saved.'));
    }

    /**
     * The whole page with one Save (review C5). Every row is checked first:
     * if one is refused, nothing is saved, and each refused row says why.
     * A row left with both accounts empty is skipped; a row that did not
     * change is left alone.
     */
    private function saveAll(Request $request)
    {
        // Made-up requests (a row as text, an account as a list) are refused
        // as invalid, not left to break further down (review V4).
        $request->validate([
            'rows' => ['nullable', 'array'],
            'rows.*' => ['array'],
            'rows.*.mapping_type' => ['nullable', 'string'],
            'rows.*.category_id' => ['nullable', 'integer'],
            'rows.*.debit_account_id' => ['nullable', 'integer'],
            'rows.*.credit_account_id' => ['nullable', 'integer'],
        ]);
        $rules = app(\App\Services\Accounting\AccountRules::class);
        $types = ['income', 'expense', 'fee_payment', 'student_credit', 'credit_applied', 'credit_refund', 'arrears_collected'];
        $postable = ChartOfAccount::postable()->pluck('id')->map(fn ($id) => (string) $id)->flip();
        $saved = DefaultAccountMapping::where('status', 'active')->get()->keyBy(fn ($m) => $m->mapping_type.':'.($m->category_id ?? 'all'));
        $wanted = [];
        $problems = [];
        $emptied = [];

        foreach ((array) $request->input('rows') as $row) {
            $type = (string) ($row['mapping_type'] ?? '');
            $category = ($row['category_id'] ?? '') !== '' && $row['category_id'] !== null ? (int) $row['category_id'] : null;
            $debit = (string) ($row['debit_account_id'] ?? '');
            $credit = (string) ($row['credit_account_id'] ?? '');
            if (! in_array($type, $types, true) || (in_array($type, ['income', 'expense', 'fee_payment'], true) && ! $category)) {
                continue;
            }
            // A category that does not exist (a made-up request) is refused (W5).
            if (! $this->categoryExists($type, $category)) {
                $problems[] = __('A category on this page no longer exists: reload the page.');

                continue;
            }
            $name = $this->rowName($type, $category);
            if ($debit === '' && $credit === '') {
                // A saved rule cannot be emptied here: say so, do not drop it in silence (V2).
                if ($saved->has($type.':'.($category ?? 'all'))) {
                    $emptied[] = $name;
                }

                continue;
            }
            if ($debit === '' || $credit === '') {
                $problems[] = $name.': '.__('choose both a debit and a credit account.');

                continue;
            }
            if (! isset($postable[$debit]) || ! isset($postable[$credit])) {
                $problems[] = $name.': '.__('choose a detail account, not a heading.');

                continue;
            }
            if ($debit === $credit) {
                $problems[] = $name.': '.__('the debit and credit accounts must differ.');

                continue;
            }
            if ($refusal = $rules->bookingRefusal($type, (int) $debit, (int) $credit)) {
                $problems[] = $name.': '.$refusal;

                continue;
            }
            $wanted[] = [$type, $category, (int) $debit, (int) $credit];
        }

        if ($problems) {
            return back()->withInput()->with('error', __('Nothing was saved.').' '.implode(' ', $problems));
        }

        $changed = 0;
        DB::transaction(function () use ($wanted, &$changed) {
            foreach ($wanted as [$type, $category, $debit, $credit]) {
                $rule = DefaultAccountMapping::firstOrNew(['mapping_type' => $type, 'category_id' => $category]);
                if ($rule->exists && (int) $rule->debit_account_id === $debit && (int) $rule->credit_account_id === $credit && $rule->status === 'active') {
                    continue;
                }
                $rule->fill(['debit_account_id' => $debit, 'credit_account_id' => $credit, 'status' => 'active'])->save();
                $changed++;
            }
        });

        $back = back()->with('success', $changed
            ? trans_choice('{1} :count mapping saved.|[2,*] :count mappings saved.', $changed, ['count' => $changed])
            : __('Nothing had changed.'));

        return $emptied
            ? $back->with('warning', __('Kept as they were, since a saved rule cannot be emptied here: :rows. Choose other accounts to change one.', ['rows' => implode(', ', $emptied)]))
            : $back;
    }

    private function categoryExists(string $type, ?int $category): bool
    {
        $model = ['income' => IncomeCategory::class, 'expense' => ExpenseCategory::class, 'fee_payment' => FeeCategory::class][$type] ?? null;

        return $model ? $model::whereKey($category)->exists() : $category === null;
    }

    /** The name a mapping row has on the page, for messages. */
    private function rowName(string $type, ?int $category): string
    {
        $model = ['income' => IncomeCategory::class, 'expense' => ExpenseCategory::class, 'fee_payment' => FeeCategory::class][$type] ?? null;
        if ($model) {
            $found = $model::find($category);

            return (string) ($found?->title ?? $found?->name ?? $category);
        }

        return [
            'student_credit' => __('Over-payments Held as Credit'),
            'credit_applied' => __('Credit Applied to Fees'),
            'arrears_collected' => __('Arrears From Before the System, Collected'),
            'credit_refund' => __('Credit Refunded to Families'),
        ][$type] ?? $type;
    }

    /** The usual accounts for every blank the standard knows. What is set stays. */
    public function fillUsual(\App\Services\SchoolStandard $standard)
    {
        $filled = $standard->addMappings();

        return back()->with($filled > 0 ? 'success' : 'error', $filled > 0
            ? trans_choice('{1} :count blank filled with the usual accounts. Look it over: you can change it.|[2,*] :count blanks filled with the usual accounts. Look them over: you can change any of them.', $filled, ['count' => $filled])
                .' '.__('Money recorded before that is posted from the Unmapped screen.')
            : __('Nothing to fill: what is still blank is a kind of income or expense this school named itself. Choose its accounts below.'));
    }

    /** Operational facts that have no posted journal entry yet (no/inactive mapping). */
    public function unmapped()
    {
        // Shares unmappedFacts() with the backfill action, so the list you see
        // is exactly the list "Post to Ledger" will act on.
        $transactions = $this->unmappedFacts()->sortByDesc('date')->values();

        return view('admin.accounting.mappings.unmapped', compact('transactions'));
    }

    /**
     * Post every currently-unmapped fact through the auto-mapper.
     *
     * Auto-posting fails silently when no DefaultAccountMapping exists — the
     * service logs a warning and returns false, and the observers ignore it. So
     * facts recorded before the mappings were configured never reach the ledger
     * and nothing retries them. This is that retry.
     */
    public function postUnmapped()
    {
        $posted = 0;
        $skipped = 0;

        foreach ($this->unmappedFacts() as $fact) {
            $ok = $this->mapper->autoMap($fact->posting_type ?? $fact->type, $fact->id, $fact->category_id, [
                'amount' => $fact->amount,
                'date' => $fact->date ? Carbon::parse($fact->date)->toDateString() : now()->toDateString(),
                'description' => $fact->label,
                'payment_account_id' => $fact->payment_account_id ?? null,
            ]);

            $ok ? $posted++ : $skipped++;
        }

        if ($posted === 0 && $skipped === 0) {
            return back()->with('success', __('Nothing to post — every transaction is already in the ledger.'));
        }

        $message = trans_choice(':count transaction posted to the ledger.|:count transactions posted to the ledger.', $posted, ['count' => $posted]);
        if ($skipped > 0) {
            $message .= ' ' . trans_choice(':count still has no account mapping.|:count still have no account mapping.', $skipped, ['count' => $skipped]);
        }

        return back()->with($skipped > 0 ? 'error' : 'success', $message);
    }

    /**
     * Operational facts with no active TransactionMapping, with the category id
     * the auto-mapper needs to pick a rule.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function unmappedFacts()
    {
        // A fact whose posting was reversed was undone on purpose (a reversed
        // receipt, a deleted expense) and must not be posted again; only
        // facts that never reached the ledger are unmapped.
        $mappedIds = fn (string ...$types) => TransactionMapping::whereIn('transaction_type', $types)
            ->whereIn('status', ['active', 'reversed'])->pluck('transaction_id');

        $rows = collect();

        foreach ([
            ['income', Income::class, 'title'],
            ['expense', Expense::class, 'title'],
        ] as [$type, $model, $label]) {
            $model::whereNotIn('id', $mappedIds($type))->orderBy('id')->get()
                ->each(function ($r) use (&$rows, $type, $label) {
                    $rows->push((object) [
                        'type' => $type,
                        'id' => $r->id,
                        'label' => $r->{$label},
                        'amount' => $r->amount,
                        'date' => $r->date,
                        'category_id' => $r->category_id,
                        'payment_account_id' => $r->payment_account_id,
                    ]);
                });
        }

        // Fee revenue is posted per allocation, so that is the unit here too.
        // Only allocations of receipts that still stand: a reversed or
        // unverified receipt brought no money. One paid from a pupil's credit
        // brought no new cash either, so it posts as credit applied
        // (DR 419 → CR revenue), as the live observer does.
        PaymentAllocation::with(['payment', 'studentFee.feeCategory', 'studentFee.enrollment.academicSession'])
            ->whereNotIn('id', $mappedIds('fee_payment', 'credit_applied', 'arrears_collected'))
            // Paid in the old system: booked there, never posted here.
            ->whereHas('payment', fn ($q) => $q->where('verification_status', 'verified')->where('payment_method', '!=', 'prior_system'))
            ->orderBy('id')
            ->get()
            ->each(function (PaymentAllocation $a) use (&$rows) {
                $rows->push((object) [
                    'type' => 'fee_payment',
                    'posting_type' => match (true) {
                        $a->payment?->payment_method === 'student_credit' => 'credit_applied',
                        (bool) $a->studentFee?->enrollment?->academicSession?->is_recorded => 'arrears_collected',
                        default => 'fee_payment',
                    },
                    'id' => $a->id,
                    'label' => trim(($a->studentFee?->feeCategory?->name ?? __('Fee'))
                        .' - '.($a->payment?->receipt_number ?? ''), ' -'),
                    'amount' => $a->amount,
                    'date' => $a->payment?->payment_date,
                    'category_id' => $a->studentFee?->fee_category_id,
                    'payment_account_id' => $a->payment?->payment_account_id,
                ]);
            });

        // An over-payment held for the pupil (Dr cash / Cr 419) and a credit
        // paid back (Dr 419 / Cr cash), on the rules their observers post by.
        // Ledger Health lists these as not posted, so they are posted here too.
        StudentCredit::with('payment')
            ->whereNotIn('id', $mappedIds('student_credit'))
            ->whereHas('payment', fn ($q) => $q->whereNotIn('payment_method', \App\Models\Payment::NON_CASH_METHODS))
            ->orderBy('id')
            ->get()
            ->each(function (StudentCredit $c) use (&$rows) {
                $rows->push((object) [
                    'type' => 'student_credit',
                    'id' => $c->id,
                    'label' => __('Student credit').' - '.($c->payment?->receipt_number ?? $c->id),
                    'amount' => $c->amount,
                    'date' => $c->payment?->payment_date,
                    'category_id' => null,
                    'payment_account_id' => $c->payment?->payment_account_id,
                ]);
            });

        StudentCreditRefund::where('status', StudentCreditRefund::STATUS_PROCESSED)
            ->whereNotIn('id', $mappedIds('credit_refund'))
            ->orderBy('id')
            ->get()
            ->each(function (StudentCreditRefund $r) use (&$rows) {
                $rows->push((object) [
                    'type' => 'credit_refund',
                    'id' => $r->id,
                    'label' => __('Student credit refund').' #'.$r->id,
                    'amount' => $r->amount,
                    'date' => $r->processed_at,
                    'category_id' => null,
                    'payment_account_id' => $r->payment_account_id,
                ]);
            });

        return $rows;
    }
}
