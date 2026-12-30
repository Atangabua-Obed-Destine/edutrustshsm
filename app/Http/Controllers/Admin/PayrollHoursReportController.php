<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\HourlyRate;
use App\Models\Payroll;
use App\Models\PayrollHourLine;
use App\Models\Subject;
use App\Models\User;
use App\Support\SchoolCsv;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;

/**
 * The hours paid through payroll: per member of staff, subject and month,
 * with the rate and where it came from. For checking claim forms against the
 * timetable, and for what each class costs in teaching paid by the hour.
 */
class PayrollHoursReportController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'payroll';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [static::can('payroll.report', ['index'])];
    }

    public function index(Request $request)
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m'],
            'to' => ['nullable', 'date_format:Y-m'],
            'staff' => ['nullable', 'integer'],
            'form' => ['nullable', 'integer'],
            'subject' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:all,paid,unpaid'],
        ]);
        $from = $request->input('from') ?: now()->startOfMonth()->subMonths(2)->format('Y-m');
        $to = $request->input('to') ?: now()->format('Y-m');
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $status = $request->input('status') ?: 'all';

        $lines = PayrollHourLine::with(['payroll.user', 'subject', 'form'])
            ->whereHas('payroll', fn ($q) => $q
                ->whereBetween('salary_month', [$from, $to])
                ->when($status !== 'all', fn ($q) => $q->where('status', $status === 'paid' ? Payroll::STATUS_PAID : Payroll::STATUS_UNPAID))
                ->when($request->input('staff'), fn ($q, $v) => $q->where('user_id', $v)))
            ->when($request->input('form'), fn ($q, $v) => $q->where('form_id', $v))
            ->when($request->input('subject'), fn ($q, $v) => $q->where('subject_id', $v))
            ->get()
            ->sortBy(fn ($l) => [$l->payroll->salary_month, $l->payroll->user?->full_name ?? '', $l->sort])
            ->values();

        if ($request->input('export') === 'csv') {
            return $this->csv($lines, $from, $to);
        }

        $hours = fn (Collection $g) => $g->filter(fn ($l) => $l->unit() === 'hour')->sum('quantity');

        return view('admin.hr.payroll.hours', [
            'lines' => $lines,
            'byStaff' => $lines->groupBy(fn ($l) => $l->payroll->user_id)->map(fn ($g) => (object) [
                'user' => $g->first()->payroll->user, 'hours' => $hours($g), 'amount' => $g->sum('amount'),
                'lines' => $g->count(), 'typed' => $g->where('rate_source', 'typed')->count(),
            ])->sortByDesc('amount')->values(),
            'bySubject' => $lines->groupBy(fn ($l) => $l->subject_id.'|'.$l->form_id)->map(fn ($g) => (object) [
                'subject' => $g->first()->subject, 'form' => $g->first()->form, 'hours' => $hours($g), 'amount' => $g->sum('amount'),
                'staff' => $g->pluck('payroll.user_id')->unique()->count(),
            ])->sortByDesc('amount')->values(),
            'from' => $from,
            'to' => $to,
            'status' => $status,
            'hours' => $hours($lines),
            'staff' => User::staff()->where(fn ($q) => $q->where('salary_type', 2)->orWhereIn('id', Payroll::whereHas('hourLines')->select('user_id')))
                ->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'other_names', 'staff_id']),
            'forms' => Form::forActiveSchoolLevels()->ordered()->get(['id', 'name']),
            'subjects' => Subject::orderBy('name')->get(['id', 'name']),
        ]);
    }

    private function csv(Collection $lines, string $from, string $to)
    {
        return response()->streamDownload(function () use ($lines) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            SchoolCsv::put($out, [
                __('Month'), __('Staff ID'), __('Staff'), __('For'), __('Subject'), __('Class'), __('Quantity'), __('Unit'), __('Rate'), __('Amount'),
                __('Rate from'), __('Rate on the card'), __('Note'), __('Claim form'), __('Status'),
            ]);
            foreach ($lines as $l) {
                SchoolCsv::put($out, [
                    $l->payroll->salary_month, $l->payroll->user?->staff_id, $l->payroll->user?->full_name,
                    HourlyRate::activityLabel($l->activity), $l->subject?->name, $l->form?->name,
                    // Raw numbers, so the spreadsheet can add them up.
                    $l->quantity, __(HourlyRate::UNITS[$l->unit()]['many']), $l->rate, $l->amount,
                    __(PayrollHourLine::SOURCES[$l->rate_source] ?? $l->rate_source), $l->card_rate, $l->note, $l->payroll->claim_reference,
                    $l->payroll->isPaid() ? __('Paid') : __('Unpaid'),
                ]);
            }
            fclose($out);
        }, 'hours-paid-'.$from.'-to-'.$to.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
