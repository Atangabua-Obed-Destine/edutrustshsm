<?php

namespace App\Services\Migration;

use App\Models\Guardian;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Printed slips that let every parent open their portal, for a school whose
 * parents mostly have no email on file. Each slip carries a link and its QR
 * code; the parent opens it, chooses the email and password they will log in
 * with (ParentAuthController::claim), and sees their children. A slip works
 * for DAYS days; a parent who already has a login gets no slip.
 */
class ParentSlips
{
    public const DAYS = 30;

    /** @return Collection<int, Guardian> the parents of the pupils on the roll this term (of one class, if given) */
    public function parents(?int $classId = null): Collection
    {
        $term = Term::current();
        $pupils = StudentEnrollment::where('status', 'active')->when($term, fn ($q) => $q->where('term_id', $term->id))
            ->when($classId, fn ($q) => $q->where('class_section_id', $classId))->pluck('student_id');
        $viaPivot = \Illuminate\Support\Facades\DB::table('guardian_student')->whereIn('student_id', $pupils)->pluck('guardian_id');
        $viaColumn = Student::whereIn('id', $pupils)->whereNotNull('guardian_id')->pluck('guardian_id');

        return Guardian::whereIn('id', $viaPivot->merge($viaColumn)->unique())
            ->with(['students' => fn ($q) => $q->orderBy('last_name')])->get()
            ->each(function (Guardian $g) use ($pupils) {
                // A child linked only by students.guardian_id still belongs on the slip.
                $more = Student::where('guardian_id', $g->id)->whereIn('id', $pupils)->get();
                $g->setRelation('students', $g->students->merge($more)->unique('id')->whereIn('id', $pupils->all())->values());
            })
            ->sortBy(fn ($g) => $g->students->first()?->last_name)->values();
    }

    /**
     * A fresh link for each parent without a login, valid DAYS days.
     *
     * @return Collection<int, array{guardian: Guardian, link: string}>
     */
    public function issue(?int $classId = null): Collection
    {
        $slips = $this->parents($classId)->filter(fn (Guardian $g) => empty($g->password))->map(function (Guardian $g) {
            if (! $g->inviteIsValid() || $g->invite_expires_at->lt(now()->addDays(self::DAYS - 1))) {
                $g->forceFill(['portal_access' => true, 'invite_token' => Str::random(48), 'invite_expires_at' => now()->addDays(self::DAYS)])->save();
            }

            return ['guardian' => $g, 'link' => route('parent.claim', ['token' => $g->invite_token])];
        })->values();

        \App\Models\AuditLog::log('parent_slips_printed', Guardian::class, null, null, ['class_section_id' => $classId, 'slips' => $slips->count()]);

        return $slips;
    }
}
