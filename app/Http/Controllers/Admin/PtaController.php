<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\Form;
use App\Models\Announcement;
use App\Models\AnnouncementCategory;
use App\Models\PtaLevy;
use App\Models\PtaLevyPayment;
use App\Models\PtaMeeting;
use App\Support\BranchContext;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class PtaController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'pta';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('pta.view', ['index']),
            static::can('pta.create', ['storeLevy', 'storeAnnouncement', 'storeMeeting']),
            static::can('pta.edit', ['togglePublishAnnouncement', 'uploadMinutes', 'updateMeetingStatus']),
            static::can('pta.delete', ['destroyLevy', 'destroyAnnouncement', 'destroyMeeting']),
        ];
    }

    public function index(Request $request)
    {
        $tab = $request->query('tab', 'levies');

        $levies = PtaLevy::with(['academicSession', 'form'])
            ->withCount(['payments' => fn ($q) => $q->received()])
            ->withSum(['payments' => fn ($q) => $q->received()], 'amount_paid')
            ->orderByDesc('id')
            ->get();

        // Only the PTA's own notices. School-wide ones live on the notice
        // board, which is the same table under a different category.
        $announcements = Announcement::with(['targetForm', 'targetClass', 'createdBy'])
            ->inCategory(AnnouncementCategory::PTA)
            ->orderByDesc('id')
            ->get();

        $meetings = PtaMeeting::with('createdBy')
            ->orderByDesc('meeting_date')
            ->get();

        $sessions = AcademicSession::orderByDesc('start_date')->get();
        $forms = Form::query()->forCurrentLevel()->orderBy('name')->get();

        // Levy collection stats.
        $leviesPendingCount = PtaLevyPayment::where('status', 'pending')->count();

        // A school may bill the levy with the class fees instead. Both at once
        // asks the parents for it twice.
        $billed = \App\Models\FeeStructure::where('academic_session_id', AcademicSession::current()?->id)->where('amount', '>', 0)
            ->whereHas('feeCategory', fn ($q) => $q->where('code', 'PTA')->orWhere('name', 'like', '%PTA%')->orWhere('name', 'like', '% APE%'))
            ->with('feeCategory')->first()?->feeCategory?->name;

        return view('admin.pta.index', compact(
            'tab', 'levies', 'announcements', 'meetings', 'sessions', 'forms', 'leviesPendingCount', 'billed'
        ));
    }

    // ── Levies ──────────────────────────────

    public function storeLevy(Request $request)
    {
        $validated = $request->validate([
            'academic_session_id' => ['required', 'exists:academic_sessions,id'],
            'form_id'             => ['nullable', 'exists:forms,id'],
            'amount'              => ['required', 'numeric', 'min:1', 'max:9999999999'],
            'due_date'            => ['nullable', 'date'],
            'description'         => ['nullable', 'string', 'max:255'],
        ]);

        // A pupil is asked for one levy a year, their class's own or else the
        // one for every class: a second would never be shown to anyone.
        if (PtaLevy::where('academic_session_id', $validated['academic_session_id'])->where('form_id', $validated['form_id'] ?? null)->exists()) {
            return back()->withInput()->withErrors(['form_id' => __('There is already a levy for this class that year. Open it to change its amount.')]);
        }

        PtaLevy::create($validated);

        return back()->with('success', __('PTA levy created.'));
    }

    public function destroyLevy(PtaLevy $levy)
    {
        // Its payments would go with it, and receipts were given for them.
        if ($levy->payments()->exists()) {
            return back()->with('error', __('Payments were recorded for this levy, so it is not deleted. Open it to change its amount, or take the payments back first.'));
        }
        $levy->delete();

        return back()->with('success', __('PTA levy deleted.'));
    }

    // ── Announcements ───────────────────────

    public function storeAnnouncement(Request $request)
    {
        $validated = $request->validate([
            'title'                   => ['required', 'string', 'max:200'],
            'body'                    => ['required', 'string', 'max:20000'],
            'scope'                   => ['required', 'in:all,form_specific,class_specific'],
            'target_form_id'          => ['nullable', 'exists:forms,id'],
            'target_class_section_id' => ['nullable', 'exists:class_sections,id'],
            'publish'                 => ['nullable', 'boolean'],
            'expires_at'              => ['nullable', 'date', 'after:today'],
        ]);

        Announcement::create([
            'category_id'             => AnnouncementCategory::pta()?->id,
            'reference'               => Announcement::nextReference(BranchContext::current()),
            'title'                   => $validated['title'],
            'body'                    => $validated['body'],
            'scope'                   => $validated['scope'],
            // A PTA notice is for parents; staff read the notice board.
            'audience'                => Announcement::AUDIENCE_GUARDIANS,
            // Publishing takes the right the publish button asks for.
            'published_at'            => $request->boolean('publish') && $request->user()->can('pta.edit') ? now() : null,
            'expires_at'              => $validated['expires_at'] ?? null,
            'created_by'              => auth()->id(),
        ] + Announcement::targetsFor($validated));

        return back()->with('success', __('Announcement saved.'));
    }

    public function togglePublishAnnouncement(Announcement $announcement)
    {
        $this->ptaNoticeOnly($announcement);
        $announcement->update([
            'published_at' => $announcement->published_at ? null : now(),
        ]);

        return back()->with('success', $announcement->published_at ? __('Announcement published.') : __('Announcement unpublished.'));
    }

    /** The school's other notices are in the same table, and have their own rights. */
    private function ptaNoticeOnly(Announcement $announcement): void
    {
        abort_unless($announcement->category_id !== null && $announcement->category_id === AnnouncementCategory::pta()?->id, 404);
    }

    public function destroyAnnouncement(Announcement $announcement)
    {
        $this->ptaNoticeOnly($announcement);
        $announcement->delete();

        return back()->with('success', __('Announcement deleted.'));
    }

    // ── Meetings ────────────────────────────

    public function storeMeeting(Request $request)
    {
        $validated = $request->validate([
            'title'        => ['required', 'string', 'max:200'],
            'agenda'       => ['nullable', 'string', 'max:20000'],
            'venue'        => ['nullable', 'string', 'max:200'],
            'meeting_date' => ['required', 'date'],
        ]);

        PtaMeeting::create([
            ...$validated,
            'status'     => 'scheduled',
            'created_by' => auth()->id(),
        ]);

        return back()->with('success', __('Meeting scheduled.'));
    }

    public function uploadMinutes(Request $request, PtaMeeting $meeting)
    {
        $request->validate([
            'minutes' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:10240'],
        ]);

        $path = $request->file('minutes')->store('pta-minutes', 'local');

        $meeting->update([
            'minutes_path' => $path,
            'status'       => 'completed',
        ]);

        return back()->with('success', __('Minutes uploaded; meeting marked completed.'));
    }

    public function updateMeetingStatus(Request $request, PtaMeeting $meeting)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:scheduled,completed,cancelled'],
        ]);

        $meeting->update($validated);

        return back()->with('success', __('Meeting status updated.'));
    }

    public function destroyMeeting(PtaMeeting $meeting)
    {
        $meeting->delete();

        return back()->with('success', __('Meeting deleted.'));
    }
}
