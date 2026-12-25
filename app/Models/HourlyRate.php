<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * One rate on the school's hourly rate card.
 *
 * Every condition is optional: a rate with none applies to anybody, a rate
 * naming a class applies only to hours taught in it, and so on. When several
 * rates fit a line of hours, HourlyRateResolver picks one; see there for the
 * order.
 */
class HourlyRate extends Model
{
    use Auditable;

    protected $fillable = [
        'user_id', 'level', 'form_id', 'activity', 'rate', 'effective_from', 'note', 'status', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['rate' => 'float', 'effective_from' => 'date', 'status' => 'boolean'];
    }

    /**
     * What staff can be paid for by the hour. The unit says what the quantity
     * on a line counts: only hours are added up as hours worked.
     */
    public const ACTIVITIES = [
        'lesson' => ['label' => 'Lesson', 'unit' => 'hour'],
        'practical' => ['label' => 'Practical / lab', 'unit' => 'hour'],
        'revision' => ['label' => 'Revision / extra class', 'unit' => 'hour'],
        'supervision' => ['label' => 'Supervision (study hall, clubs)', 'unit' => 'hour'],
        'invigilation' => ['label' => 'Invigilation', 'unit' => 'hour'],
        'marking' => ['label' => 'Marking scripts', 'unit' => 'script'],
        'other' => ['label' => 'Other duty', 'unit' => 'unit'],
    ];

    public const UNITS = [
        'hour' => ['many' => 'hours', 'column' => 'Hours'],
        'script' => ['many' => 'scripts', 'column' => 'Scripts'],
        'unit' => ['many' => 'units', 'column' => 'Quantity'],
    ];

    public static function activityLabel(?string $activity): string
    {
        return __(self::ACTIVITIES[$activity]['label'] ?? ucfirst((string) $activity));
    }

    public static function unitOf(?string $activity): string
    {
        return self::ACTIVITIES[$activity]['unit'] ?? 'unit';
    }

    /** "12", "7.5": a quantity without needless zeros. */
    public static function plain(float|string|null $quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 2, '.', ''), '0'), '.');
    }

    /**
     * A number as it is typed here: "2,500" and "2 500" are two thousand five
     * hundred, "1,5" and "1.5" are one and a half. An amount of money may also
     * be written "2.500"; nobody is paid two francs fifty an hour. With both
     * marks ("2.500,00", "2,500.00") the last one is the decimal mark, and
     * "0,5" can only be a half. Null when nothing was typed, false when it is
     * not a number.
     */
    public static function typed(mixed $raw, bool $money = false): float|false|null
    {
        $raw = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim((string) $raw));
        if ($raw === '') {
            return null;
        }
        if (str_contains($raw, '.') && str_contains($raw, ',')) {
            $decimal = strrpos($raw, '.') > strrpos($raw, ',') ? '.' : ',';
            $raw = str_replace(',', '.', str_replace($decimal === '.' ? ',' : '.', '', $raw));
        } elseif (preg_match('/^-?0,\d+$/', $raw)) {
            $raw = str_replace(',', '.', $raw);
        }
        if ($money && preg_match('/^\d{1,3}(\.\d{3})+$/', $raw)) {
            $raw = str_replace('.', '', $raw);
        }
        $raw = preg_match('/^-?\d+,\d{1,2}$/', $raw) ? str_replace(',', '.', $raw) : str_replace(',', '', $raw);

        return is_numeric($raw) ? (float) $raw : false;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function form()
    {
        return $this->belongsTo(Form::class);
    }

    public function hourLines()
    {
        return $this->hasMany(PayrollHourLine::class);
    }

    /** The conditions in words, e.g. "Form 1 · Lesson". */
    public function conditionsLabel(): string
    {
        $parts = array_filter([
            $this->user_id ? ($this->user?->full_name ?? '#'.$this->user_id) : null,
            $this->form_id ? ($this->form?->name ?? '#'.$this->form_id) : ($this->level ? Form::levelLabel($this->level) : null),
            $this->activity ? self::activityLabel($this->activity) : null,
        ]);

        return $parts ? implode(' · ', $parts) : __('Everyone, every class');
    }
}
