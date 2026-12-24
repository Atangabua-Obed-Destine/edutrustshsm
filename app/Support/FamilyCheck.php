<?php

namespace App\Support;

use App\Models\Guardian;
use App\Services\GuardianResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Every family record holding two or more children, for a person to check by
 * eye (paxhitestbed round 4, R6).
 *
 * Until 23 December 2026 any shared phone, the emergency contact's included,
 * made two families one. A child joined that way usually sits under a first
 * family that has a phone of its own, so the list cannot stop at records
 * without one. Records with children of different surnames come first. Why
 * a child was joined was never recorded, so the reasons shown are what the
 * record itself still tells. Nothing here changes data.
 */
class FamilyCheck
{
    /** The day an emergency number stopped being enough to join families. */
    public const RULE_CHANGED = '2026-12-23';

    private const OWN_CONTACT = ['guardian_phone', 'father_phone', 'mother_phone', 'guardian_email', 'father_email', 'mother_email'];

    private const PHONES = ['guardian_phone', 'father_phone', 'mother_phone', 'emergency_contact_phone'];

    public static function families(): Collection
    {
        $guardians = Guardian::withCount('students')
            ->with(['students' => fn ($q) => $q->withCount('guardians')->orderBy('guardian_student.created_at')->orderBy('guardian_student.id')])
            ->get();

        // Which records give each phone number, whatever the column.
        $phoneOwners = [];
        foreach ($guardians as $g) {
            foreach (self::PHONES as $column) {
                if ($phone = GuardianResolver::normalisePhone($g->{$column})) {
                    $phoneOwners[$phone][$g->id] = true;
                }
            }
        }

        $changed = Carbon::parse(self::RULE_CHANGED);

        return $guardians->filter(fn (Guardian $g) => $g->students_count > 1)->map(function (Guardian $g) use ($phoneOwners, $changed) {
            $surname = fn ($s) => mb_strtolower(trim((string) $s->last_name));
            $surnames = $g->students->map($surname);
            $mixed = $surnames->unique()->count() > 1;
            $usual = $surnames->countBy()->sortDesc()->keys()->first();

            $children = $g->students->map(fn ($s) => [
                'student' => $s,
                'odd_surname' => $mixed && $surname($s) !== $usual,
                'linked_on' => $s->pivot->created_at,
                'old_rule' => $s->pivot->created_at !== null && $s->pivot->created_at->lt($changed),
                'other_adults' => max(0, $s->guardians_count - 1),
            ]);

            $reasons = [];
            $hasOwnContact = collect(self::OWN_CONTACT)->contains(fn ($c) => filled($g->{$c}));
            if (! $hasOwnContact) {
                $reasons[] = __('No parent phone or e-mail on this record: only the emergency contact can have joined these children.');
            }

            $emergency = GuardianResolver::normalisePhone($g->emergency_contact_phone);
            $alsoOn = $emergency ? count(array_diff_key($phoneOwners[$emergency] ?? [], [$g->id => true])) : 0;
            if ($alsoOn > 0) {
                $reasons[] = trans_choice('{1} Its emergency number is also on 1 other family record.|[2,*] Its emergency number is also on :count other family records.', $alsoOn, ['count' => $alsoOn]);
            }

            if ($emergency && $children->skip(1)->contains('old_rule', true)) {
                $reasons[] = __('Children were added before 23 December 2026, when a matching emergency number alone joined two families.');
            }

            return [
                'guardian' => $g,
                'children' => $children,
                'mixed_surnames' => $mixed,
                'reasons' => $reasons,
            ];
        })->sort(function ($a, $b) {
            return [$b['mixed_surnames'], count($b['reasons']), $b['guardian']->students_count, $a['guardian']->id]
                <=> [$a['mixed_surnames'], count($a['reasons']), $a['guardian']->students_count, $b['guardian']->id];
        })->values();
    }
}
