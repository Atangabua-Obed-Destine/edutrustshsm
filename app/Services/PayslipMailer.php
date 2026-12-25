<?php

namespace App\Services;

use App\Http\Controllers\Admin\PayrollController;
use App\Mail\PayslipMail;
use App\Models\Payroll;
use App\Models\SchoolSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails a paid payslip, PDF attached, to the member of staff. A failure is
 * reported back and never undoes the payment (paxhitestbed parity).
 */
class PayslipMailer
{
    /** @return true|string true when sent, otherwise the reason it was not */
    public function send(Payroll $payroll): true|string
    {
        $payroll->loadMissing('user');
        $email = $payroll->user?->email;

        if (! $payroll->isPaid()) {
            return __('Only a paid payslip is emailed.');
        }
        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return __(':name has no valid email address.', ['name' => $payroll->user?->full_name ?? '#'.$payroll->user_id]);
        }

        if ($why = \App\Support\SchoolMail::problem()) {
            return $why;
        }

        try {
            $pdf = app(PayrollController::class)->payslipPdf(collect([$payroll]))->output();
            Mail::to($email)->send(new PayslipMail($payroll, $pdf, SchoolSetting::current()?->school_name ?? config('app.name')));
        } catch (Throwable $e) {
            Log::warning('Payslip email failed', ['payroll' => $payroll->id, 'error' => $e->getMessage()]);

            return __('The payslip for :name could not be emailed: :error', ['name' => $payroll->user?->full_name, 'error' => \App\Support\Refusal::says($e)]);
        }

        $payroll->update(['payslip_emailed_at' => now()]);

        return true;
    }
}
