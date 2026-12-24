<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class AcademicSessionController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'academic-session';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('academic-session.edit', ['activate']),
        ];
    }

    public function index()
    {
        $sessions = AcademicSession::orderByDesc('start_date')->get();
        return view('admin.sessions.index', compact('sessions'));
    }

    public function create()
    {
        return view('admin.sessions.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50', \Illuminate\Validation\Rule::unique('academic_sessions', 'name')->where('branch_id', \App\Support\BranchContext::current())],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
        ]);

        if ($problems = \App\Support\SchoolYearDates::yearProblems($validated['name'], $validated['start_date'], $validated['end_date'])) {
            return back()->withInput()->withErrors($problems);
        }

        AcademicSession::create($validated);

        return redirect()->route('admin.sessions.index')
            ->with('success', __('Academic session created successfully.'));
    }

    public function edit(AcademicSession $session)
    {
        return view('admin.sessions.edit', compact('session'));
    }

    public function update(Request $request, AcademicSession $session)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50', \Illuminate\Validation\Rule::unique('academic_sessions', 'name')->where('branch_id', \App\Support\BranchContext::current())->ignore($session->id)],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
        ]);

        if ($problems = \App\Support\SchoolYearDates::yearProblems($validated['name'], $validated['start_date'], $validated['end_date'], $session->id)) {
            return back()->withInput()->withErrors($problems);
        }

        $session->update($validated);

        return redirect()->route('admin.sessions.index')
            ->with('success', __('Academic session updated successfully.'));
    }

    public function destroy(AcademicSession $session)
    {
        if ($session->is_current) {
            return back()->with('error', __('Cannot delete the current active session.'));
        }

        // Its enrolments, results and fees would go with it, at database
        // level and with no trace: a year with pupils in it stays.
        if ($session->enrollments()->exists()) {
            return back()->with('error', __('Pupils are enrolled in this year, so it cannot be deleted.'));
        }

        $session->delete();

        return redirect()->route('admin.sessions.index')
            ->with('success', __('Academic session deleted successfully.'));
    }

    public function activate(Request $request, AcademicSession $session)
    {
        // A year recorded from before the system is history: making it
        // current would open registers, billing and marks entry on it.
        if ($session->is_recorded) {
            return back()->with('error', __('This year was recorded from before the system and cannot become the current year.'));
        }

        // Pupils of the year being closed with no year-end decision yet vanish
        // from the lists once another year is current, and the clerk
        // registers them again (paxhitestbed round 4, A6). Promote, repeat or
        // graduate them first; changing the year anyway is a deliberate step.
        $current = AcademicSession::current();
        if ($current && $current->id !== $session->id && ! $request->boolean('activate_anyway')) {
            $waiting = \App\Models\StudentEnrollment::where('academic_session_id', $current->id)->where('status', 'active')
                ->distinct()->count('student_id');
            if ($waiting > 0) {
                return back()->with('error', trans_choice(
                    '{1} 1 pupil of :year has no year-end decision yet. Promote, repeat or graduate them on the Promotion screen before making :next the current year.|[2,*] :count pupils of :year have no year-end decision yet. Promote, repeat or graduate them on the Promotion screen before making :next the current year.',
                    $waiting, ['count' => $waiting, 'year' => $current->name, 'next' => $session->name]
                ))->with('activate_unpromoted', ['id' => $session->id, 'name' => $session->name, 'count' => $waiting, 'year' => $current->name]);
            }
        }

        // "past" is the column's own word; "completed" is not in it and strict
        // MySQL refused the rollover. A year that starts later is not past: a
        // school that made next year current too early and came back found it
        // called past, and closed to admissions.
        AcademicSession::whereKeyNot($session->id)->where('is_recorded', false)->update([
            'is_current' => false,
            'status' => \Illuminate\Support\Facades\DB::raw("CASE WHEN start_date > '".$session->start_date->toDateString()."' THEN 'upcoming' ELSE 'past' END"),
        ]);

        $session->update(['is_current' => true, 'status' => 'active']);

        return redirect()->route('admin.sessions.index')
            ->with('success', __(':year is now the current school year.', ['year' => $session->name]));
    }
}
