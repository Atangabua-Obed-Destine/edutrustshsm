<?php

namespace App\Http\Controllers\ParentPortal;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementCategory;
use App\Models\PtaLevy;
use App\Models\PtaMeeting;
use App\Support\ParentContext;

class ParentPtaController extends Controller
{
    /** PTA hub: next meeting, latest announcements, per-child levy status. */
    public function index()
    {
        $guardian = ParentContext::guardian();
        $children = ParentContext::children();

        $announcements = $this->announcementsFor($children)->take(5);
        $nextMeeting = PtaMeeting::upcoming()->orderBy('meeting_date')->first();
        $levyStatus = $this->levyStatusFor($children);

        return view('parent.pta.index', compact('announcements', 'nextMeeting', 'levyStatus', 'children'));
    }

    public function announcements()
    {
        $children = ParentContext::children();
        $announcements = $this->announcementsFor($children);

        return view('parent.pta.announcements', compact('announcements'));
    }

    public function meetings()
    {
        $upcoming = PtaMeeting::where('status', 'scheduled')
            ->where('meeting_date', '>=', now())
            ->orderBy('meeting_date')
            ->get();

        $past = PtaMeeting::where(fn ($q) => $q->where('status', 'completed')->orWhere('meeting_date', '<', now()))
            ->orderByDesc('meeting_date')
            ->get();

        return view('parent.pta.meetings', compact('upcoming', 'past'));
    }

    public function levies()
    {
        $children = ParentContext::children();
        $levyStatus = $this->levyStatusFor($children);

        return view('parent.pta.levies', compact('levyStatus', 'children'));
    }

    /**
     * Published announcements relevant to this guardian's children:
     * audience=all, or matching one of the children's current form/class.
     */
    protected function announcementsFor($children)
    {
        return Announcement::published()
            ->inCategory(AnnouncementCategory::PTA)
            ->forGuardians()
            ->addressedToChildren($children)
            ->orderByDesc('published_at')
            ->get();
    }

    /**
     * For each child: the applicable PTA levy for their current session/form and
     * how much has been verified-paid.
     *
     * @return array<int, array>
     */
    protected function levyStatusFor($children): array
    {
        $status = [];

        foreach ($children as $child) {
            $enrollment = $child->currentEnrollment;
            if (! $enrollment) {
                continue;
            }

            $levy = PtaLevy::askedOf($enrollment);

            if (! $levy) {
                continue;
            }

            $payments = $levy->payments()->received()->where('student_id', $child->id)->orderBy('payment_date')->orderBy('id')->get();
            $paid = $payments->sum('amount_paid');

            $status[$child->id] = [
                'student' => $child,
                'levy'    => $levy,
                'payments' => $payments,
                'paid'    => (float) $paid,
                'balance' => max(0, (float) $levy->amount - (float) $paid),
            ];
        }

        return $status;
    }
}
