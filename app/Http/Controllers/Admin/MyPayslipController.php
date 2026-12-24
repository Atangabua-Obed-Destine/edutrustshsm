<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payroll;
use Illuminate\Http\Request;

/**
 * A member of staff's own paid payslips (when the school switches it on).
 * Nobody sees anyone else's: every query is the signed-in user's own.
 */
class MyPayslipController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(setting('payroll.staff_payslips_enabled', false), 404);

        return view('admin.hr.payroll.my-payslips', [
            'payrolls' => Payroll::where('user_id', $request->user()->id)->where('status', Payroll::STATUS_PAID)
                ->orderByDesc('salary_month')->get(),
        ]);
    }

    public function pdf(Request $request, Payroll $payroll)
    {
        abort_unless(setting('payroll.staff_payslips_enabled', false), 404);
        abort_unless((int) $payroll->user_id === (int) $request->user()->id && $payroll->isPaid(), 404);

        return app(PayrollController::class)->payslipPdf(collect([$payroll]))
            ->stream('payslip-'.$payroll->salary_month.'.pdf');
    }
}
