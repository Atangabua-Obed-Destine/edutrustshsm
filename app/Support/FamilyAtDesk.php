<?php

namespace App\Support;

use App\Models\Guardian;
use App\Models\Student;
use App\Services\GuardianResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The pupils a bursar means by what the family says at the counter: a name, a
 * matricule or the parent's phone, and with them their brothers and sisters
 * (round 4 review, section 5, 2).
 */
class FamilyAtDesk
{
    /** More pupils than this is a common name, not a family. */
    public const FAMILY = 6;

    private const PHONES = ['guardian_phone', 'father_phone', 'mother_phone', 'emergency_contact_phone'];

    /** @return Collection<int, Student> */
    public static function find(string $words): Collection
    {
        $digits = preg_match('/^[\d\s+().\/-]+$/', $words) ? (string) GuardianResolver::normalisePhone($words) : '';

        return Student::query()
            ->where(function ($q) use ($words, $digits) {
                $q->where(fn ($q) => Search::apply($q, $words, ['student_id', 'first_name', 'last_name', 'other_names']));
                if (strlen($digits) >= 6) {
                    $parents = Guardian::query()->select('id')->where(function ($g) use ($digits) {
                        foreach (self::PHONES as $column) {
                            // Written however the clerk typed it: 677 12 34 56, 677-12-34-56.
                            $g->orWhereRaw("REPLACE(REPLACE(REPLACE({$column}, ' ', ''), '-', ''), '.', '') LIKE ?", ['%'.$digits.'%']);
                        }
                    });
                    $q->orWhereIn('guardian_id', $parents)
                        ->orWhereIn('id', DB::table('guardian_student')->select('student_id')->whereIn('guardian_id', clone $parents));
                }
            })
            ->orderBy('last_name')->orderBy('first_name')->limit(50)->get();
    }

    /**
     * The brothers and sisters of the pupils found: those who share a parent
     * with them, still at school or still owing.
     *
     * @param  Collection<int, Student>  $found
     * @return Collection<int, Student>
     */
    public static function kin(Collection $found): Collection
    {
        if ($found->isEmpty() || $found->count() > self::FAMILY) {
            return collect();
        }

        $parents = DB::table('guardian_student')->whereIn('student_id', $found->pluck('id'))->pluck('guardian_id')
            ->merge($found->pluck('guardian_id'))->filter()->unique()->values();

        return Student::query()
            ->whereNotIn('id', $found->pluck('id'))
            ->where(fn ($q) => $q->whereIn('guardian_id', $parents)
                ->orWhereIn('id', DB::table('guardian_student')->select('student_id')->whereIn('guardian_id', $parents)))
            ->where(fn ($q) => $q->where('status', 'active')
                ->orWhereHas('enrollments', fn ($q) => $q->whereHas('fees', fn ($q) => $q->where('balance', '>', 0))))
            ->orderBy('last_name')->orderBy('first_name')->limit(12)->get();
    }
}
