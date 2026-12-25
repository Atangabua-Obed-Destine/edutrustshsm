<?php

namespace App\Http\Controllers\ParentPortal;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\StudentFee;
use App\Support\ParentContext;

class ParentDashboardController extends Controller
{
    public function index()
    {
        $guardian = ParentContext::guardian();

        $children = $guardian->portalStudents()
            ->with(['currentEnrollment.classSection.form', 'currentEnrollment.stream'])
            ->orderBy('first_name')
            ->get();

        // A pupil who finished school keeps the class they finished in: "Not
        // enrolled" would tell the family before the results are out.
        foreach ($children->where('status', 'graduated')->whereNull('currentEnrollment') as $child) {
            $child->setRelation('currentEnrollment', $child->enrollments()->with(['classSection.form', 'stream', 'academicSession'])->get()
                ->sortBy(fn ($place) => [$place->academicSession?->start_date?->timestamp ?? 0, $place->id])->last());
        }

        // Per-child fee snapshot (outstanding balance across all fees of the current enrollment).
        $feeSnapshots = [];
        foreach ($children as $child) {
            $enrollment = $child->payingEnrollment();
            $balance = 0;
            $netTotal = 0;
            $paidTotal = 0;

            if ($enrollment) {
                $fees = StudentFee::owedOn($enrollment)->get();
                $netTotal = $fees->sum('net_amount');
                $paidTotal = $fees->sum('paid_amount');
                $balance = $fees->sum('balance');
            }

            $feeSnapshots[$child->id] = [
                'net'     => $netTotal,
                'paid'    => $paidTotal,
                'balance' => $balance,
                'percent' => $netTotal > 0 ? round(($paidTotal / $netTotal) * 100) : 0,
            ];
        }

        return view('parent.dashboard', compact('guardian', 'children', 'feeSnapshots'));
    }
}
