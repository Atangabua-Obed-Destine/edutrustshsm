<?php

namespace App\Services;

use App\Models\GceCandidate;
use App\Models\GceCandidateFeeLine;
use App\Models\GceExternalCandidate;
use App\Models\GcePriorResult;
use App\Models\GceRegistrationSession;
use App\Models\GceSubject;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Support\GceCentre;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Entering candidates for a GCE series.
 *
 * The rules the Board actually enforces live here: a series has to be open and
 * its closing date not passed, a candidate carries a legal set of subjects for
 * its level, and a person sits a series once. Getting any of these wrong is
 * discovered by the Board weeks later, when it is expensive to fix, so they
 * are refused up front. A manager with the right may still enter a candidate
 * the rules would refuse, giving the reason, which is kept on the entry.
 *
 * The rules themselves are set on each series (GceRegistrationSession) and on
 * each Board subject (compulsory, allows the 11th, has a practical), never
 * written here by name.
 */
class GceRegistrationService
{
    /**
     * Students who may still be entered for this series.
     *
     * @return Collection<int, StudentEnrollment>
     */
    public function eligible(GceRegistrationSession $session, ?int $classSectionId = null): Collection
    {
        $formIds = $session->forms->pluck('id');

        // A series with no classes attached would otherwise silently offer the
        // whole school.
        if ($formIds->isEmpty()) {
            return collect();
        }

        $registered = $session->candidates()->whereNotNull('student_id')->pluck('student_id');

        return StudentEnrollment::query()
            ->onRoll((int) $session->academic_session_id)
            ->whereHas('classSection', fn ($q) => $q->whereIn('form_id', $formIds))
            ->when($classSectionId, fn ($q) => $q->where('class_section_id', $classSectionId))
            ->whereNotIn('student_id', $registered)
            ->with(['student:id,student_id,first_name,other_names,last_name', 'classSection:id,name,form_id'])
            ->get()
            // A student has one enrollment per term; the candidate is the student.
            ->unique('student_id')
            ->sortBy(fn ($e) => $e->student?->last_name)
            ->values();
    }

    /**
     * Enter a pupil of the school, or an outside candidate.
     *
     * @param  array<int, int>  $gceSubjectIds
     * @param  array{override_reason?: ?string, o_level_equivalent?: ?string}  $options
     *
     * @throws RuntimeException when the entry would be rejected by the Board
     */
    public function register(
        GceRegistrationSession $session,
        Student|GceExternalCandidate $person,
        array $gceSubjectIds,
        ?StudentEnrollment $enrollment = null,
        array $options = []
    ): GceCandidate {
        $external = $person instanceof GceExternalCandidate;

        if ($external && ! GceCentre::enabled()) {
            throw new RuntimeException(__('The school is not set up as an approved GCE centre, so outside candidates cannot be entered.'));
        }

        return DB::transaction(function () use ($session, $person, $external, $enrollment, $gceSubjectIds, $options) {
            // Two people entering at once: the second waits, then sees the first.
            $session = GceRegistrationSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($session);

            $column = $external ? 'gce_external_candidate_id' : 'student_id';
            if ($session->candidates()->where($column, $person->id)->exists()) {
                throw new RuntimeException(__(':name is already entered for this series.', ['name' => $person->full_name]));
            }

            $subjects = $this->subjectsOf($session, $gceSubjectIds);
            $override = $this->judge($session, $subjects, $this->passesOf($person), $this->equivalent($options), $options['override_reason'] ?? null);

            $candidate = GceCandidate::create([
                'branch_id' => $session->branch_id,
                'gce_registration_session_id' => $session->id,
                'student_id' => $external ? null : $person->id,
                'gce_external_candidate_id' => $external ? $person->id : null,
                'student_enrollment_id' => $enrollment?->id,
                'candidate_number' => $this->nextCandidateNumber($session),
                'fee_amount' => 0,
                'amount_paid' => 0,
                'status' => 'draft',
                'registered_by' => auth()->id(),
                'o_level_equivalent' => $this->equivalent($options),
                'override_reason' => $override,
                'override_by' => $override ? auth()->id() : null,
            ]);

            $candidate->subjects()->sync($subjects->pluck('id'));
            $this->price($candidate, $session, $subjects);

            return $candidate->refresh();
        });
    }

    /**
     * Change a candidate's subjects, re-pricing the entry at the prices it
     * was entered at.
     *
     * @param  array<int, int>  $gceSubjectIds
     * @param  array{override_reason?: ?string, o_level_equivalent?: ?string}  $options
     */
    public function updateSubjects(GceCandidate $candidate, array $gceSubjectIds, array $options = []): GceCandidate
    {
        return DB::transaction(function () use ($candidate, $gceSubjectIds, $options) {
            $candidate = GceCandidate::whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $session = $candidate->registrationSession;

            $this->assertOpen($session);
            $this->assertCentreFor($candidate);

            if (in_array($candidate->status, ['confirmed', 'withdrawn'], true)) {
                throw new RuntimeException(__('A :status entry can no longer be changed.', [
                    'status' => __(ucfirst($candidate->status)),
                ]));
            }

            $subjects = $this->subjectsOf($session, $gceSubjectIds);
            // An equivalent already accepted stays unless a manager changes it.
            $may = auth()->user()?->hasPermission('gce-rules.override');
            $equivalent = $may ? $this->equivalent($options) : $candidate->o_level_equivalent;
            $passes = $this->passesOf($candidate->person());
            $override = $this->judge($session, $subjects, $passes, $equivalent, $options['override_reason'] ?? null);

            $candidate->subjects()->sync($subjects->pluck('id'));
            $candidate->update([
                'o_level_equivalent' => $equivalent,
                'override_reason' => $override,
                'override_by' => $override ? auth()->id() : null,
            ]);

            // The fee follows the subjects, so dropping a subject after paying
            // leaves money to give back rather than a silent overcharge.
            $this->price($candidate, $session, $subjects);

            return $candidate->refresh();
        });
    }

    /** Move a candidate along the entry workflow. */
    public function setStatus(GceCandidate $candidate, string $status, ?string $reason = null): GceCandidate
    {
        if (! in_array($status, ['draft', 'submitted', 'confirmed', 'withdrawn'], true)) {
            throw new RuntimeException(__('Unknown entry status.'));
        }

        // Confirmation is the Board accepting the entry, so it should not happen
        // while the school still owes the entry fee.
        if ($status === 'confirmed' && ! $candidate->isPaid()) {
            throw new RuntimeException(__('The entry fee is not fully paid, so this entry cannot be confirmed.'));
        }

        // With the centre off, an outside entry can still be withdrawn, and
        // nothing else: it cannot be brought back to life.
        if ($status !== 'withdrawn') {
            $this->assertCentreFor($candidate);
        }

        if ($status === 'withdrawn' && trim((string) $reason) === '') {
            throw new RuntimeException(__('Say why the entry is withdrawn.'));
        }

        $candidate->update([
            'status' => $status,
            'withdrawn_reason' => $status === 'withdrawn' ? trim((string) $reason) : $candidate->withdrawn_reason,
            'sent_to_board_at' => in_array($status, ['submitted', 'confirmed'], true)
                ? ($candidate->sent_to_board_at ?? now())
                : ($status === 'draft' ? null : $candidate->sent_to_board_at),
        ]);

        return $candidate->refresh();
    }

    /**
     * Candidate numbers run within a series, prefixed by the centre number the
     * Board assigned to the school.
     */
    public function nextCandidateNumber(GceRegistrationSession $session): string
    {
        $prefix = $session->centre_number ? $session->centre_number.'-' : '';

        // Counted across branches: the unique index is on (session, number), so
        // a branch-scoped MAX would hand out a number that already exists.
        $next = \App\Support\NextNumber::take("candidate:{$session->id}", fn () => GceCandidate::withoutBranchScope()
            ->where('gce_registration_session_id', $session->id)
            ->pluck('candidate_number')
            ->filter()
            ->map(fn ($number) => (int) substr((string) $number, strrpos((string) $number, '-') !== false
                ? strrpos((string) $number, '-') + 1
                : 0))->max());

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * What the rules say about a set of subjects, in words; empty when the
     * entry is sound.
     *
     * @param  Collection<int, GceSubject>  $subjects
     * @param  Collection<int, string>  $passes  O Level subjects passed before, lower case
     * @return array<int, string>
     */
    public function problems(GceRegistrationSession $session, Collection $subjects, Collection $passes, ?string $equivalent = null): array
    {
        $problems = [];
        $count = $subjects->count();
        $oLevel = $session->level === 'o_level';

        // Somebody with enough passes already may sit single subjects.
        $single = $oLevel && $session->passes_for_single > 0 && $passes->count() >= $session->passes_for_single;

        if ($count < 1 || (! $single && $count < $session->min_subjects)) {
            $problems[] = __('At least :min subject(s) must be entered for :level.', [
                'min' => $single ? 1 : $session->min_subjects, 'level' => $session->level_label,
            ]);
        }

        // The 11th O Level subject only when a subject that permits it is among them.
        $max = $session->max_subjects + ($oLevel && $subjects->contains('allows_eleventh', true) ? 1 : 0);
        if ($count > $max) {
            $problems[] = __('No more than :max subject(s) may be entered for :level.', [
                'max' => $max, 'level' => $session->level_label,
            ]);
        }

        if ($oLevel && $session->check_compulsory && ! $single) {
            $missing = GceSubject::active()->forLevel('o_level')->where('is_compulsory', true)->orderBy('code')->get()
                ->reject(fn ($s) => $subjects->contains('id', $s->id)
                    || $passes->contains(mb_strtolower(trim($s->name)))
                    || $passes->contains(mb_strtolower(trim($s->code))));
            if ($missing->isNotEmpty()) {
                $problems[] = __('These subjects are compulsory unless a pass is shown: :subjects.', [
                    'subjects' => $missing->pluck('name')->implode(', '),
                ]);
            }
        }

        if (! $oLevel && $session->o_passes_for_a_level > 0 && $passes->count() < $session->o_passes_for_a_level
            && trim((string) $equivalent) === '') {
            $problems[] = __('Advanced Level needs :n O Level passes (:have recorded), or an equivalent the school accepts.', [
                'n' => $session->o_passes_for_a_level, 'have' => $passes->count(),
            ]);
        }

        return $problems;
    }

    /**
     * Distinct O Level subjects passed before, lower case. A Board code
     * counts as its subject's name, so "0530" and "English Language" are one
     * pass, not two.
     *
     * @return Collection<int, string>
     */
    public function passesOf(Student|GceExternalCandidate|null $person): Collection
    {
        if (! $person) {
            return collect();
        }
        $names = GceSubject::forLevel('o_level')->get(['code', 'name'])
            ->mapWithKeys(fn ($s) => [mb_strtolower(trim($s->code)) => mb_strtolower(trim($s->name))]);

        return GcePriorResult::query()
            ->where($person instanceof GceExternalCandidate ? 'gce_external_candidate_id' : 'student_id', $person->id)
            ->where('level', 'o_level')
            ->get()
            ->filter->isPass()
            ->map(fn ($r) => $names[mb_strtolower(trim($r->subject))] ?? mb_strtolower(trim($r->subject)))
            ->unique()
            ->values();
    }

    /**
     * Refuse what the rules refuse, unless a manager overrides with a reason.
     *
     * @return string|null the override reason kept on the entry
     */
    private function judge(GceRegistrationSession $session, Collection $subjects, Collection $passes, ?string $equivalent, ?string $overrideReason): ?string
    {
        $problems = $this->problems($session, $subjects, $passes, $equivalent);
        if ($problems === []) {
            return null;
        }

        $reason = trim((string) $overrideReason);
        if ($reason !== '' && auth()->user()?->hasPermission('gce-rules.override')) {
            return $reason;
        }

        throw new RuntimeException(implode(' ', $problems));
    }

    /**
     * An equivalent to O Level passes counts only when written by a manager
     * who may override the rules: otherwise any word would open A Level.
     */
    private function equivalent(array $options): ?string
    {
        $text = trim((string) ($options['o_level_equivalent'] ?? ''));

        return $text !== '' && auth()->user()?->hasPermission('gce-rules.override') ? $text : null;
    }

    /** @return Collection<int, GceSubject> */
    private function subjectsOf(GceRegistrationSession $session, array $ids): Collection
    {
        return GceSubject::active()
            ->forLevel($session->level)
            ->whereIn('id', array_unique(array_map('intval', $ids)))
            ->get();
    }

    /**
     * Write the entry's fee lines. Prices come from the lines the entry was
     * first priced with, so a later change to the series does not rewrite an
     * entry; only an entry priced before fee lines existed takes the series'.
     */
    private function price(GceCandidate $candidate, GceRegistrationSession $session, Collection $subjects): void
    {
        $old = $candidate->feeLines()->get()->keyBy('kind');
        $fresh = $old->isEmpty() || $old->has('registered');
        $unit = fn (string $kind, float $now) => $fresh ? $now : (float) ($old[$kind]->unit_amount ?? $now);
        $service = $candidate->isExternal() ? (float) $session->service_charge_external : (float) $session->service_charge_pupil;
        $practicals = $subjects->where('has_practical', true)->count();

        $lines = [
            ['base', __('Registration fee'), 1, $unit('base', (float) $session->base_fee), true],
            ['subject', __('Subjects'), $subjects->count(), $unit('subject', (float) $session->fee_per_subject), true],
            ['practical', __('Practical subjects'), $practicals, $unit('practical', (float) $session->practical_fee), true],
            ['g3', __('Form G3 franking'), 1, $unit('g3', (float) $session->g3_fee), true],
            ['service', __('School service charge'), 1, $unit('service', $service), false],
        ];

        $candidate->feeLines()->delete();
        $total = 0.0;
        foreach ($lines as [$kind, $label, $quantity, $price, $board]) {
            $amount = round($quantity * $price, 2);
            // A line the series does not charge is left off; an unchanged
            // price of zero would only clutter the slip.
            if ($amount <= 0 && ! in_array($kind, ['base', 'subject'], true)) {
                continue;
            }
            GceCandidateFeeLine::create([
                'gce_candidate_id' => $candidate->id, 'kind' => $kind, 'label' => $label,
                'quantity' => $quantity, 'unit_amount' => $price, 'amount' => $amount, 'for_board' => $board,
            ]);
            $total += $amount;
        }

        $candidate->update(['fee_amount' => round($total, 2)]);
    }

    private function assertCentreFor(GceCandidate $candidate): void
    {
        if ($candidate->isExternal() && ! GceCentre::enabled()) {
            throw new RuntimeException(__('The school is not an approved GCE centre at the moment, so an outside candidate\'s entry can only be withdrawn.'));
        }
    }

    private function assertOpen(GceRegistrationSession $session): void
    {
        if ($session->status === 'open' && $session->pastClosing()) {
            throw new RuntimeException(__('The closing date of this series (:date) has passed, so entries cannot be changed.', [
                'date' => format_date($session->closes_on),
            ]));
        }

        if (! $session->isOpen()) {
            throw new RuntimeException(__('This series is :status, so entries cannot be changed.', [
                'status' => __(ucfirst($session->status)),
            ]));
        }
    }
}
