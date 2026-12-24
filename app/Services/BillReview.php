<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClassSection;
use App\Models\Stream;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a change of class, stream or residence means for the bill (round 4, M2).
 *
 * The bill never followed the pupil and nobody was told. It still does not
 * change by itself: a school may charge the new price for the year, for the
 * terms left, or not at all. So the change is kept as an open question on the
 * enrolment, shown to whoever keeps the fees, until each line is answered.
 *
 * Only fees whose class price differs between the two places are in question,
 * and those the class charges that were never billed. A fee given to one pupil
 * alone, or a price corrected for them on a fee that costs the same in both
 * places, is not.
 */
class BillReview
{
    public function __construct(private FeeAdjustment $adjust)
    {
    }

    /** @return array{class_section_id: ?int, stream_id: ?int, residence_type: ?string} */
    public static function placeOf(array $attributes): array
    {
        return [
            'class_section_id' => isset($attributes['class_section_id']) ? (int) $attributes['class_section_id'] : null,
            'stream_id' => isset($attributes['stream_id']) ? (int) $attributes['stream_id'] : null,
            'residence_type' => $attributes['residence_type'] ?? null,
        ];
    }

    /**
     * The pupil is no longer where the bill was made for.
     *
     * @param  array  $from  placeOf() the enrolment before the change
     */
    public function raise(StudentEnrollment $place, array $from): void
    {
        // Never billed: the old class had no prices. Bill the new one.
        if (! $place->fees()->exists()) {
            $place->syncFees();
            $this->store($place, null);

            return;
        }

        // Changed twice before anybody decided: the bill is still the first one.
        $from = ($place->bill_review ?: []) + $from + ['since' => now()->toDateString(), 'by' => auth()->id()];
        $this->store($place, $this->lines($place, $from)->isEmpty() ? null : $from);
    }

    /**
     * The fees in question.
     *
     * @return Collection<int, array{category: \App\Models\FeeCategory, fee: ?StudentFee, now: float, new: float, paid: float, blocked: ?string}>
     *         keyed by fee category
     */
    public function lines(StudentEnrollment $place, ?array $from = null): Collection
    {
        $from ??= $place->bill_review;
        if (! $from) {
            return collect();
        }

        $before = StudentEnrollment::pricesFor($place->academic_session_id, $from['class_section_id'], $from['stream_id'], $from['residence_type']);
        $after = StudentEnrollment::pricesFor($place->academic_session_id, $place->class_section_id, $place->stream_id, $place->residence_type);
        $billed = $place->fees()->with('feeCategory')->orderBy('id')->get()->unique('fee_category_id')->keyBy('fee_category_id');

        return $before->keys()->merge($after->keys())->unique()
            ->mapWithKeys(function ($id) use ($before, $after, $billed) {
                $fee = $billed->get($id);
                $new = (float) ($after->get($id)?->amount ?? 0);
                $now = (float) ($fee?->original_amount ?? 0);

                // The same price in both classes is no question, unless it was
                // added after the pupil was billed: then nobody ever asked.
                if ($now === $new || ($fee && (float) ($before->get($id)?->amount ?? 0) === $new)) {
                    return [];
                }

                return [$id => [
                    'category' => ($after->get($id) ?? $before->get($id))->feeCategory,
                    'fee' => $fee, 'now' => $now, 'new' => $new, 'paid' => (float) ($fee?->paid_amount ?? 0),
                    'blocked' => $fee && $this->adjust->onActivePlan($fee) ? __('On a payment plan: cancel the plan first, or keep the bill.') : null,
                ]];
            })
            ->sortBy(fn (array $line) => $line['category']->name);
    }

    /**
     * What a line comes to on the bill at this price: after the discounts the
     * pupil holds, and what was waived.
     */
    public function net(StudentEnrollment $place, array $line, int $categoryId, float $price): float
    {
        $fee = $line['fee'] ?? new StudentFee(['student_enrollment_id' => $place->id, 'fee_category_id' => $categoryId]);
        if ($price === $line['now']) {
            return (float) $fee->net_amount;
        }
        $discount = \App\Models\FeeDiscount::takenOff($fee, $price) ?? min((float) $fee->discount_amount, $price);

        return max(0, $price - $discount - min((float) $fee->waiver_amount, $price) + ($price > 0 ? (float) $fee->fine_amount : 0));
    }

    /** The smallest coin a family is likely to have. */
    private const COIN = 25;

    /** The old price for the terms before $fromTerm, the new one from there on. */
    public static function share(float $now, float $new, int $fromTerm, Collection $terms): float
    {
        $count = max(1, $terms->count());
        $before = $terms->filter(fn (Term $t) => (int) $t->term_number < $fromTerm)->count();

        // One price for the whole year needs no rounding, whatever it is.
        return match (true) {
            $before === 0 => $new,
            $before === $count => $now,
            default => round(($now * $before / $count + $new * ($count - $before) / $count) / self::COIN) * self::COIN,
        };
    }

    /**
     * @param  array<int, string>  $choices  fee category => keep | new | share
     */
    public function decide(StudentEnrollment $place, array $choices, int $fromTerm, string $reason): void
    {
        $terms = Term::orderBy('term_number')->get();
        $done = [];

        DB::transaction(function () use ($place, $choices, $fromTerm, $reason, $terms, &$done) {
            // What goes up first: money freed by a fee that goes down can
            // then settle it.
            foreach ($this->lines($place)->sortByDesc(fn ($l) => $l['new'] - $l['now']) as $id => $line) {
                $amount = match ($choices[$id] ?? 'keep') {
                    'new' => $line['new'],
                    'share' => self::share($line['now'], $line['new'], $fromTerm, $terms),
                    default => $line['now'],
                };
                $done[$line['category']->name] = ['from' => $line['now'], 'to' => $amount];

                if ($amount === $line['now']) {
                    continue;
                }
                $line['fee']
                    ? $this->adjust->reprice($line['fee'], $amount, $reason)
                    : $this->adjust->bill($place, $line['category'], $amount, $reason);
            }

            $was = $place->bill_review;
            $this->store($place, null);
            AuditLog::log('bill_reviewed', StudentEnrollment::class, $place->id, $was, ['reason' => $reason, 'fees' => $done]);
        });
    }

    /** "P3A, day" — the place in words. */
    public static function inWords(array $place): string
    {
        return collect([
            ClassSection::whereKey($place['class_section_id'] ?? null)->value('name'),
            Stream::whereKey($place['stream_id'] ?? null)->value('name'),
            self::residence($place['residence_type'] ?? null),
        ])->filter()->implode(', ');
    }

    public static function residence(?string $type): ?string
    {
        return match ($type) {
            'day' => __('day pupil'),
            'boarding' => __('boarder'),
            'half_boarding' => __('half boarder'),
            default => null,
        };
    }

    public function store(StudentEnrollment $place, ?array $review): void
    {
        // Written past the model: this runs inside its own "updated" event.
        StudentEnrollment::whereKey($place->id)->update(['bill_review' => $review ? json_encode($review) : null]);
        $place->setAttribute('bill_review', $review)->syncOriginalAttribute('bill_review');
    }
}
