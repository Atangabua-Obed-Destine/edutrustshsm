<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PaymentAccount;
use App\Models\StaffLoan;
use App\Models\User;
use App\Services\StaffLoanService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use RuntimeException;

/** Staff loans and salary advances, repaid through payroll. */
class StaffLoanController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'staff-loan';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('staff-loan.view', ['index']),
            static::can('staff-loan.create', ['store']),
            static::can('staff-loan.cancel', ['cancel']),
        ];
    }

    public function index(Request $request)
    {
        $loans = StaffLoan::with(['user', 'paymentAccount'])
            ->when($request->user_id, fn ($q, $v) => $q->where('user_id', $v))
            ->latest('given_on')->latest('id')->get()
            ->map(function (StaffLoan $loan) {
                $loan->setAttribute('repaid_amount', $loan->repaid());
                $loan->setAttribute('state', match (true) {
                    $loan->status === StaffLoan::STATUS_CANCELLED => 'cancelled',
                    $loan->isRepaid() => 'repaid',
                    default => 'open',
                });

                return $loan;
            });

        return view('admin.hr.loans.index', [
            'loans' => $loans,
            'staff' => User::staff()->where('is_active', true)->orderBy('first_name')->get(),
            'paymentAccounts' => PaymentAccount::active()->orderBy('title')->get(),
        ]);
    }

    public function store(Request $request, StaffLoanService $service)
    {
        $validated = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'kind' => ['required', 'in:'.implode(',', array_keys(StaffLoan::KINDS))],
            'title' => ['nullable', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'min:1'],
            'instalment' => ['required', 'numeric', 'min:1', 'lte:amount'],
            'start_month' => ['required', 'date_format:Y-m'],
            'given_on' => ['required', 'date', 'before_or_equal:today'],
            'payment_account_id' => \App\Services\PaymentRecorder::accountRules(),
            'note' => ['nullable', 'string', 'max:500'],
        ], \App\Services\PaymentRecorder::paidFromMessages());
        \App\Support\ClosedMonth::refuseNew($validated['given_on']);

        try {
            $loan = $service->give(User::findOrFail($validated['user_id']), $validated);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        AuditLog::log('created', StaffLoan::class, $loan->id, null, $loan->toArray());

        return back()->with('success', __(':title of :amount given; repaid :instalment a month from the payslips.', [
            'title' => $loan->title, 'amount' => format_currency($loan->amount), 'instalment' => format_currency($loan->instalment),
        ]));
    }

    public function cancel(StaffLoan $staffLoan, StaffLoanService $service)
    {
        try {
            $service->cancel($staffLoan);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        AuditLog::log('cancelled', StaffLoan::class, $staffLoan->id, null, null);

        return back()->with('success', __('Loan cancelled and its payment reversed.'));
    }
}
