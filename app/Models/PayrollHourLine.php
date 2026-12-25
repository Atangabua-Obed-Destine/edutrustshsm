<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Hours (or scripts, or other units) a payslip pays for, from the staff
 * member's signed claim form: one subject and class per line, with the rate
 * that was used and where it came from.
 */
class PayrollHourLine extends Model
{
    protected $fillable = [
        'payroll_id', 'subject_id', 'form_id', 'activity', 'quantity', 'rate', 'amount',
        'rate_source', 'hourly_rate_id', 'card_rate', 'note', 'sort',
    ];

    /** Where a line's rate came from. */
    public const SOURCES = [
        'card' => 'Rate card',
        'staff' => 'Staff record',
        'typed' => 'Typed on the payslip',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'rate' => 'float', 'amount' => 'float', 'card_rate' => 'float'];
    }

    public function payroll()
    {
        return $this->belongsTo(Payroll::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function form()
    {
        return $this->belongsTo(Form::class);
    }

    public function unit(): string
    {
        return HourlyRate::unitOf($this->activity);
    }

    /** "Lesson · Mathematics (Form 1)" */
    public function label(): string
    {
        return self::describe($this->activity, $this->subject, $this->form);
    }

    public static function describe(?string $activity, ?Subject $subject, ?Form $form): string
    {
        return HourlyRate::activityLabel($activity)
            .($subject ? ' · '.$subject->name : '')
            .($form ? ' ('.$form->name.')' : '');
    }

    /** "12 h × 2 500" */
    public function quantityLabel(): string
    {
        $unit = $this->unit() === 'hour' ? 'h' : __(HourlyRate::UNITS[$this->unit()]['many']);

        return HourlyRate::plain($this->quantity).' '.$unit.' × '.format_amount($this->rate);
    }
}
