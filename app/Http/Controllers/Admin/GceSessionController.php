<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\Form;
use App\Models\GceRegistrationSession;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * GCE exam series — "June 2026, Ordinary Level".
 *
 * Subject-count limits and fees are per series rather than in code: the Board
 * changes them between years, and a school should not need a deployment to
 * follow this year's rules.
 */
class GceSessionController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'gce-registration';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('gce-registration.edit', ['setStatus']),
        ];
    }

    public function index()
    {
        $sessions = GceRegistrationSession::with(['academicSession', 'forms'])
            ->withCount('candidates')
            ->orderByDesc('exam_year')
            ->orderBy('level')
            ->get();

        return view('admin.gce.sessions.index', compact('sessions'));
    }

    public function create()
    {
        return view('admin.gce.sessions.form', [
            // What the Board's pages said, to be checked with the Board; the
            // form changes them when the level changes.
            'session' => new GceRegistrationSession(['exam_year' => now()->year, 'level' => 'o_level']
                + GceRegistrationSession::BOARD_DEFAULTS['o_level']),
            'defaults' => GceRegistrationSession::BOARD_DEFAULTS,
            'academicSessions' => AcademicSession::orderByDesc('start_date')->get(),
            'forms' => Form::where('is_active', true)->where('school_level', 'secondary')->orderBy('display_order')->get(),
            'selectedForms' => [],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validated($request);

        $session = GceRegistrationSession::create($validated);
        $session->forms()->sync($request->input('form_ids', []));

        return redirect()->route('admin.gce.sessions.index')
            ->with('success', __('Exam series created.'));
    }

    public function edit(GceRegistrationSession $session)
    {
        return view('admin.gce.sessions.form', [
            'session' => $session,
            'academicSessions' => AcademicSession::orderByDesc('start_date')->get(),
            'forms' => Form::where('is_active', true)->where('school_level', 'secondary')->orderBy('display_order')->get(),
            'selectedForms' => $session->forms->pluck('id')->all(),
            'defaults' => null,
        ]);
    }

    public function update(Request $request, GceRegistrationSession $session)
    {
        $session->update($this->validated($request, $session));
        $session->forms()->sync($request->input('form_ids', []));

        return redirect()->route('admin.gce.sessions.index')
            ->with('success', __('Exam series updated.'));
    }

    public function destroy(GceRegistrationSession $session)
    {
        // Deleting a series would take its entries with it, which is not a thing
        // to do by accident once candidates are on the Board's list.
        if ($session->candidates()->exists()) {
            return back()->with('error', __('This series has candidates entered, so it cannot be deleted. Close it instead.'));
        }

        $session->delete();

        return back()->with('success', __('Exam series deleted.'));
    }

    public function setStatus(Request $request, GceRegistrationSession $session)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:draft,open,closed,submitted'],
        ]);

        $session->update($validated);

        return back()->with('success', __('Exam series is now :status.', ['status' => __(ucfirst($validated['status']))]));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?GceRegistrationSession $session = null): array
    {
        $validated = $request->validate([
            'academic_session_id' => ['required', 'exists:academic_sessions,id'],
            'name' => ['required', 'string', 'max:100'],
            'level' => ['required', 'in:o_level,a_level'],
            'exam_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'centre_number' => ['nullable', 'string', 'max:20'],
            'centre_name' => ['nullable', 'string', 'max:150'],
            'opens_on' => ['nullable', 'date'],
            'closes_on' => ['nullable', 'date', 'after_or_equal:opens_on'],
            'min_subjects' => ['required', 'integer', 'min:1', 'max:20'],
            'max_subjects' => ['required', 'integer', 'min:1', 'max:20', 'gte:min_subjects'],
            'fee_per_subject' => ['required', 'numeric', 'min:0'],
            'base_fee' => ['required', 'numeric', 'min:0'],
            'practical_fee' => ['nullable', 'numeric', 'min:0'],
            'g3_fee' => ['nullable', 'numeric', 'min:0'],
            'service_charge_pupil' => ['nullable', 'numeric', 'min:0'],
            'service_charge_external' => ['nullable', 'numeric', 'min:0'],
            'passes_for_single' => ['nullable', 'integer', 'min:0', 'max:20'],
            'o_passes_for_a_level' => ['nullable', 'integer', 'min:0', 'max:20'],
            'status' => ['required', 'in:draft,open,closed,submitted'],
        ]);

        foreach (['practical_fee', 'g3_fee', 'service_charge_pupil', 'service_charge_external', 'passes_for_single', 'o_passes_for_a_level'] as $field) {
            $validated[$field] = (float) ($validated[$field] ?? 0);
        }
        $validated['passes_for_single'] = (int) $validated['passes_for_single'];
        $validated['o_passes_for_a_level'] = (int) $validated['o_passes_for_a_level'];
        $validated['check_compulsory'] = $request->boolean('check_compulsory');

        return $validated;
    }
}
