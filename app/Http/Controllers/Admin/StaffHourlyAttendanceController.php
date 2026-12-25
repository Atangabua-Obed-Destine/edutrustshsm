<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\Leave;
use App\Models\Payroll;
use App\Models\StaffHourlyAttendance;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The register of lessons of staff paid by the hour: the day's timetable,
 * and for each lesson whether it was given (paxhitestbed's flow). It proposes
 * the hours of the payslip; the signed claim form settles them.
 */
class StaffHourlyAttendanceController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'hourly-attendance';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('hourly-attendance.view', ['index']),
            static::can('hourly-attendance.mark', ['store']),
            static::can('hourly-attendance.report', ['report', 'details']),
        ];
    }

    /** The lessons of one day: those on the timetable, and any already recorded. */
    public function index(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date'], 'staff' => ['nullable', 'integer']]);
        $date = Carbon::parse($request->input('date') ?: now()->toDateString())->startOfDay();
        $staff = $this->hourlyStaff($date);
        $chosen = $request->filled('staff') ? $staff->where('id', $request->integer('staff')) : $staff;

        $onLeave = Leave::where('status', 'approved')->whereDate('from_date', '<=', $date)->whereDate('to_date', '>=', $date)
            ->whereIn('user_id', $chosen->pluck('id'))->pluck('user_id')->flip();
        $lessons = $this->lessonsOf($date, $chosen->pluck('id'));

        return view('admin.hr.hourly-attendance.index', [
            'date' => $date,
            'staff' => $staff,
            'chosen' => $request->integer('staff') ?: null,
            'byStaff' => $chosen->map(fn (User $u) => (object) ['user' => $u, 'lessons' => $lessons->get($u->id, collect()), 'onLeave' => $onLeave->has($u->id)])
                ->filter(fn ($r) => $r->lessons->isNotEmpty())->values(),
            'statuses' => StaffHourlyAttendance::STATUSES,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            // A lesson to come has not been given: marked now, it would be paid.
            'date' => ['required', 'date', 'before_or_equal:today'],
            'lessons' => ['required', 'array', 'min:1'],
            'lessons.*.entry' => ['nullable', 'integer'],
            'lessons.*.record' => ['nullable', 'integer'],
            // Left blank: not marked yet.
            'lessons.*.status' => ['nullable', Rule::in(array_keys(StaffHourlyAttendance::STATUSES))],
            'lessons.*.note' => ['nullable', 'string', 'max:255'],
        ], ['date.before_or_equal' => __('These lessons have not been given yet: choose today or an earlier day.')]);

        $date = Carbon::parse($data['date'])->startOfDay();
        $marked = collect();
        // Lessons left out, each said: nothing is dropped without a word.
        $gone = collect();
        $twice = collect();

        DB::transaction(function () use ($data, $date, $marked, $gone, $twice) {
            $day = strtolower($date->englishDayOfWeek);
            $session = $this->sessionOn($date);
            $hourly = $this->hourlyStaff($date)->keyBy('id');
            $at = fn ($time) => substr((string) $time, 0, 5);

            // Lessons no longer given go first, so that two lessons that run
            // over each other can be changed round in one save.
            $rows = collect($data['lessons'])->sortBy(fn ($row) => in_array($row['status'] ?? '', StaffHourlyAttendance::PAID, true) ? 1 : 0);
            foreach ($rows as $row) {
                if (empty($row['status'])) {
                    continue;
                }
                $values = ['status' => $row['status'], 'note' => $row['note'] ?? null, 'recorded_by' => auth()->id()];
                $paid = in_array($row['status'], StaffHourlyAttendance::PAID, true);

                // A lesson already in the register keeps the times it was given
                // at, whatever the timetable says today.
                $record = empty($row['record']) ? null : StaffHourlyAttendance::whereDate('date', $date)->find($row['record']);
                if (! $record) {
                    // Everything else comes from the timetable, not from the page.
                    $entry = TimetableEntry::where('day_of_week', $day)->where('academic_session_id', $session?->id)->find($row['entry'] ?? 0);
                    if (! $entry || ! $hourly->has($entry->teacher_id)) {
                        $gone->push($row);

                        continue;
                    }
                    $lesson = [
                        'user_id' => $entry->teacher_id, 'subject_id' => $entry->subject_id,
                        'class_section_id' => $entry->class_section_id, 'start_time' => $entry->start_time,
                    ];
                    // Two people saving the same day: the second changes the record of the first.
                    $record = StaffHourlyAttendance::where($lesson)->whereDate('date', $date)->first();
                }

                // A double period split on the timetable after it was marked: the
                // same hour is not paid a second time.
                $times = $record ?? $entry;
                $over = $paid && ! ($record && $record->share() > 0)
                    ? StaffHourlyAttendance::overlapping((int) ($record->user_id ?? $entry->teacher_id), $date, $times->start_time, $times->end_time, $record?->id)
                    : null;
                if ($over) {
                    $twice->push(__(':name, :from – :to (already marked from :start to :end)', [
                        'name' => $over->user?->full_name,
                        'from' => $at($times->start_time), 'to' => $at($times->end_time),
                        'start' => $at($over->start_time), 'end' => $at($over->end_time),
                    ]));

                    continue;
                }

                $record ? $record->update($values) : StaffHourlyAttendance::create($lesson + $values + [
                    'date' => $date->toDateString(), 'end_time' => $entry->end_time, 'academic_session_id' => $entry->academic_session_id,
                ]);
                $marked->push($record->user_id ?? $entry->teacher_id);
            }
        });

        // The payslip took its hours when it was made; the register does not
        // reach back into it.
        $made = Payroll::with('user')->where('salary_month', $date->format('Y-m'))->whereIn('user_id', $marked->unique())->get()
            ->map(fn (Payroll $p) => $p->user?->full_name)->filter();

        $left = collect([
            $gone->isEmpty() ? null : trans_choice(':count lesson was not saved: the timetable changed while this page was open. Mark it again.|:count lessons were not saved: the timetable changed while this page was open. Mark them again.', $gone->count(), ['count' => $gone->count()]),
            $twice->isEmpty() ? null : trans_choice(':count lesson was not saved, because it runs over a lesson already marked as given: :lessons. Mark only one of them as given.|:count lessons were not saved, because they run over a lesson already marked as given: :lessons. Mark only one of them as given.', $twice->count(), ['count' => $twice->count(), 'lessons' => $twice->implode('; ')]),
        ])->filter();
        $saved = ($marked->isEmpty() ? __('No lesson was marked.') : trans_choice(':count lesson saved.|:count lessons saved.', $marked->count(), ['count' => $marked->count()]))
            .($made->isEmpty() ? '' : ' '.__('The payslip of this month is already made for :names: its hours do not change by themselves.', ['names' => $made->implode(', ')]));

        // Nothing saved and something left out: only the error, not a green "No lesson was marked."
        return match (true) {
            $left->isEmpty() => back()->with('success', $saved),
            $marked->isEmpty() => back()->with('error', $left->implode(' ')),
            default => back()->with('success', $saved)->with('error', $left->implode(' ')),
        };
    }

    /** The month, one line per member of staff. */
    public function report(Request $request)
    {
        $month = $this->month($request);
        $records = StaffHourlyAttendance::forMonth($month)->get()->groupBy('user_id');
        // Someone since put on a fixed salary keeps the hours they gave.
        $staff = $this->hourlyStaff()->merge(User::whereIn('id', $records->keys())->get())->unique('id')->sortBy('full_name');

        return view('admin.hr.hourly-attendance.report', [
            'month' => $month,
            'statuses' => StaffHourlyAttendance::STATUSES,
            'rows' => $staff->map(function (User $u) use ($records) {
                $lessons = StaffHourlyAttendance::lessons($records->get($u->id, collect()));

                return (object) [
                    'user' => $u,
                    'counts' => $lessons->countBy('status'),
                    'hours' => round($lessons->sum(fn ($l) => $l->paidMinutes()) / 60, 2),
                    'untimed' => $lessons->filter(fn ($l) => $l->share() > 0 && ! $l->hasTimes())->count(),
                ];
            })->values(),
        ]);
    }

    /** One person's lessons of the month, to lay beside the claim form. */
    public function details(Request $request, User $staff)
    {
        $month = $this->month($request);
        $records = StaffHourlyAttendance::with(['subject', 'classSection.form'])->where('user_id', $staff->id)->forMonth($month)
            ->orderBy('date')->orderBy('start_time')->get();
        abort_if($records->isEmpty() && (int) $staff->salary_type !== 2, 404);
        $paid = StaffHourlyAttendance::lessons($records);

        return view('admin.hr.hourly-attendance.details', [
            'staff' => $staff,
            'month' => $month,
            'records' => $records,
            // Two classes taken together are one lesson: the other record is shown, not paid.
            'paidIds' => $paid->pluck('id')->flip(),
            'hours' => round($paid->sum(fn ($l) => $l->paidMinutes()) / 60, 2),
            'statuses' => StaffHourlyAttendance::STATUSES,
            'bySubject' => $paid->groupBy(fn ($l) => $l->subject_id.'|'.$l->classSection?->form_id)->map(fn ($g) => (object) [
                'subject' => $g->first()->subject?->name,
                'form' => $g->first()->classSection?->form?->name,
                'lessons' => $g->filter(fn ($l) => $l->share() > 0)->count(),
                'hours' => round($g->sum(fn ($l) => $l->paidMinutes()) / 60, 2),
            ])->values(),
        ]);
    }

    /**
     * Staff paid by the hour. For a day of the register: those still here,
     * those who left on or after that day, and anyone with a lesson already
     * recorded on it, whatever became of them since. Someone who left earlier
     * and is still on the timetable stays out, so "Mark all" does not pay them.
     */
    private function hourlyStaff(?Carbon $date = null): Collection
    {
        return User::where(fn ($q) => $q
            ->where(fn ($hourly) => $hourly->staff()->where('salary_type', 2)
                ->where(fn ($here) => $here->where('is_active', true)
                    ->when($date, fn ($left) => $left->orWhereDate('ending_date', '>=', $date))))
            ->when($date, fn ($marked) => $marked->orWhereIn('id', StaffHourlyAttendance::whereDate('date', $date)->select('user_id'))))
            ->orderBy('first_name')->orderBy('last_name')->get();
    }

    /** The school year the date falls in: last June is not on this year's timetable. */
    private function sessionOn(Carbon $date): ?AcademicSession
    {
        return AcademicSession::whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->orderByDesc('start_date')->first()
            ?? AcademicSession::current();
    }

    /**
     * The day's lessons by member of staff. A lesson in the register is shown
     * as it was recorded, even when the timetable has moved since.
     *
     * @return Collection<int, Collection<int, object>>
     */
    private function lessonsOf(Carbon $date, Collection $staffIds): Collection
    {
        $entries = TimetableEntry::with(['subject', 'classSection.form'])
            ->where('academic_session_id', $this->sessionOn($date)?->id)->where('day_of_week', strtolower($date->englishDayOfWeek))
            ->whereIn('teacher_id', $staffIds)->orderBy('start_time')->get();
        $left = StaffHourlyAttendance::with(['subject', 'classSection.form'])->whereDate('date', $date)
            ->whereIn('user_id', $staffIds)->orderBy('start_time')->get()->keyBy('id');

        $at = fn ($time) => substr((string) $time, 0, 5);
        $same = fn ($r, $e) => [(int) $r->user_id, (int) $r->subject_id, (int) $r->class_section_id] === [(int) $e->teacher_id, (int) $e->subject_id, (int) $e->class_section_id];
        $times = $entries->groupBy('teacher_id')->map(fn ($g) => $g->map(fn ($e) => $at($e->start_time))->all());

        // Its own record: at the same time; else the same class and subject at
        // a time no longer on the timetable, because the period was moved.
        $lessons = $entries->map(function (TimetableEntry $e) use ($left, $same, $at, $times) {
            $record = $left->first(fn ($r) => $same($r, $e) && $at($r->start_time) === $at($e->start_time))
                ?? $left->first(fn ($r) => $same($r, $e) && ! in_array($at($r->start_time), $times->get($e->teacher_id, []), true));
            if ($record) {
                $left->forget($record->id);
            }

            return (object) ['staffId' => (int) $e->teacher_id, 'entry' => $e, 'record' => $record, 'shown' => $record ?? $e];
        })->values()->toBase();
        foreach ($left as $record) {
            $lessons->push((object) ['staffId' => (int) $record->user_id, 'entry' => null, 'record' => $record, 'shown' => $record]);
        }

        return $lessons->sortBy(fn ($l) => $at($l->shown->start_time))->values()->groupBy('staffId');
    }

    private function month(Request $request): string
    {
        $month = (string) $request->input('month');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : now()->format('Y-m');
    }
}
