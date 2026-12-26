<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * "Ask" in the activity bubble, for each portal: on or off, and how many
 * questions a person may put in a day. One row for the whole school: an
 * applicant belongs to no branch, so the settings kept by branch cannot serve.
 */
class ActivitySetting extends Model
{
    use Auditable;

    protected $fillable = ['ask_staff', 'ask_parent', 'ask_applicant', 'limit_staff', 'limit_parent', 'limit_applicant', 'updated_by'];

    protected $attributes = [
        'ask_staff' => false, 'ask_parent' => false, 'ask_applicant' => false,
        'limit_staff' => 30, 'limit_parent' => 15, 'limit_applicant' => 10,
    ];

    protected function casts(): array
    {
        return [
            'ask_staff' => 'boolean', 'ask_parent' => 'boolean', 'ask_applicant' => 'boolean',
            'limit_staff' => 'integer', 'limit_parent' => 'integer', 'limit_applicant' => 'integer',
        ];
    }

    /** The row, or the standing choices of a school that has not opened the screen yet. */
    public static function current(): self
    {
        return static::query()->first() ?? new self();
    }

    public function askOn(string $portal): bool
    {
        return (bool) $this->{'ask_'.$portal};
    }

    public function limitFor(string $portal): int
    {
        return max(1, (int) $this->{'limit_'.$portal});
    }
}
