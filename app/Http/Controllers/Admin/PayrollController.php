<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AllowanceType;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\DeductionType;
use App\Models\Designation;
use App\Models\PaymentAccount;
use App\Models\Payroll;
use App\Models\User;
use App\Models\PaymentAccountTransaction;
use App\Services\PaymentAccountService;
use App\Services\PayrollAccountingService;
use App\Services\TaxCalculationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PayrollController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'payroll';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('payroll.view', ['index']),
            static::can('payroll.generate', ['generate', 'preview', 'store']),
            static::can('payroll.approve', ['approve']),
            static::can('payroll.pay', ['pay', 'bankFile', 'email']),
            static::can('payroll.unpay', ['unpay']),
            static::can('payroll.report', ['report', 'payslips']),
            static::can('payroll.view', ['payslip']),
            static::can('payroll.view', ['bulk']),
        ];
    }

    public function __construct(
        private TaxCalculationService $tax,
        private PayrollAccountingService $gl,
        private PaymentAccountService $accounts,
        private \App\Services\PayrollWriter $writer,
        private \App\Services\PayrollCalculator $calculator,
        private \App\Services\PayslipMailer $mailer,
    ) {
    }

    public function index(Request $request)
    {
        $month = (int) $request->input('month', now()->month);
        $year = (int) $request->input('year', now()->year);
        $salaryMonth = sprintf('%04d-%02d', $year, $month);

        $payrolls = Payroll::where('salary_month', $salaryMonth)->get()->keyBy('user_id');
        $existing = $payrolls->map->id;

        $staff = User::staff()
            ->when($request->salary_type, fn ($q, $v) => $q->where('salary_type', $v))
            ->when($request->department_id, fn ($q, $v) => $q->where('department_id', $v))
            ->when($request->designation_id, fn ($q, $v) => $q->where('designation_id', $v))
            // Staff paid by the hour may have no rate of their own: the rate card gives it.
            ->where(fn ($q) => $q->whereNotNull('basic_salary')->orWhere('salary_type', 2))
            // Someone who has left is listed for the months up to the one they
            // left in, and wherever a payslip of theirs is there to be seen.
            ->where(fn ($q) => $q->where('is_active', true)->orWhereDate('ending_date', '>=', $salaryMonth.'-01')->orWhereIn('id', $payrolls->keys()))
            ->orderBy('staff_id')->get();

        return view('admin.hr.payroll.index', [
            'staff' => $staff,
            'existing' => $existing,
            'payrolls' => $payrolls,
            'paymentAccounts' => $this->paymentAccounts(),
            'requireApproval' => (bool) setting('payroll.require_approval', false),
            'month' => $month,
            'year' => $year,
            'salaryMonth' => $salaryMonth,
            'departments' => Department::orderBy('name')->get(),
            'designations' => Designation::orderBy('title')->get(),
            'salaryExpenses' => app(\App\Services\SalaryOverlap::class)->salaryExpensesNear($salaryMonth),
        ]);
    }

    /** The generate screen: compute the payslip (server-side) and preview. */
    public function generate(Request $request, User $staff)
    {
        $month = (int) $request->input('month', now()->month);
        $year = (int) $request->input('year', now()->year);
        $salaryMonth = sprintf('%04d-%02d', $year, $month);
        // The last day of the month, or today while the month still runs or once
        // it is closed: a salary is not paid on a day to come (refused below).
        $payDate = Carbon::create($year, $month)->endOfMonth()->toDateString();
        if ($payDate > now()->toDateString() || \App\Support\ClosedMonth::of($payDate)) {
            $payDate = now()->toDateString();
        }

        $existing = Payroll::with('details')->where('user_id', $staff->id)->where('salary_month', $salaryMonth)->first();
        // A paid payslip is history: the screen shows what was paid, not what
        // today's rates would give. An unpaid one is worked out again, and the
        // screen says so when that is no longer what was saved.
        $paid = (bool) $existing?->isPaid();
        $typed = ! $paid && old('salary_month') === $salaryMonth;

        $starting = $this->writer->startingLines($staff, $salaryMonth, $existing);
        // What was typed before a save that was refused comes back as typed.
        if ($typed) {
            $starting = ['allowances' => array_values((array) old('allowances', [])), 'deductions' => array_values((array) old('deductions', [])), 'bonus' => (float) old('bonus', 0)];
        }
        $typedHours = $typed && old('hours_posted') ? array_values((array) old('hours', [])) : null;
        $preview = $this->calculator->calculate($staff, $salaryMonth, $starting['allowances'], $starting['deductions'], $starting['bonus'], $existing?->id, $typedHours);
        if ($paid) {
            $preview = $this->storedFigures($existing) + $preview;
        }

        return view('admin.hr.payroll.generate', [
            'staff' => $staff,
            'month' => $month,
            'year' => $year,
            'salaryMonth' => $salaryMonth,
            'payDate' => $payDate,
            'existing' => $existing,
            'paid' => $paid,
            'savedDiffers' => $existing && ! $paid && $this->savedDiffers($existing),
            'starting' => $starting,
            'startingRows' => array_merge(
                array_map(fn ($l) => ['title' => $l['title'] ?? '', 'amount' => (float) ($l['amount'] ?? 0), 'allow' => true, 'loan' => null], $starting['allowances']),
                array_map(fn ($l) => ['title' => $l['title'] ?? '', 'amount' => (float) ($l['amount'] ?? 0), 'allow' => false, 'loan' => $l['staff_loan_id'] ?? null], $starting['deductions']),
            ),
            'preview' => $preview,
            'hourRows' => $this->hourRows($typedHours, $preview, (int) $staff->salary_type === 2),
            'claimReference' => old('claim_reference', $existing?->claim_reference),
            'taxBreakdown' => ['employee_tax' => $preview['tax'], 'employer_tax' => $preview['employer_tax'], 'lines' => $preview['tax_lines']],
            'allowanceTypes' => AllowanceType::where('status', true)->orderBy('title')->get(),
            'deductionTypes' => DeductionType::where('status', true)->orderBy('title')->get(),
            'paymentAccounts' => $this->paymentAccounts(),
            'requireApproval' => (bool) setting('payroll.require_approval', false),
            'salaryExpenses' => app(\App\Services\SalaryOverlap::class)->salaryExpensesNear($salaryMonth),
        ] + $this->hourOptions($staff, $preview['hour_rows']));
    }

    /**
     * The figures of a payslip as its lines are being typed. The screen asks
     * here instead of working the tax out in the browser, so there is one
     * tax engine and the page cannot show a figure that saving would refuse.
     */
    public function preview(Request $request, User $staff)
    {
        $data = $request->validate(['salary_month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $rows = fn (string $name) => array_values(array_filter((array) $request->input($name, []), 'is_array'));

        return response()->json($this->calculator->calculate(
            $staff, $data['salary_month'], $rows('allowances'), $rows('deductions'), (float) $request->input('bonus', 0),
            Payroll::where('user_id', $staff->id)->where('salary_month', $data['salary_month'])->value('id'),
            $request->has('hours_posted') ? array_filter((array) $request->input('hours', []), 'is_array') : null,
        ));
    }

    public function store(Request $request, User $staff)
    {
        $validated = $request->validate([
            'salary_month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'bonus' => ['nullable', 'numeric', 'min:0'],
            'allowances' => ['nullable', 'array'],
            'allowances.*.title' => ['required_with:allowances', 'string', 'max:255'],
            'allowances.*.amount' => ['required_with:allowances', 'numeric', 'min:0'],
            'deductions' => ['nullable', 'array'],
            'deductions.*.title' => ['nullable', 'string', 'max:255'],
            'deductions.*.amount' => ['required_with:deductions', 'numeric', 'min:0'],
            'deductions.*.staff_loan_id' => ['nullable', 'integer'],
            // The hours are checked line by line by PayrollHours, which says which line is wrong.
            'hours' => ['nullable', 'array'],
            'hours.*' => ['array'],
            'claim_reference' => ['nullable', 'string', 'max:100'],
            'shown' => ['nullable', 'array'],
            'shown.*' => ['nullable', 'numeric'],
        ]);
        $input = \Illuminate\Support\Arr::except($validated, ['shown', 'hours', 'claim_reference']);
        // A form without the hours section leaves the hours as they are.
        if ($request->has('hours_posted')) {
            $input['hours'] = $validated['hours'] ?? [];
            $input['claim_reference'] = $validated['claim_reference'] ?? null;
        }

        // Every figure is computed here, never taken from the page. What the
        // page showed is only compared: a page left open while a rate or the
        // staff record changed is refused, not quietly saved with another pay.
        try {
            $payroll = DB::transaction(function () use ($staff, $validated, $input) {
                $payroll = $this->writer->save($staff, $validated['salary_month'], $input);
                $this->refuseIfTheScreenSaidOtherwise($payroll, $validated['shown'] ?? []);

                return $payroll;
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        AuditLog::log('generated', Payroll::class, $payroll->id, null, $payroll->toArray());

        return redirect()->route('admin.payroll.generate', ['staff' => $staff->id, 'month' => (int) substr($validated['salary_month'], 5), 'year' => (int) substr($validated['salary_month'], 0, 4)])
            ->with('success', __('Payroll saved.'));
    }

    /** @throws RuntimeException */
    private function refuseIfTheScreenSaidOtherwise(Payroll $payroll, array $shown): void
    {
        $labels = ['total_earning' => __('Earning'), 'gross_salary' => __('Gross Salary'), 'tax' => __('Employee Tax'), 'net_salary' => __('Net Salary')];
        $differ = [];
        foreach ($labels as $field => $label) {
            // The page rounds to the franc; anything beyond that is another figure.
            if (isset($shown[$field]) && abs((float) $shown[$field] - (float) $payroll->{$field}) > 2) {
                $differ[] = __(':label: the page showed :shown, the correct figure is :right', [
                    'label' => $label, 'shown' => format_amount($shown[$field]), 'right' => format_amount($payroll->{$field}),
                ]);
            }
        }
        if ($differ !== []) {
            throw new RuntimeException(__('Not saved: a rate or the staff record changed while this page was open. Check the figures below and save again.').' '.implode('; ', $differ).'.');
        }
    }

    /**
     * The hour rows the screen opens with: as typed when a save was refused,
     * else as they came in; a blank one for staff paid by the hour with none yet.
     */
    private function hourRows(?array $typed, array $preview, bool $hourly): array
    {
        $plain = fn ($v) => $v === null || $v === '' ? '' : \App\Models\HourlyRate::plain($v);
        $rows = $typed ?? array_map(fn ($r) => ['quantity' => $plain($r['quantity']), 'rate' => $plain($r['rate'])] + $r, $preview['hour_rows']);

        return $rows === [] && $hourly ? [['activity' => 'lesson']] : array_values($rows);
    }

    /**
     * Whether a saved, unpaid payslip is no longer what the screen works out:
     * a rate, the staff record or a tax changed after it was saved. Approve and
     * Pay act on the saved figures, so whoever approves is told first. Only the
     * payslip's own lines count: a loan instalment left off this month, or of a
     * loan given since, is proposed on the screen but changes nothing saved.
     */
    private function savedDiffers(Payroll $payroll): bool
    {
        if (! $payroll->user) {
            return false;
        }
        $lines = $this->writer->startingLines($payroll->user, $payroll->salary_month, $payroll);
        $own = $payroll->details->pluck('staff_loan_id')->filter()->all();
        $deductions = array_values(array_filter($lines['deductions'], fn ($d) => empty($d['staff_loan_id']) || in_array($d['staff_loan_id'], $own)));
        $now = $this->calculator->calculate($payroll->user, $payroll->salary_month, $lines['allowances'], $deductions, $lines['bonus'], $payroll->id);
        foreach (['total_earning', 'tax', 'net_salary'] as $field) {
            // The page rounds to the franc; anything beyond that is another figure.
            if (abs((float) $now[$field] - (float) $payroll->{$field}) > 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * The figures a paid payslip was paid with, in the shape the screen reads
     * (PayrollCalculator's): its own hours, rates and tax lines.
     *
     * @return array<string, mixed>
     */
    private function storedFigures(Payroll $payroll): array
    {
        $figures = [];
        foreach (['total_earning', 'total_allowance', 'bonus', 'total_deduction', 'gross_salary', 'tax', 'employer_tax', 'net_salary', 'total_cost'] as $field) {
            $figures[$field] = round((float) $payroll->{$field}, 2);
        }
        $taxable = round((float) ($payroll->taxable_salary ?? $payroll->gross_salary), 2);

        return $figures + [
            'salary_type' => (int) ($payroll->salary_type ?? 1),
            'taxable_salary' => $taxable,
            'hourly_untaxed' => (int) $payroll->salary_type === 2 && $taxable <= 0 && $figures['tax'] <= 0,
            'paid_days' => $payroll->paid_days,
            'period_days' => $payroll->period_days,
            'hours_worked' => $payroll->hours_worked,
            'hours_amount' => round((float) $payroll->hourLines->sum('amount'), 2),
            'hour_lines' => $payroll->hourLines->values()->map(fn ($l, $i) => [
                'row' => $i, 'amount' => $l->amount, 'card_rate' => $l->rate,
                'rate_label' => __(\App\Models\PayrollHourLine::SOURCES[$l->rate_source] ?? 'Rate card'),
            ])->all(),
            'tax_lines' => $payroll->taxLines->map(fn ($l) => ['title' => $l->label, 'employee' => (float) $l->employee_amount, 'employer' => (float) $l->employer_amount])->all(),
            'problems' => [],
            'notes' => [],
        ];
    }

    /**
     * What the hours section offers: what hours can be for, the subjects (the
     * ones this person teaches first), and the classes each subject is taught in.
     */
    private function hourOptions(User $staff, array $rows): array
    {
        $own = \App\Models\TimetableEntry::where('teacher_id', $staff->id)->distinct()->pluck('subject_id')
            ->merge(\App\Models\TeacherSubjectAssignment::where('user_id', $staff->id)->distinct()->pluck('subject_id'))->unique();
        $subjects = \App\Models\Subject::where(fn ($q) => $q->where(fn ($s) => $s->where('is_active', true)->where(fn ($l) => $l->whereNull('school_level')->orWhereIn('school_level', \App\Support\LevelContext::options())))
                ->orWhereIn('id', array_filter(array_column($rows, 'subject_id'))))
            ->orderBy('name')->get(['id', 'name', 'code']);
        [$theirs, $others] = $subjects->partition(fn ($s) => $own->contains($s->id));

        return [
            'hourActivities' => \App\Models\HourlyRate::ACTIVITIES,
            'hourSubjects' => ['own' => $theirs->values(), 'other' => $others->values()],
            'hourForms' => \App\Models\Form::where(fn ($q) => $q->where(fn ($f) => $f->active()->forActiveSchoolLevels())->orWhereIn('id', array_filter(array_column($rows, 'form_id'))))
                ->ordered()->get(['id', 'name']),
            'hourSubjectForms' => DB::table('form_subject')->get(['form_id', 'subject_id'])->groupBy('subject_id')
                ->map(fn ($rows) => $rows->pluck('form_id')->unique()->values()),
        ];
    }

    /** A second person confirms the figures before the salary can be paid (when the school asks for it). */
    public function approve(Request $request, Payroll $payroll)
    {
        if ($payroll->isPaid()) {
            return back()->with('error', __('This payroll has already been paid.'));
        }
        // Approval is the second pair of eyes: never one's own payslip.
        if ($payroll->user_id === auth()->id()) {
            return back()->with('error', __('You cannot approve your own payslip. Someone else must.'));
        }
        // A rise meant for later months does not make last month's payslip
        // wrong: seen on its own screen, it may be approved as it was saved.
        if (! $request->boolean('as_saved') && $this->savedDiffers($payroll)) {
            return back()->with('error', __('Not approved: a rate or the staff record has changed since this payslip was saved with a net of :net. Open the payslip and check the figures, then save it again or approve it as it was saved.', ['net' => format_amount($payroll->net_salary)]));
        }
        $payroll->update(['approved_by' => auth()->id(), 'approved_at' => now()]);
        AuditLog::log('approved', Payroll::class, $payroll->id, null, null);

        return back()->with('success', __('Payslip approved.'));
    }

    public function pay(Request $request, Payroll $payroll)
    {
        $validated = $request->validate([
            'payment_method' => ['required', 'string'],
            'payment_account_id' => \App\Services\PaymentRecorder::accountRules(),
            'bank_account_id' => ['nullable', 'exists:staff_bank_accounts,id'],
            'pay_date' => ['required', 'date', 'before_or_equal:today'],
            'salary_expense_ok' => ['nullable', 'boolean'],
        ], \App\Services\PaymentRecorder::paidFromMessages());
        \App\Support\ClosedMonth::refuseNew($validated['pay_date']);

        try {
            $payroll = $this->payOne($payroll, $validated);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        $message = __('Payroll paid and posted to the ledger.');
        if (setting('payroll.email_payslip_on_pay', false)) {
            $sent = $this->mailer->send($payroll);
            $message .= ' '.($sent === true ? __('The payslip was emailed.') : $sent);
        }

        return back()->with('success', $message);
    }

    /**
     * Pay one payslip: the cash leaves its account and the entry is posted,
     * together or not at all.
     *
     * @param  array{payment_method: string, payment_account_id?: ?int, bank_account_id?: ?int, pay_date: string}  $data
     *
     * @throws RuntimeException
     */
    public function payOne(Payroll $payroll, array $data): Payroll
    {
        DB::transaction(function () use (&$payroll, $data) {
            // Re-read under a lock: a double-click must not pay twice.
            $payroll = Payroll::lockForUpdate()->findOrFail($payroll->id);
            if ($payroll->isPaid()) {
                throw new RuntimeException(__('This payroll has already been paid.'));
            }
            if (setting('payroll.require_approval', false) && ! $payroll->isApproved()) {
                throw new RuntimeException(__('This payslip must be approved before it is paid.'));
            }
            if (! empty($data['bank_account_id']) && ! $payroll->user?->bankAccounts()->whereKey($data['bank_account_id'])->exists()) {
                throw new RuntimeException(__('That bank account does not belong to this member of staff.'));
            }
            // The same salaries may already be in the books as an expense
            // (paxhitestbed round 4, point 10): say which, and go on only
            // once someone has checked.
            $overlap = app(\App\Services\SalaryOverlap::class);
            $expenses = $overlap->salaryExpensesNear($payroll->salary_month);
            if ($expenses->isNotEmpty() && empty($data['salary_expense_ok'])) {
                throw new RuntimeException(__('Salaries are already recorded as an expense in this month or the next: :list. Paying this payslip too would count them twice. Tick that you checked they are not these salaries.', [
                    'list' => $overlap->describe($expenses),
                ]));
            }

            $payroll->update([
                'payment_method' => $data['payment_method'],
                'payment_account_id' => $data['payment_account_id'] ?? null,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'pay_date' => $data['pay_date'],
                'status' => Payroll::STATUS_PAID,
            ]);

            // Money actually leaves the chosen account. Without this the GL
            // recorded the outflow but the treasury balance never moved, so
            // cash overstated by the full payroll every month.
            if ($payroll->payment_account_id) {
                $account = PaymentAccount::findOrFail($payroll->payment_account_id);
                $this->accounts->debit($account, $payroll->net_salary, [
                    'reference_type' => PaymentAccountTransaction::REF_PAYROLL,
                    'reference_id' => $payroll->id,
                    'transaction_date' => $payroll->pay_date,
                    'description' => __('Salary payment').' - '.$payroll->salary_month
                        .' - '.($payroll->user?->full_name ?? ''),
                ]);
            }

            // Post to the OHADA ledger.
            $this->gl->createPayrollJournalEntry($payroll);
        });

        // Paying one's own payslip is allowed (one bursar often runs the whole
        // payroll), but it is marked so it can be found (paxhitestbed round 4).
        AuditLog::log($payroll->user_id === auth()->id() ? 'paid_own_payslip' : 'paid', Payroll::class, $payroll->id, null, null);

        return $payroll;
    }

    /**
     * Generate, approve or pay a whole month for the staff ticked, one person
     * at a time: one failure is reported and the rest carry on.
     */
    public function bulk(Request $request)
    {
        $validated = $request->validate([
            'action' => ['required', 'in:generate,approve,pay'],
            'salary_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'users' => ['required', 'array', 'min:1'],
            'users.*' => ['integer'],
            'payment_method' => ['required_if:action,pay', 'nullable', 'string'],
            'payment_account_id' => $request->input('action') === 'pay' ? \App\Services\PaymentRecorder::accountRules() : ['nullable'],
            'pay_date' => ['required_if:action,pay', 'nullable', 'date', 'before_or_equal:today'],
            'salary_expense_ok' => ['nullable', 'boolean'],
        ], \App\Services\PaymentRecorder::paidFromMessages());
        if ($validated['action'] === 'pay') {
            \App\Support\ClosedMonth::refuseNew($validated['pay_date']);
        }
        $user = $request->user();
        $needed = ['generate' => 'payroll.generate', 'approve' => 'payroll.approve', 'pay' => 'payroll.pay'][$validated['action']];
        abort_unless($user->can($needed), 403);

        $month = $validated['salary_month'];
        $done = [];
        $skipped = [];
        $notes = [];
        foreach (User::staff()->whereIn('id', $validated['users'])->orderBy('staff_id')->get() as $staff) {
            $label = $staff->full_name.($staff->staff_id ? ' ('.$staff->staff_id.')' : '');
            $payroll = Payroll::where('user_id', $staff->id)->where('salary_month', $month)->first();
            try {
                match ($validated['action']) {
                    'generate' => match (true) {
                        (bool) $payroll => throw new RuntimeException($payroll->isPaid() ? __('already paid') : __('already generated')),
                        // Hours in the register that a salary would leave unpaid are for a person to decide.
                        ($left = $this->calculator->registerHoursASalaryLeavesOut($staff, $month)) !== null => throw new RuntimeException($left.' '.__('Make this payslip from its own screen.')),
                        default => $this->writer->save($staff, $month, $this->writer->startingLines($staff, $month)),
                    },
                    'approve' => match (true) {
                        ! $payroll => throw new RuntimeException(__('not generated')),
                        $payroll->isPaid() => throw new RuntimeException(__('already paid')),
                        $payroll->user_id === $user->id => throw new RuntimeException(__('your own payslip: someone else must approve it')),
                        $this->savedDiffers($payroll) => throw new RuntimeException(__('a rate or the staff record has changed since it was saved: open it, then save it again or approve it as it was saved')),
                        default => $payroll->update(['approved_by' => $user->id, 'approved_at' => now()]),
                    },
                    'pay' => $payroll
                        ? $this->payOne($payroll, [
                            'payment_method' => $validated['payment_method'],
                            'payment_account_id' => $validated['payment_account_id'] ?? null,
                            // The account marked default, else the newest.
                            'bank_account_id' => $staff->bankAccounts()->orderByDesc('is_default')->orderByDesc('id')->value('id'),
                            'pay_date' => $validated['pay_date'],
                            'salary_expense_ok' => $validated['salary_expense_ok'] ?? false,
                        ])
                        : throw new RuntimeException(__('not generated')),
                };
                $done[] = $label;
                // What the single screen would have shown in amber (too many hours, hours from the register).
                foreach ($validated['action'] === 'generate' ? $this->writer->notes : [] as $note) {
                    $notes[] = $label.': '.$note;
                }
                if ($validated['action'] === 'pay' && setting('payroll.email_payslip_on_pay', false)) {
                    $sent = $this->mailer->send($payroll->fresh());
                    if ($sent !== true) {
                        $skipped[] = $label.': '.$sent;
                    }
                }
            } catch (RuntimeException $e) {
                $skipped[] = $label.': '.\App\Support\Refusal::says($e);
            }
        }

        AuditLog::log('bulk_'.$validated['action'], Payroll::class, null, null, ['month' => $month, 'done' => count($done), 'skipped' => count($skipped)]);

        return back()->with('payroll_bulk_result', ['action' => $validated['action'], 'done' => $done, 'skipped' => $skipped, 'notes' => $notes])
            ->with('success', trans_choice(':count payslip done.|:count payslips done.', count($done), ['count' => count($done)]));
    }

    /** The file the bank needs to pay the month's salaries by transfer. */
    public function bankFile(Request $request, \App\Services\PayrollBankFile $file)
    {
        $validated = $request->validate([
            'salary_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'which' => ['nullable', 'in:unpaid,paid,all'],
        ]);
        $result = $file->build($validated['salary_month'], $validated['which'] ?? 'unpaid');

        if ($result['rows'] === 0) {
            return back()->with('error', __('No payslip with a bank account to pay for :month.', ['month' => $validated['salary_month']]));
        }

        return response($result['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="salaries-'.$validated['salary_month'].'.csv"',
            'X-Payroll-Rows' => (string) $result['rows'],
            'X-Payroll-Missing' => implode('; ', $result['missing']),
        ]);
    }

    /** Email one paid payslip to its member of staff. */
    public function email(Payroll $payroll)
    {
        $sent = $this->mailer->send($payroll);

        return $sent === true
            ? back()->with('success', __('The payslip was emailed to :email.', ['email' => $payroll->user?->email]))
            : back()->with('error', $sent);
    }

    public function unpay(Payroll $payroll)
    {
        // Worked out while the salary is still paid: what it owed each authority.
        $paidOver = $this->taxAlreadyPaidOver($payroll);

        try {
            DB::transaction(function () use (&$payroll) {
                $payroll = Payroll::lockForUpdate()->findOrFail($payroll->id);
                if (! $payroll->isPaid()) {
                    throw new RuntimeException(__('This payroll is not marked as paid.'));
                }
                \App\Support\ClosedMonth::keep($payroll->pay_date);

                $this->gl->reversePayrollJournalEntry($payroll);

                // Put the cash back in the account it left.
                $this->accounts->reverseFor(PaymentAccountTransaction::REF_PAYROLL, $payroll->id);

                $payroll->update(['status' => Payroll::STATUS_UNPAID, 'pay_date' => null]);
            });
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        AuditLog::log('unpaid', Payroll::class, $payroll->id, null, null);

        return back()->with('success', __('Payroll un-paid and reversed in the ledger.'))
            // Shown in the review before confirming, and after.
            ->with($paidOver ? ['warning' => $paidOver] : []);
    }

    /**
     * When the tax and social charges of this salary's month were already
     * paid over, un-paying it leaves them paid in excess: said, not refused.
     */
    private function taxAlreadyPaidOver(Payroll $payroll): ?string
    {
        if (! $payroll->isPaid() || ! $payroll->salary_month) {
            return null;
        }
        $split = $this->gl->authoritySplit($payroll);
        $remitted = \App\Models\TaxRemittance::live()->where('salary_month', $payroll->salary_month)
            ->whereIn('liability_account_id', array_keys($split))->with('liabilityAccount')->get();
        if ($remitted->isEmpty()) {
            return null;
        }
        $accounts = $remitted->pluck('liabilityAccount')->filter()->unique('id');
        $amount = $accounts->sum(fn ($a) => ($split[$a->id]['employee'] ?? 0) + ($split[$a->id]['employer'] ?? 0));

        return __('The tax and social charges of :month were already paid over (:accounts). Un-paying this salary leaves :amount of that paid in excess. Void the payment over first if it was for this salary, or keep it as paid in advance.', [
            'month' => $payroll->salary_month,
            'accounts' => $accounts->map(fn ($a) => $a->account_code.' '.$a->account_name)->implode(', '),
            'amount' => format_amount($amount, true),
        ]);
    }

    public function report(Request $request)
    {
        $month = (int) $request->input('month', now()->month);
        $year = (int) $request->input('year', now()->year);
        $salaryMonth = sprintf('%04d-%02d', $year, $month);

        $payrolls = Payroll::with(['user', 'hourLines'])
            ->where('salary_month', $salaryMonth)
            ->when($request->department_id, fn ($q, $v) => $q->whereHas('user', fn ($u) => $u->where('department_id', $v)))
            ->when($request->salary_type, fn ($q, $v) => $q->where('salary_type', $v))
            ->get();

        return view('admin.hr.payroll.report', compact('payrolls', 'month', 'year', 'salaryMonth'));
    }

    /** One payslip as a PDF. */
    public function payslip(Payroll $payroll)
    {
        return $this->payslipPdf(collect([$payroll]))
            ->stream('payslip-'.$payroll->salary_month.'-'.(str($payroll->user?->staff_id)->replace('/', '-')->slug()->value() ?: $payroll->id).'.pdf');
    }

    /** Every payslip for a month, one page each, for printing in one go. */
    public function payslips(Request $request)
    {
        $month = (int) $request->input('month', now()->month);
        $year = (int) $request->input('year', now()->year);
        $salaryMonth = sprintf('%04d-%02d', $year, $month);

        $payrolls = Payroll::where('salary_month', $salaryMonth)->get();

        if ($payrolls->isEmpty()) {
            return back()->with('error', __('No payroll has been generated for this month.'));
        }

        return $this->payslipPdf($payrolls)->stream('payslips-'.$salaryMonth.'.pdf');
    }

    /**
     * What each payslip shows.
     *
     * The itemised taxes are recomputed with the same engine that set the
     * totals. If the tax rules have changed since the payroll was generated the
     * recomputed lines would no longer add up to what was actually withheld, so
     * the payslip then shows the stored totals and says why, rather than
     * printing a breakdown that contradicts its own bottom line.
     *
     * @param  \Illuminate\Support\Collection<int, Payroll>  $payrolls
     * @return \Illuminate\Support\Collection<int, object{payroll: Payroll, taxLines: array, itemised: bool}>
     */
    public function slipsFor($payrolls)
    {
        // Accept any collection: a single payslip arrives as a plain one, and
        // only an Eloquent collection can eager-load its relations.
        $payrolls = new \Illuminate\Database\Eloquent\Collection($payrolls->all());
        $payrolls->load(['user.department', 'user.designation', 'details', 'bankAccount', 'hourLines.subject', 'hourLines.form']);

        $payrolls->load('taxLines');

        $slips = $payrolls->sortBy(fn ($p) => $p->user?->staff_id)->values()->map(function (Payroll $payroll) {
            // The tax lines saved with the payslip are what was withheld.
            if ($payroll->taxLines->isNotEmpty()) {
                return (object) [
                    'payroll' => $payroll,
                    'taxLines' => $payroll->taxLines->map(fn ($l) => ['title' => $l->label, 'employee' => (float) $l->employee_amount, 'employer' => (float) $l->employer_amount])->all(),
                    'itemised' => true,
                ];
            }

            // Nothing was withheld: staff paid by the hour whom the school leaves
            // untaxed. No recomputing, and no note that the rules have changed.
            if ($payroll->taxable_salary !== null && (float) $payroll->taxable_salary <= 0 && (float) $payroll->tax + (float) $payroll->employer_tax <= 0) {
                return (object) ['payroll' => $payroll, 'taxLines' => [], 'itemised' => true];
            }

            $asOf = Carbon::parse($payroll->salary_month.'-01')->endOfMonth()->toDateString();
            $breakdown = $payroll->user
                ? $this->tax->calculate((float) ($payroll->taxable_salary ?? $payroll->gross_salary), $asOf, $payroll->user)
                : null;

            $matches = $breakdown
                && abs($breakdown['employee_tax'] - (float) $payroll->tax) < 1
                && abs($breakdown['employer_tax'] - (float) $payroll->employer_tax) < 1;

            return (object) [
                'payroll' => $payroll,
                'taxLines' => $matches ? $breakdown['lines'] : [],
                'itemised' => $matches,
            ];
        });

        return $slips;
    }

    /** @param  \Illuminate\Support\Collection<int, Payroll>  $payrolls */
    public function payslipPdf($payrolls)
    {
        return Pdf::loadView('admin.hr.payroll.payslip', [
            'slips' => $this->slipsFor($payrolls),
            'school' => \App\Models\SchoolSetting::current(),
            'currency' => \App\Models\SchoolSetting::current()?->money_name ?? 'FCFA',
        ])->setPaper('a4', 'portrait');
    }

    private function paymentAccounts()
    {
        return PaymentAccount::active()->orderBy('title')->get();
    }
}
