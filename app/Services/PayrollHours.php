<?php

namespace App\Services;

use App\Models\Form;
use App\Models\HourlyRate;
use App\Models\Payroll;
use App\Models\PayrollHourLine;
use App\Models\StaffHourlyAttendance;
use App\Models\Subject;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The hours a payslip pays, checked and priced (paxhitestbed's flow): typed
 * from the signed claim form, or proposed from the register of lessons.
 */
class PayrollHours
{
    /** More hours than there are in a month. */
    private const MONTH = 744;

    /**
     * The hour lines of a payslip.
     *
     * Each line is a quantity (hours, scripts marked...) of one activity, for
     * a subject and a class if there is one, at a rate. A rate typed on the
     * line is used as it is; otherwise HourlyRateResolver finds one. Blank
     * rows are dropped. Anything else that is wrong is a problem that stops
     * the payslip, said in words that point at the line.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @param  array<int, string>  $problems
     * @param  array<int, string>  $notes
     * @return array{lines: array<int, array<string, mixed>>, hours: float, invalid: bool}
     */
    public function price(User $staff, CarbonInterface $month, array $rows, array &$problems, array &$notes): array
    {
        $resolver = app(HourlyRateResolver::class);
        $lines = [];
        $invalid = false;
        $seen = [];
        $number = 0;

        foreach ($rows as $key => $row) {
            $number++;
            $row = (array) $row;
            $subjectId = (int) ($row['subject_id'] ?? 0) ?: null;
            $formId = (int) ($row['form_id'] ?? 0) ?: null;
            $activity = trim((string) ($row['activity'] ?? '')) ?: 'lesson';
            $quantity = HourlyRate::typed($row['quantity'] ?? '');
            $typed = HourlyRate::typed($row['rate'] ?? '', money: true);
            $note = mb_substr(trim((string) ($row['note'] ?? '')), 0, 255) ?: null;

            // A row with nothing typed in it is a row the form left blank.
            if ($quantity === null && $typed === null && ! $subjectId && ! $note) {
                continue;
            }

            $where = __('Hours line :n', ['n' => $number]);
            $refuse = function (string $why) use (&$problems, &$invalid, $where) {
                $problems[] = $where.': '.$why;
                $invalid = true;
            };

            if (! isset(HourlyRate::ACTIVITIES[$activity])) {
                $refuse(__('choose what the hours were for.'));

                continue;
            }
            $unit = HourlyRate::unitOf($activity);
            if ($quantity === null || $quantity === false || $quantity <= 0) {
                $refuse(__('enter the number of :units, more than 0.', ['units' => __(HourlyRate::UNITS[$unit]['many'])]));

                continue;
            }
            if ($unit === 'hour' && $quantity > self::MONTH) {
                $refuse(__(':q hours is more than there are in a month.', ['q' => HourlyRate::plain($quantity)]));

                continue;
            }
            if ($quantity > 100000) {
                $refuse(__(':q is too many.', ['q' => HourlyRate::plain($quantity)]));

                continue;
            }
            $quantity = round($quantity, 2);

            $subject = $subjectId ? Subject::find($subjectId) : null;
            if ($subjectId && ! $subject) {
                $refuse(__('the subject chosen no longer exists.'));

                continue;
            }
            $form = $formId ? Form::find($formId) : null;
            if ($formId && ! $form) {
                $refuse(__('the class chosen no longer exists.'));

                continue;
            }
            if ($typed === false || ($typed !== null && $typed <= 0)) {
                $refuse(__('the rate must be an amount more than 0.'));

                continue;
            }

            $found = $resolver->resolve($staff, $formId, $activity, $month);
            if ($typed !== null) {
                $rate = round($typed, 2);
                $source = $found['rate'] !== null && abs($found['rate'] - $rate) < 0.005 ? $found['source'] : 'typed';
            } elseif ($found['rate'] !== null) {
                $rate = $found['rate'];
                $source = $found['source'];
            } else {
                $refuse(__('no rate applies to it. Type the rate on the line, or add one to the hourly rate card.'));

                continue;
            }

            $label = PayrollHourLine::describe($activity, $subject, $form);
            if ($source === 'typed' && $found['rate'] !== null) {
                $notes[] = __(':line: the rate typed (:typed) differs from the rate that applies (:found, :from).', [
                    'line' => $label, 'typed' => format_amount($rate), 'found' => format_amount($found['rate']), 'from' => $found['label'],
                ]);
            }
            if ($subject && $form && ! DB::table('form_subject')->where('form_id', $form->id)->where('subject_id', $subject->id)->exists()) {
                $notes[] = __(':line: :subject is not on the subject list of :class.', ['line' => $where, 'subject' => $subject->name, 'class' => $form->name]);
            }
            $same = $subjectId.'|'.$formId.'|'.$activity;
            if ($subjectId && isset($seen[$same])) {
                $notes[] = __(':line appears more than once. Check the claim form was not entered twice.', ['line' => $label]);
            }
            $seen[$same] = true;

            $lines[] = [
                'row' => $key,
                'subject_id' => $subjectId,
                'form_id' => $formId,
                'activity' => $activity,
                'unit' => $unit,
                'quantity' => $quantity,
                'rate' => $rate,
                'amount' => round($quantity * $rate, 2),
                'rate_source' => $source,
                'hourly_rate_id' => $source === 'card' ? $found['rule']?->id : null,
                'card_rate' => $found['rate'],
                'rate_label' => $source === 'typed' ? __('Typed on the payslip') : $found['label'],
                'note' => $note,
                'label' => $label,
            ];
        }

        $hours = round(array_sum(array_map(fn ($l) => $l['unit'] === 'hour' ? $l['quantity'] : 0, $lines)), 2);
        $limit = (int) setting('payroll.hours_warning_threshold', 120);
        if ($limit > 0 && $hours > $limit) {
            $notes[] = __(':hours hours is more than the :limit a month set in the payroll settings. Check the claim form.', ['hours' => HourlyRate::plain($hours), 'limit' => $limit]);
        }

        return ['lines' => $lines, 'hours' => $hours, 'invalid' => $invalid];
    }

    /**
     * The lines a payslip already has, to be priced again: a rate typed by
     * hand stays, any other is looked up afresh.
     *
     * @return array<int, array<string, mixed>>
     */
    public function saved(?Payroll $payroll): array
    {
        return $payroll ? $payroll->hourLines()->get()->map(fn (PayrollHourLine $l) => [
            'subject_id' => $l->subject_id,
            'form_id' => $l->form_id,
            'activity' => $l->activity,
            'quantity' => $l->quantity,
            'rate' => $l->rate_source === 'typed' ? $l->rate : null,
            'note' => $l->note,
        ])->all() : [];
    }

    /**
     * Lines from the register: one per subject and class, with the hours of
     * the lessons given. Lessons without times cannot be counted; how many
     * there are is returned beside the lines.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function fromRegister(User $staff, string $month): array
    {
        $lessons = StaffHourlyAttendance::lessons(StaffHourlyAttendance::with('classSection')
            ->where('user_id', $staff->id)->forMonth($month)->whereIn('status', ['present', 'half'])->orderBy('id')->get());
        $timed = $lessons->filter->hasTimes();

        $lines = $timed->groupBy(fn ($l) => $l->subject_id.'|'.$l->classSection?->form_id)->map(function ($group) {
            $halves = $group->where('status', 'half')->count();

            return [
                'subject_id' => $group->first()->subject_id,
                'form_id' => $group->first()->classSection?->form_id,
                'activity' => 'lesson',
                'quantity' => round($group->sum(fn ($l) => $l->paidMinutes()) / 60, 2),
                'rate' => null,
                'note' => __('From the register of lessons').($halves
                    ? ' '.trans_choice('(:count half lesson)|(:count half lessons)', $halves, ['count' => $halves])
                    : ''),
            ];
        })->values()->all();

        return [$lines, $lessons->count() - $timed->count()];
    }
}
