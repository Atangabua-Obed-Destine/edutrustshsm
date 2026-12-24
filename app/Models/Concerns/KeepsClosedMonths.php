<?php

namespace App\Models\Concerns;

use App\Support\ClosedMonth;

/**
 * A money record dated in a closed month is neither deleted nor changed in
 * what moves money. Its title, note or attachment can still be corrected.
 */
trait KeepsClosedMonths
{
    /** The column that dates the record. */
    abstract public static function moneyDate(): string;

    /** @return list<string> the columns that move money */
    abstract public static function moneyFields(): array;

    public static function bootKeepsClosedMonths(): void
    {
        static::updating(function ($record) {
            if ($record->movesMoney()) {
                ClosedMonth::keep($record->getOriginal(static::moneyDate()));
                ClosedMonth::keep($record->{static::moneyDate()});
            }
        });
        static::deleting(fn ($record) => ClosedMonth::keep($record->getOriginal(static::moneyDate())));
    }

    /** Whether the changes not yet saved move money. */
    public function movesMoney(): bool
    {
        return $this->isDirty(static::moneyFields());
    }
}
