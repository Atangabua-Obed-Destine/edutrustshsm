<?php

namespace App\Services;

use App\Models\Form;
use App\Models\HourlyRate;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The rate a line of hours is paid at, when none is typed on the payslip
 * (paxhitestbed's order):
 *
 *  1. a rate on the rate card for this member of staff (the most specific one
 *     that fits the line: class, then cycle, then what the hours were for);
 *  2. the hourly rate on the staff record, for staff paid by the hour;
 *  3. a rate on the rate card for everybody (again the most specific).
 *
 * So a teacher's own agreed rate beats the school's general rates. A fixed
 * salary is a monthly amount, never an hourly rate, so for salaried staff
 * step 2 is skipped.
 *
 * What is not counted in hours (scripts marked, other duties) is never paid
 * at a rate per hour: only a rate the card gives for that very activity
 * applies, the person's own first. Without one, the rate is typed on the line.
 *
 * Only rates in force for the month count: no start date, or a start date on
 * or before the month's last day. Between two rates with the same conditions
 * the later start date wins.
 */
class HourlyRateResolver
{
    /** How much each condition makes a rate more specific. */
    private const WEIGHT = ['form_id' => 8, 'level' => 4, 'activity' => 1];

    /** @var array<string, Collection> rates in force, per month */
    private array $rates = [];

    /** @var array<int, ?string> */
    private array $levels = [];

    /** @return array{rate: ?float, source: ?string, rule: ?HourlyRate, label: string} */
    public function resolve(User $staff, ?int $formId, string $activity, CarbonInterface $month): array
    {
        $line = [
            'form_id' => $formId,
            'level' => $formId ? ($this->levels[$formId] ??= Form::withoutGlobalScopes()->whereKey($formId)->value('level')) : null,
            'activity' => $activity,
        ];
        $inForce = $this->inForce($month);

        if (HourlyRate::unitOf($activity) !== 'hour') {
            $forIt = $inForce->where('activity', $activity);
            $rate = $this->best($forIt->where('user_id', $staff->id), $line) ?? $this->best($forIt->whereNull('user_id'), $line);

            return $rate ? $this->fromCard($rate) : ['rate' => null, 'source' => null, 'rule' => null, 'label' => __('No rate found')];
        }

        if ($own = $this->best($inForce->where('user_id', $staff->id), $line)) {
            return $this->fromCard($own);
        }
        if ((int) $staff->salary_type === 2 && (float) $staff->basic_salary > 0) {
            return ['rate' => round((float) $staff->basic_salary, 2), 'source' => 'staff', 'rule' => null, 'label' => __('Hourly rate on the staff record')];
        }
        if ($general = $this->best($inForce->whereNull('user_id'), $line)) {
            return $this->fromCard($general);
        }

        return ['rate' => null, 'source' => null, 'rule' => null, 'label' => __('No rate found')];
    }

    /** @return array{rate: float, source: string, rule: HourlyRate, label: string} */
    private function fromCard(HourlyRate $rate): array
    {
        return ['rate' => (float) $rate->rate, 'source' => 'card', 'rule' => $rate, 'label' => __('Rate card: :c', ['c' => $rate->conditionsLabel()])];
    }

    private function inForce(CarbonInterface $month): Collection
    {
        return $this->rates[$month->format('Y-m')] ??= HourlyRate::with(['user', 'form'])
            ->where('status', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $month->copy()->endOfMonth()->toDateString()))
            ->get();
    }

    /** The most specific rate whose every condition fits the line. */
    private function best(Collection $rates, array $line): ?HourlyRate
    {
        $score = fn (HourlyRate $r) => array_sum(array_map(fn ($field, $w) => $r->{$field} !== null ? $w : 0, array_keys(self::WEIGHT), self::WEIGHT));

        return $rates
            ->filter(fn (HourlyRate $r) => collect(array_keys(self::WEIGHT))
                ->every(fn ($field) => $r->{$field} === null || (string) $r->{$field} === (string) $line[$field]))
            ->sort(fn (HourlyRate $a, HourlyRate $b) => [$score($b), $b->effective_from?->timestamp ?? 0, $b->id]
                <=> [$score($a), $a->effective_from?->timestamp ?? 0, $a->id])
            ->first();
    }
}
