<?php

namespace App\Services\Activity;

use App\Http\Controllers\ParentPortal\ParentNoticeController;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\ExamSchedule;
use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\PtaLevy;
use App\Models\PtaMeeting;
use App\Models\ResultHold;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\TermResult;
use App\Support\ResultsWhenOwing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a parent has to do or know, over all their children: receipts, fees,
 * results, exams, absences, notices and the PTA. The same facts as the
 * portal's own pages, so the bubble and the pages never disagree. Only
 * children the parent may follow on the portal are looked at.
 */
class ParentActivity
{
    /** A receipt refused longer ago than this is no longer news. */
    public const REFUSED_DAYS = 30;

    /** New results are spoken of this long. */
    public const RESULTS_DAYS = 14;

    public const EXAM_DAYS = 14;

    private const SOURCES = ['receipts', 'fees', 'results', 'absences', 'exams', 'events', 'pta', 'notices'];

    public function items(Guardian $guardian): array
    {
        $children = $this->children($guardian);

        return $children->isEmpty() ? []
            : Activity::gather($this, self::SOURCES, fn (string $source) => $this->{$source}($guardian, $children));
    }

    public function links(Guardian $guardian): array
    {
        return [
            [route('parent.dashboard'), 'users', __('My Children')],
            [route('parent.payments.index'), 'cash', __('Payments')],
            [route('parent.notices.index'), 'megaphone', __('Notices')],
            [route('parent.pta.index'), 'home', __('PTA')],
        ];
    }

    /** @return Collection<int, Student> */
    public function children(Guardian $guardian): Collection
    {
        return $guardian->portalStudents()->with(['currentEnrollment.classSection'])->orderBy('first_name')->get();
    }

    /** Proof of payment: refused and to send again, or still with the office. */
    protected function receipts(Guardian $guardian, Collection $children): array
    {
        $sent = ParentPaymentSubmission::where('guardian_id', $guardian->id)
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere('created_at', '>=', now()->subDays(120)))
            ->whereHas('enrollment', fn ($q) => $q->whereIn('student_id', $children->modelKeys()))
            ->with(['enrollment', 'studentFee.feeCategory'])->orderByDesc('id')->get();
        $items = [];

        // The last word on each fee: one refused and then sent again is done with.
        foreach ($sent->unique(fn ($s) => $s->enrollment->student_id.':'.$s->student_fee_id) as $last) {
            $child = $children->firstWhere('id', $last->enrollment->student_id);
            if ($last->status !== 'rejected' || ! $last->reviewed_at || $last->reviewed_at->lt(now()->subDays(self::REFUSED_DAYS)) || ! $this->stillOwed($last, $child)) {
                continue;
            }
            $items[] = Activity::item('receipt_back_'.$last->id, 'now', 'receipt', '#d92d20', __('Your payment receipt was not accepted'),
                $child->first_name.($last->review_notes ? ' · '.$last->review_notes : ''), __('Send again'),
                route('parent.payments.create', array_filter(['student_id' => $child->id, 'fee_id' => $last->student_fee_id])), null, __('Receipt refused'), false, 'receipt');
        }

        $waiting = $sent->where('status', 'pending');
        if ($n = $waiting->count()) {
            $items[] = Activity::item('receipts_waiting', 'progress', 'clock', '#0e7490',
                trans_choice('{1} Your payment is being checked|[2,*] :count of your payments are being checked', $n, ['count' => $n]),
                format_currency($waiting->sum('amount')), __('See'),
                $n === 1 ? route('parent.payments.show', $waiting->first()) : route('parent.payments.index'));
        }

        return $items;
    }

    private function stillOwed(ParentPaymentSubmission $submission, Student $child): bool
    {
        return $submission->studentFee ? (float) $submission->studentFee->balance > 0.005 : $this->owed($child)->isNotEmpty();
    }

    /** Fees past their date need the parent now; the rest is a reminder. */
    protected function fees(Guardian $guardian, Collection $children): array
    {
        $items = [];
        foreach ($children as $child) {
            $fees = $this->owed($child);
            $all = round((float) $fees->sum('balance'), 2);
            $late = round((float) $fees->sum(fn (StudentFee $fee) => $fee->lateAmount()), 2);
            // Money already sent in and being checked is not asked for again.
            $sent = $late > 0 ? (float) ParentPaymentSubmission::where('guardian_id', $guardian->id)->where('status', 'pending')
                ->whereHas('enrollment', fn ($q) => $q->where('student_id', $child->id))->sum('amount') : 0.0;
            $url = route('parent.fees.index', $child->id);

            if ($late - $sent > 0.005) {
                $items[] = Activity::item('fees_overdue_'.$child->id, 'now', 'cash', '#d92d20',
                    __('Fees overdue: :amount', ['amount' => format_currency($late)]), $child->first_name.' · '.__('past the date to pay'), __('See'), $url, null, __('Fees overdue'));
            }
            if ($all - $late > 0.005) {
                $next = $fees->flatMap->unpaidParts()->pluck('due')->filter(fn ($due) => $due && $due->gte(today()))->sort()->first();
                $items[] = Activity::item('fees_due_'.$child->id, 'remind', 'cash', '#b54708',
                    __('Fees still to pay: :amount', ['amount' => format_currency($all - $late)]),
                    $child->first_name.' · '.($next ? __('next date :date', ['date' => format_date($next)]) : __('see the fees page')), __('See'), $url, null, null, true);
            }
        }

        return $items;
    }

    /** What a child owes, any year up to the one they are in: the figures of the portal's fees page. */
    public function owed(Student $child): Collection
    {
        $enrollment = $child->payingEnrollment();

        return $enrollment ? StudentFee::owedOn($enrollment)->where('student_fees.balance', '>', 0.005)
            ->with(['feeCategory', 'enrollment.academicSession', 'paymentPlan.installments'])->get() : collect();
    }

    /** Report cards published lately. One the school withholds is not announced; one that waits for fees says so. */
    protected function results(Guardian $guardian, Collection $children): array
    {
        $new = TermResult::where('is_published', true)->where('updated_at', '>=', now()->subDays(self::RESULTS_DAYS))
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'recorded'))
            ->whereIn('student_enrollment_id', StudentEnrollment::whereIn('student_id', $children->modelKeys())->select('id'))
            ->with(['term', 'enrollment'])->orderByDesc('id')->get()
            ->unique(fn (TermResult $r) => $r->enrollment->student_id)->reject(fn (TermResult $r) => ResultHold::holds($r));
        $kept = ResultsWhenOwing::keptFor($new->pluck('enrollment.student_id'));

        return $new->map(function (TermResult $result) use ($children, $kept) {
            $child = $children->firstWhere('id', $result->enrollment->student_id);
            $title = __('Results of :child: :term', ['child' => $child->first_name, 'term' => $result->term?->name]);

            return isset($kept[$child->id])
                ? Activity::item('results_'.$result->id.'_kept', 'remind', 'academic', '#7c3aed', $title,
                    __('Ready. They open once the fees that are due are paid.'), __('See'), route('parent.report-cards.index', $child->id), null, null, true)
                : Activity::item('results_'.$result->id, 'remind', 'academic', '#7c3aed', $title,
                    __('The report card is published'), __('Read'), route('parent.report-cards.show', [$child->id, $result->id]), null, null, true);
        })->values()->all();
    }

    /** A child marked absent today. */
    protected function absences(Guardian $guardian, Collection $children): array
    {
        return Attendance::whereDate('date', today())->where('status', 'absent')
            ->whereHas('enrollment', fn ($q) => $q->whereIn('student_id', $children->modelKeys()))->with('enrollment')->get()
            ->unique(fn ($day) => $day->enrollment->student_id)
            ->map(function ($day) use ($children) {
                $child = $children->firstWhere('id', $day->enrollment->student_id);

                return Activity::item('absent_'.$child->id.'_'.today()->format('md'), 'now', 'user-minus', '#b54708',
                    __(':child was marked absent today', ['child' => $child->first_name]), __('Call the school if you did not know'), __('See'),
                    route('parent.attendance.index', $child->id), null, __('Absent today'), true);
            })->values()->all();
    }

    /** The exams of the next two weeks, child by child. The portal has no page for them: the line says it all. */
    protected function exams(Guardian $guardian, Collection $children): array
    {
        $items = [];
        foreach ($children as $child) {
            $place = $child->currentEnrollment;
            $exams = $place ? ExamSchedule::where('class_section_id', $place->class_section_id)->where('academic_session_id', $place->academic_session_id)
                ->whereDate('exam_date', '>=', today())->whereDate('exam_date', '<=', today()->addDays(self::EXAM_DAYS))
                ->with('subject')->orderBy('exam_date')->orderBy('start_time')->get() : collect();
            if ($first = $exams->first()) {
                $n = $exams->count();
                $items[] = Activity::item('exams_'.$child->id, 'remind', 'pencil', '#7c3aed',
                    trans_choice('{1} :child: 1 exam in the next two weeks|[2,*] :child: :count exams in the next two weeks', $n, ['count' => $n, 'child' => $child->first_name]),
                    __('First: :subject on :date', ['subject' => $first->subject?->name, 'date' => $first->exam_date->translatedFormat('D j M').', '.substr((string) $first->start_time, 0, 5)]),
                    null, null, $n, null, true);
            }
        }

        return $items;
    }

    /** Something on the school calendar within a week. */
    protected function events(Guardian $guardian, Collection $children): array
    {
        return ParentNoticeController::eventsFor($children)->upcoming()->whereDate('starts_on', '<=', today()->addDays(7))->orderBy('starts_on')->limit(2)->get()
            ->map(fn (Event $e) => Activity::item('event_'.$e->id, 'remind', 'calendar', '#0e7490', $e->title,
                $e->whenLabel().($e->venue ? ' · '.$e->venue : ''), __('See'), route('parent.notices.events'), null, null, true))->all();
    }

    /** The next PTA meeting, and what the PTA still expects for each child. */
    protected function pta(Guardian $guardian, Collection $children): array
    {
        $items = [];
        $meeting = PtaMeeting::upcoming()->where('meeting_date', '<=', now()->addDays(14))->orderBy('meeting_date')->first();
        if ($meeting) {
            $items[] = Activity::item('pta_meeting_'.$meeting->id, 'remind', 'users', '#0e7490', __('PTA meeting: :title', ['title' => $meeting->title]),
                $meeting->meeting_date->translatedFormat('D j M, H:i').($meeting->venue ? ' · '.$meeting->venue : ''), __('See'), route('parent.pta.meetings'), null, null, true);
        }

        $left = $children->mapWithKeys(function (Student $child) {
            $levy = $child->currentEnrollment ? PtaLevy::askedOf($child->currentEnrollment) : null;

            return [$child->first_name.'#'.$child->id => $levy ? $levy->leftFor($child->id) : 0.0];
        })->filter(fn (float $left) => $left > 0.005);
        if ($left->isNotEmpty()) {
            $items[] = Activity::item('pta_levy', 'remind', 'tag', '#475467', __('PTA levy still to pay: :amount', ['amount' => format_currency($left->sum())]),
                $left->keys()->map(fn ($name) => strtok($name, '#'))->implode(', '), __('See'), route('parent.pta.levies'), null, null, true);
        }

        return $items;
    }

    /** What the school told parents in the last week. */
    protected function notices(Guardian $guardian, Collection $children): array
    {
        return ParentNoticeController::noticesFor($children)->where('published_at', '>=', now()->subDays(7))->limit(3)->get()
            ->map(fn (Announcement $a) => Activity::item('notice_'.$a->id, 'remind', 'megaphone', '#475467', $a->title,
                Carbon::instance($a->published_at)->diffForHumans(), __('Read'), route('parent.notices.show', $a), null, null, true))->all();
    }
}
