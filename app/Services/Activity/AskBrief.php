<?php

namespace App\Services\Activity;

use App\Http\Controllers\ParentPortal\ParentNoticeController;
use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\Applicant;
use App\Models\ExamSchedule;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\PtaMeeting;
use App\Models\ResultHold;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Support\LevelContext;
use App\Support\Registers;
use App\Support\ResultsWhenOwing;
use App\Support\ScreenAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What "Ask" knows about the person asking: their own records only, as a
 * compact brief, and the screens it may point them to (`links`: key => [label,
 * address]). The model answers from this and nothing else; it names a screen
 * by its key and the server turns the key into the address, so an answer can
 * never carry a link of its own making.
 *
 * It leaves the school for Google when a question is asked, so it holds what
 * an answer needs and no more: first names and classes, no surname, matricule,
 * phone or address. A parent's brief holds what the portal shows them of their
 * children; a result the school withholds, or keeps until fees are paid, is
 * named without its figures. A member of staff's holds what waits for them and
 * the screens their role opens, never another person's record.
 */
class AskBrief
{
    /** @return array{facts: array, links: array<string, array{0: string, 1: string}>} */
    public function for(string $portal, $person): array
    {
        $school = SchoolSetting::current();
        $waiting = Activity::build($portal, $person)['items'];

        [$facts, $links] = match ($portal) {
            'staff' => $this->staff($person),
            'parent' => $this->parent($person),
            'applicant' => $this->applicant($person),
        };

        // Every screen the list itself points to can be offered too.
        foreach ($waiting as $item) {
            if ($item['url'] && $item['label']) {
                $links['item_'.preg_replace('/[^a-z0-9_]/', '_', $item['key'])] = [$item['title'], $item['url']];
            }
        }

        return ['facts' => [
            'today' => now()->translatedFormat('l j F Y, H:i'),
            'school' => $school?->school_name,
            'currency' => $school?->money_name ?: 'FCFA',
            'academic_year' => AcademicSession::current()?->name,
            'term' => Term::current()?->name,
            'waiting_for_you' => array_map(fn ($i) => ['what' => $i['title'], 'detail' => $i['sub'], 'group' => $i['group']], $waiting),
        ] + $facts, 'links' => $links];
    }

    protected function staff(User $user): array
    {
        $facts = ['you' => ['first_name' => $user->first_name, 'roles' => array_values($user->roleNames())]];

        if ($year = AcademicSession::current()) {
            $lessons = TimetableEntry::where('teacher_id', $user->id)->where('academic_session_id', $year->id)
                ->with(['subject', 'classSection', 'room', 'slot'])->limit(60)->get();
            if ($lessons->isNotEmpty()) {
                $facts['your_teaching_timetable'] = $this->week($lessons, fn ($e) => ['subject' => $e->subject?->name, 'class' => $e->classSection?->name, 'room' => $e->room?->name]);
            }
        }

        // The screens this person's role opens, for "where do I…?".
        $links = [];
        foreach (ScreenDirectory::screens() as $route => [$label, $for]) {
            // The nursery's screens exist only where the school has a nursery or primary.
            if (ScreenAccess::may($user, $route) && ($route !== 'admin.nursery.index' || LevelContext::runsNurseryPrimary())) {
                $key = 'screen_'.str_replace(['admin.', '.', '-'], ['', '_', '_'], $route);
                $links[$key] = [__($label), route($route)];
                $facts['screens_you_can_open'][] = ['key' => $key, 'screen' => __($label), 'for' => $for];
            }
        }
        $links['my_account'] = [__('My account'), route('account.show')];

        return [$facts, $links];
    }

    protected function parent(Guardian $guardian): array
    {
        $children = app(ParentActivity::class)->children($guardian);
        $kept = ResultsWhenOwing::keptFor($children->modelKeys());
        $links = [
            'payments' => [__('Payments'), route('parent.payments.index')],
            'send_receipt' => [__('Submit Payment'), route('parent.payments.create')],
            'notices' => [__('Notices'), route('parent.notices.index')],
            'calendar' => [__('School Calendar'), route('parent.notices.events')],
            'pta' => [__('PTA'), route('parent.pta.index')],
        ];
        $pages = ['fees' => __('Fees'), 'report-cards' => __('Report Cards'), 'subjects' => __('Subjects & Teachers'), 'timetable' => __('Timetable'), 'attendance' => __('Attendance')];
        foreach ($children as $child) {
            foreach ($pages as $page => $label) {
                $links[str_replace('-', '_', $page).'_'.$child->id] = [$label.' · '.$child->first_name, route('parent.'.$page.'.index', $child->id)];
            }
        }

        $meeting = PtaMeeting::upcoming()->orderBy('meeting_date')->first();
        $facts = [
            'your_children' => $children->map(fn (Student $child) => $this->child($child, isset($kept[$child->id])))->all(),
            'receipts_you_sent' => ParentPaymentSubmission::where('guardian_id', $guardian->id)->with(['enrollment.student', 'studentFee.feeCategory'])->latest('id')->limit(8)->get()
                ->map(fn ($s) => ['child' => $s->enrollment?->student?->first_name, 'fee' => $s->studentFee?->feeCategory?->name, 'amount' => (float) $s->amount,
                    'paid_on' => $s->payment_date?->toDateString(), 'state' => $s->status, 'why_refused' => $s->status === 'rejected' ? $s->review_notes : null])->all(),
            'notices' => ParentNoticeController::noticesFor($children)->limit(5)->get()
                ->map(fn ($n) => ['title' => $n->title, 'on' => $n->published_at->toDateString(), 'text' => Str::limit(trim(strip_tags((string) $n->body)), 300)])->all(),
            'school_calendar' => ParentNoticeController::eventsFor($children)->upcoming()->orderBy('starts_on')->limit(8)->get()
                ->map(fn ($e) => ['what' => $e->title, 'when' => $e->whenLabel(), 'where' => $e->venue])->all(),
            'next_pta_meeting' => $meeting ? ['title' => $meeting->title, 'when' => $meeting->meeting_date->format('Y-m-d H:i'), 'where' => $meeting->venue] : null,
        ];

        return [$facts, $links];
    }

    private function child(Student $child, bool $kept): array
    {
        $place = $child->currentEnrollment;
        $owing = $child->payingEnrollment();
        $facts = [
            'first_name' => $child->first_name,
            'class' => $place?->classSection?->name,
            'fees' => $owing ? StudentFee::owedOn($owing)->with(['feeCategory', 'enrollment.academicSession', 'paymentPlan.installments'])->get()->map(fn (StudentFee $f) => [
                'fee' => $f->feeCategory?->name, 'year' => $f->enrollment?->academicSession?->name, 'amount' => (float) $f->net_amount, 'paid' => (float) $f->paid_amount,
                'balance' => (float) $f->balance, 'overdue' => $f->lateAmount(),
                'still_to_pay_by' => collect($f->unpaidParts())->filter(fn ($p) => $p['due'])->map(fn ($p) => ['by' => $p['due']->toDateString(), 'amount' => $p['amount']])->values()->all(),
            ])->all() : [],
            'published_results' => TermResult::whereIn('student_enrollment_id', StudentEnrollment::where('student_id', $child->id)->select('id'))->where('is_published', true)
                ->with(['term', 'enrollment.academicSession', 'subjectResults.subject'])->latest('id')->limit(4)->get()->map(fn (TermResult $r) => $this->result($r, $kept))->all(),
        ];
        if (! $place) {
            return $facts;
        }

        $facts['weekly_timetable'] = $this->week(
            TimetableEntry::where('class_section_id', $place->class_section_id)->where('academic_session_id', $place->academic_session_id)->with(['subject', 'room', 'slot'])->limit(60)->get(),
            fn ($e) => ['subject' => $e->subject?->name, 'room' => $e->room?->name]);
        $facts['exams_coming'] = ExamSchedule::where('class_section_id', $place->class_section_id)->where('academic_session_id', $place->academic_session_id)
            ->whereDate('exam_date', '>=', today())->with('subject')->orderBy('exam_date')->orderBy('start_time')->limit(20)->get()
            ->map(fn ($e) => ['subject' => $e->subject?->name, 'date' => $e->exam_date->toDateString(), 'from' => substr((string) $e->start_time, 0, 5)])->all();
        $days = Registers::between(collect([$place]))->get($place->id, collect());
        $absent = $days->where('status', 'absent');
        $facts['attendance_this_year'] = $days->isEmpty() ? null : [
            'days_recorded' => $days->count(), 'present' => $days->whereIn('status', ['present', 'late'])->count(), 'late' => $days->where('status', 'late')->count(),
            'absent' => $absent->count(), 'last_absences' => $absent->take(-5)->map(fn ($d) => $d->date->toDateString())->values()->all(),
        ];

        return $facts;
    }

    private function result(TermResult $r, bool $kept): array
    {
        return ['term' => $r->term?->name, 'year' => $r->enrollment?->academicSession?->name] + match (true) {
            ResultHold::holds($r) => ['state' => 'The school has withheld this report card. The parent asks the school.'],
            $kept => ['state' => 'Ready, but it opens only once the fees that are due are paid.'],
            $r->term_average === null => ['state' => 'Published, without an average. See the report card.'],
            default => [
                'average' => (float) $r->term_average, 'out_of' => $r->outOf(), 'pass_mark' => $r->passMark(), 'position' => $r->class_rank, 'pupils_in_class' => $r->total_students,
                'subjects' => $r->subjectResults->map(fn ($s) => ['subject' => $s->subject?->name, 'average' => $s->term_average === null ? null : (float) $s->term_average, 'coefficient' => (float) $s->coefficient, 'grade' => $s->grade])->all(),
            ],
        };
    }

    /** Lessons in the order of the week. */
    private function week(Collection $lessons, \Closure $what): array
    {
        $order = array_flip(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']);
        $at = fn ($e, string $end) => substr((string) ($e->{$end} ?? $e->slot?->{$end}), 0, 5);

        return $lessons->sortBy(fn ($e) => ($order[$e->day_of_week] ?? 9).$at($e, 'start_time'))
            ->map(fn ($e) => ['day' => ucfirst($e->day_of_week), 'from' => $at($e, 'start_time'), 'to' => $at($e, 'end_time')] + $what($e))->values()->all();
    }

    protected function applicant(Applicant $applicant): array
    {
        $open = AcademicSession::openForAdmission();
        $links = ['my_applications' => [__('My applications'), route('apply.dashboard')]];
        if ($open->isNotEmpty()) {
            $links['new_application'] = [__('Apply'), route('apply.create')];
        }

        $applications = $applicant->applications()->with(['form', 'academicSession', 'admissionSteps'])->orderByDesc('id')->limit(5)->get();
        foreach ($applications as $a) {
            $links['application_'.$a->id] = [$a->application_number, route('apply.show', $a)];
        }

        return [[
            'your_applications' => $applications->map(function (AdmissionApplication $a) {
                $standing = $a->stepStanding();

                return [
                    'number' => $a->application_number, 'child' => $a->first_name, 'class' => $a->form?->name, 'year' => $a->academicSession?->name,
                    'sent_on' => $a->created_at?->toDateString(), 'state' => $a->status_badge['label'],
                    'steps' => collect(AdmissionApplication::stepLabels())->map(fn ($label, $step) => ['step' => $label, 'done' => $standing[$step] !== null])->values()->all(),
                ];
            })->all(),
            'years_open' => $open->pluck('name')->all(),
            'classes_offered' => Form::where('is_active', true)->forActiveSchoolLevels()->orderBy('display_order')->pluck('name')->all(),
        ], $links];
    }
}
