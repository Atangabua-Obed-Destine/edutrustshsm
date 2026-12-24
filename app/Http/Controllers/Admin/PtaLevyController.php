<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\ClassSection;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\PaymentAccount;
use App\Models\PtaLevy;
use App\Models\PtaLevyPayment;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\PtaLevyPayments;
use App\Support\Listing;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

/** One PTA levy: who is asked for it, who paid, and recording a payment. */
class PtaLevyController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'pta';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('pta.view', ['show', 'receipt']),
            static::can('pta.create', ['createPayment', 'storePayment']),
            static::can('pta.edit', ['update']),
            static::can('pta.delete', ['destroyPayment']),
        ];
    }

    public function __construct(private PtaLevyPayments $money)
    {
    }

    public function show(Request $request, PtaLevy $levy)
    {
        $levy->load(['academicSession', 'form']);
        $asked = fn () => $levy->pupils();
        $paid = fn () => PtaLevyPayment::received()->where('pta_levy_id', $levy->id)
            ->whereColumn('pta_levy_payments.student_id', 'student_enrollments.student_id')
            ->selectRaw('COALESCE(SUM(amount_paid), 0)');

        $settled = $this->comparePaid($asked(), $paid(), '>=', $levy)->count();
        $received = (float) PtaLevyPayment::received()->where('pta_levy_id', $levy->id)
            ->whereIn('student_id', $asked()->select('student_enrollments.student_id'))->sum('amount_paid');
        $pupils = $asked()->count();
        $totals = [
            'pupils' => $pupils,
            'asked' => $pupils * (float) $levy->amount,
            'received' => $received,
            'left' => max(0.0, $pupils * (float) $levy->amount - $received),
            'settled' => $settled,
        ];
        // Money from pupils who are no longer asked for it (they left, or
        // their class has a levy of its own now) is money all the same.
        $elsewhere = round($levy->received() - $received, 2);

        $state = in_array($request->query('state'), ['owing', 'settled'], true) ? $request->query('state') : null;
        $classes = ClassSection::whereIn('id', $asked()->select('class_section_id'))->orderBy('name')->get();
        $class = $classes->firstWhere('id', (int) $request->query('class_section_id'));
        $search = trim((string) $request->query('search'));

        $query = $asked()->with(['student', 'classSection'])->addSelect(['student_enrollments.*'])->selectSub($paid(), 'paid')
            ->when($class, fn ($q) => $q->where('class_section_id', $class->id))
            ->when($search !== '', fn ($q) => $q->whereHas('student', fn ($s) => \App\Support\Search::apply($s, $search, ['student_id', 'first_name', 'last_name'])));
        if ($state) {
            $this->comparePaid($query, $paid(), $state === 'owing' ? '<' : '>=', $levy);
        }

        $by = fn (string $column) => fn ($q, $dir) => $q->orderBy(Student::withoutGlobalScopes()->select($column)->whereColumn('students.id', 'student_enrollments.student_id')->limit(1), $dir);
        $list = (new Listing($request, 'pta-levy', $levy->title(), [
            'student_id' => ['label' => __('Matricule'), 'sort' => $by('student_id'), 'value' => fn ($e) => $e->student?->student_id],
            'name' => ['label' => __('Name'), 'sort' => $by('last_name'), 'value' => fn ($e) => $e->student?->full_name],
            'class' => ['label' => __('Class'), 'sort' => fn ($q, $dir) => $q->orderBy(ClassSection::withoutGlobalScopes()->select('name')->whereColumn('class_sections.id', 'student_enrollments.class_section_id')->limit(1), $dir),
                'value' => fn ($e) => $e->classSection?->name],
            'asked' => ['label' => __('Levy'), 'money' => true, 'value' => fn ($e) => (float) $levy->amount],
            'paid' => ['label' => __('Paid'), 'sort' => 'paid', 'money' => true, 'value' => fn ($e) => (float) $e->paid],
            'left' => ['label' => __('Left to pay'), 'money' => true, 'value' => fn ($e) => max(0.0, (float) $levy->amount - (float) $e->paid)],
        ], default: 'name'))->filters([
            __('Class') => $class?->name,
            __('Search') => $search ?: null,
            __('Paid') => $state === 'owing' ? __('Still owing') : ($state === 'settled' ? __('Paid in full') : null),
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        return view('admin.pta.levies.show', [
            'levy' => $levy, 'list' => $list, 'pupils' => $list->paginate($query), 'totals' => $totals, 'elsewhere' => $elsewhere,
            'classes' => $classes, 'class' => $class, 'state' => $state, 'search' => $search,
            'payments' => $levy->payments()->withTrashed()->with(['student', 'verifiedBy', 'takenBackBy', 'income.paymentAccount'])
                ->orderByDesc('id')->paginate(25, ['*'], 'payments_page')->withQueryString(),
            'currency' => SchoolSetting::current()?->money_name ?: 'FCFA',
        ]);
    }

    /** Pupils whose payments are under, or up to, the levy. Compared as numbers on every database. */
    private function comparePaid($query, $paid, string $sign, PtaLevy $levy)
    {
        return $query->whereRaw('('.$paid->toSql().') '.$sign.' CAST(? AS DECIMAL(12,2))', [...$paid->getBindings(), $levy->amount]);
    }

    public function update(Request $request, PtaLevy $levy)
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:9999999999'],
            'due_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $most = (float) $levy->payments()->received()->groupBy('student_id')->selectRaw('SUM(amount_paid) as paid')->get()->max('paid');
        if ((float) $validated['amount'] < $most) {
            return back()->withInput()->withErrors(['amount' => __('A pupil has already paid :amount for this levy, so it cannot be less than that.', ['amount' => format_amount($most)])]);
        }
        $levy->update($validated);

        return back()->with('success', __('PTA levy updated.'));
    }

    // ── Payments ────────────────────────────

    public function createPayment(Request $request, PtaLevy $levy, Student $student)
    {
        if ($refused = $this->refuse($levy, $student)) {
            return $refused;
        }
        $last = Income::whereIn('id', PtaLevyPayment::whereNotNull('income_id')->select('income_id'))->latest('id')->first();

        return view('admin.pta.levies.pay', [
            'levy' => $levy->load(['academicSession', 'form']), 'student' => $student,
            'enrollment' => $levy->pupils()->where('student_id', $student->id)->with('classSection')->first(),
            'paid' => $levy->received($student->id), 'left' => $levy->leftFor($student->id),
            'methods' => IncomeController::METHODS,
            'accounts' => PaymentAccount::active()->orderBy('title')->get(),
            'categories' => IncomeCategory::where('status', true)->orderBy('title')->get(),
            'last' => $last, 'maySchool' => $request->user()->can('income.create'),
            'currency' => SchoolSetting::current()?->money_name ?: 'FCFA',
        ]);
    }

    public function storePayment(Request $request, PtaLevy $levy, Student $student)
    {
        if ($refused = $this->refuse($levy, $student)) {
            return $refused;
        }
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'payment_method' => ['required', Rule::in(IncomeController::METHODS)],
            'reference' => ['nullable', 'string', 'max:120'],
            // Money in the school's cash box is the school's income: it takes the right to record one.
            'into' => ['required', Rule::in($request->user()->can('income.create') ? ['pta', 'school'] : ['pta'])],
            'payment_account_id' => ['nullable', 'required_if:into,school', 'exists:payment_accounts,id'],
            'category_id' => ['nullable', 'required_if:into,school', 'exists:income_categories,id'],
        ], [
            'into.required' => __('Say whether the PTA keeps this money or it goes into the school\'s accounts.'),
            'payment_account_id.required_if' => __('Choose the cash box or bank account the money goes into.'),
            'category_id.required_if' => __('Choose the kind of income this is for the school.'),
        ]);

        if ($validated['into'] === 'school') {
            \App\Support\MoneyPlace::check($validated['payment_method'], $validated['payment_account_id'], $request->boolean('place_checked'));
        }

        $payment = $this->money->record($levy, $student, $validated, $request->user());

        return redirect()->route('admin.pta.levies.show', $levy)
            ->with('success', __(':amount received from :name for the PTA. Receipt :receipt.', [
                'amount' => format_currency($payment->amount_paid), 'name' => $student->full_name, 'receipt' => $payment->receipt_ref,
            ]))
            ->with('pta_receipt', $payment->id);
    }

    /** The pupil is not asked for this levy: nothing is taken for it. */
    private function refuse(PtaLevy $levy, Student $student)
    {
        if ($levy->pupils()->where('student_id', $student->id)->exists()) {
            return null;
        }

        return redirect()->route('admin.pta.levies.show', $levy)
            ->with('error', __(':name is not asked for this levy: they are in another class, or no longer on the roll of that year.', ['name' => $student->full_name]));
    }

    public function destroyPayment(Request $request, PtaLevyPayment $payment)
    {
        abort_if($payment->income_id && ! $request->user()->can('income.delete'), 403);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']], [
            'reason.required' => __('Say why this payment is taken back: its receipt was given to someone.'),
        ]);

        $this->money->takeBack($payment, $validated['reason'], $request->user());

        return redirect()->route('admin.pta.levies.show', $payment->pta_levy_id)
            ->with('success', __('Receipt :receipt no longer counts. It stays on the list with your reason.', ['receipt' => $payment->receipt_ref]));
    }

    /** To print. One that was taken back prints as such. */
    public function receipt(int $payment)
    {
        $payment = PtaLevyPayment::withTrashed()->with(['levy.academicSession', 'levy.form', 'student', 'verifiedBy', 'takenBackBy'])->findOrFail($payment);
        $class = StudentEnrollment::where('student_id', $payment->student_id)->where('academic_session_id', $payment->levy->academic_session_id)
            ->latestOfYear()->with('classSection')->first()?->classSection;

        return view('admin.pta.levies.receipt', [
            'payment' => $payment, 'class' => $class, 'left' => $payment->levy->leftFor($payment->student_id),
            'currency' => SchoolSetting::current()?->money_name ?: 'FCFA',
        ]);
    }
}
