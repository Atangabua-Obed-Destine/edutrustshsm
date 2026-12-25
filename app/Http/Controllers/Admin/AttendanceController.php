<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\Attendance;
use App\Models\ClassSection;
use App\Models\StudentEnrollment;
use App\Support\Registers;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'attendance';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('attendance.view', ['index']),
            static::can('attendance.mark', ['store']),
            static::can('attendance.report', ['report']),
        ];
    }

    public function index(Request $request)
    {
        $currentSession = AcademicSession::current();
        $scope = app(\App\Services\TeachingScope::class);
        $classSections = $scope->scopeSections(ClassSection::where('is_active', true)->whereHas('form', fn($q) => $q->forCurrentLevel()), auth()->user())->with('form')->orderBy('name')->get();

        $date = $request->input('date', now()->format('Y-m-d'));
        $classSectionId = $request->input('class_section_id');

        // A teacher with one class lands straight on its register.
        if (! $classSectionId && $scope->restricted(auth()->user()) && $classSections->count() === 1) {
            $classSectionId = $classSections->first()->id;
        }

        $enrollments = collect();
        $existingAttendance = collect();
        $selectedClass = null;

        if ($classSectionId) {
            abort_unless($scope->canUseSection(auth()->user(), (int) $classSectionId), 403);
            $selectedClass = ClassSection::with('form')->find($classSectionId);
            $enrollments = StudentEnrollment::where('class_section_id', $classSectionId)
                ->onRoll()
                ->with('student')
                ->get()
                ->sortBy(fn ($e) => $e->student->last_name . ' ' . $e->student->first_name);

            // The day may hang on the enrolment of a term since finished.
            $existingAttendance = Registers::between($enrollments, $date, $date)->map->first();
        }

        return view('admin.attendance.index', compact(
            'classSections', 'date', 'classSectionId', 'enrollments',
            'existingAttendance', 'selectedClass', 'currentSession'
        ));
    }

    public function store(Request $request)
    {
        $request->validate([
            'class_section_id' => 'required|exists:class_sections,id',
            'date' => 'required|date|before_or_equal:today',
            'attendance' => 'required|array',
            'attendance.*.status' => 'required|in:present,absent,late,excused',
            'attendance.*.reason' => 'nullable|string|max:255',
            'attendance.*.check_in_time' => 'nullable|date_format:H:i,H:i:s',
        ]);

        abort_unless(app(\App\Services\TeachingScope::class)->canUseSection(auth()->user(), (int) $request->input('class_section_id')), 403);

        // The register is for one class: every pupil in it must be in that class.
        // and on this year's roll, not in a place made for next year.
        $ids = array_keys($request->input('attendance'));
        $ours = StudentEnrollment::whereIn('id', $ids)->where('class_section_id', $request->input('class_section_id'))->onRoll()->count();
        if ($ours !== count($ids)) {
            return back()->with('error', __('Some of these pupils are not in this class. Reload the page and try again.'));
        }

        // One day, one record per pupil, whichever term's enrolment it hangs
        // on. A register filled in after the class moved on goes to the term
        // the day belongs to, and still counts on its card (round 4, A9).
        $enrollments = StudentEnrollment::whereIn('id', $ids)->get();
        $taken = Registers::between($enrollments, $request->input('date'), $request->input('date'));
        $rowOf = Registers::rowsOn($enrollments, $request->input('date'));

        DB::transaction(function () use ($request, $taken, $rowOf) {
            foreach ($request->input('attendance') as $enrollmentId => $data) {
                $day = $taken->get($enrollmentId)?->first() ?? new Attendance([
                    'student_enrollment_id' => $rowOf[$enrollmentId],
                    'date' => $request->input('date'),
                ]);
                $day->fill([
                    'status' => $data['status'],
                    'reason' => $data['reason'] ?? null,
                    'check_in_time' => $data['status'] === 'late' ? ($data['check_in_time'] ?? null) : null,
                    'recorded_by' => auth()->id(),
                ])->save();
            }
        });

        return redirect()
            ->route('admin.attendance.index', [
                'class_section_id' => $request->input('class_section_id'),
                'date' => $request->input('date'),
            ])
            ->with('success', __('Attendance saved for :date.', ['date' => format_date($request->input('date'))]));
    }

    public function report(Request $request)
    {
        $currentSession = AcademicSession::current();
        $classSections = ClassSection::where('is_active', true)->whereHas('form', fn($q) => $q->forCurrentLevel())->with('form')->orderBy('name')->get();

        $classSectionId = $request->input('class_section_id');
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->format('Y-m-d'));

        $reportData = collect();
        $summary = null;
        $selectedClass = null;

        if ($classSectionId) {
            $selectedClass = ClassSection::with('form')->find($classSectionId);

            $enrollments = StudentEnrollment::where('class_section_id', $classSectionId)
                ->onRoll()
                ->with('student')
                ->get()
                ->sortBy(fn ($e) => $e->student->last_name . ' ' . $e->student->first_name);

            $attendances = Registers::between($enrollments, $startDate, $endDate);
            $totalDays = $attendances->flatten(1)->map(fn ($r) => $r->date->toDateString())->unique()->count();

            $reportData = $enrollments->map(function ($enrollment) use ($attendances, $totalDays) {
                $records = $attendances->get($enrollment->id, collect());
                $present = $records->where('status', 'present')->count();
                $absent = $records->where('status', 'absent')->count();
                $late = $records->where('status', 'late')->count();
                $excused = $records->where('status', 'excused')->count();
                $marked = $records->count();

                return (object) [
                    'enrollment' => $enrollment,
                    'present' => $present,
                    'absent' => $absent,
                    'late' => $late,
                    'excused' => $excused,
                    'total_marked' => $marked,
                    'rate' => $marked > 0 ? round(($present + $late) / $marked * 100, 1) : 0,
                ];
            });

            $summary = (object) [
                'total_students' => $enrollments->count(),
                'total_days' => $totalDays,
                'avg_present' => $reportData->avg('present'),
                'avg_absent' => $reportData->avg('absent'),
                'avg_rate' => $reportData->avg('rate'),
            ];
        }

        return view('admin.attendance.report', compact(
            'classSections', 'classSectionId', 'startDate', 'endDate',
            'reportData', 'summary', 'selectedClass', 'currentSession'
        ));
    }
}
