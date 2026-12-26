<?php

namespace App\Support;

use App\Models\Announcement;
use App\Models\ClassSection;
use App\Models\Event;
use App\Models\Form;
use App\Models\GceCandidate;
use App\Models\GceRegistrationSession;
use App\Models\GceSubject;
use App\Models\Guardian;
use App\Models\Stream;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Subject;
use App\Models\TermResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * The school level a record belongs to: a receipt is of a pupil of Class 1, a
 * council of Form 3.
 *
 * A school that runs both levels works in one of them at a time, chosen in the
 * header. A page about one child, class or bill follows that record instead:
 * its class is in the lists offered, and the child is called a pupil or a
 * student as the level has it.
 */
class LevelOfRecord
{
    /** What a page may be asked for by number, beside the record in its address. */
    private const ASKED_FOR = [
        'class_section_id' => ClassSection::class, 'form_id' => Form::class, 'student_id' => Student::class,
        'student_enrollment_id' => StudentEnrollment::class, 'enrollment_id' => StudentEnrollment::class, 'student_fee_id' => StudentFee::class,
    ];

    /** Many at once: the cards of a class, printed together. Each with the way to its class. */
    private const MANY = [
        'term_result_ids' => [TermResult::class, 'enrollment.classSection.form'],
        'enrollment_ids' => [StudentEnrollment::class, 'classSection.form'],
        'student_ids' => [Student::class, 'openEnrollment.classSection.form'],
    ];

    /** The way from a record to its class, the nearest first. */
    private const BY = ['classSection', 'form', 'enrollment', 'studentFee', 'student', 'credit', 'studentCredit', 'levy'];

    public static function onPage(Request $request): ?string
    {
        foreach ($request->route()?->parameters() ?? [] as $record) {
            if ($record instanceof Model && ($level = self::of($record))) {
                return $level;
            }
        }
        foreach (self::ASKED_FOR as $name => $model) {
            // The parents' pages have the child's number in the address, unbound.
            $id = $request->input($name) ?? ($name === 'student_id' ? $request->route('student') : null);
            if (is_scalar($id) && ctype_digit((string) $id) && ($record = $model::find((int) $id)) && ($level = self::of($record))) {
                return $level;
            }
        }
        foreach (self::MANY as $name => [$model, $with]) {
            $ids = array_filter((array) $request->input($name), fn ($id) => is_scalar($id) && ctype_digit((string) $id));
            if ($ids !== [] && ($level = self::ofAll($model::with($with)->whereIn('id', $ids)->get()))) {
                return $level;
            }
        }

        return null;
    }

    public static function of(?Model $record): ?string
    {
        if ($record === null) {
            return null;
        }

        return match (true) {
            $record instanceof Form, $record instanceof Subject => $record->school_level,
            $record instanceof Student => self::of(($record->openEnrollment ?? $record->nextEnrollment ?? $record->lastEnrollment)?->classSection),
            $record instanceof Guardian => self::ofAll($record->students()->get()),
            $record instanceof Announcement, $record instanceof Event => self::of(ClassSection::find($record->target_class_section_id) ?? Form::find($record->target_form_id)),
            $record instanceof Stream, $record instanceof GceSubject, $record instanceof GceCandidate, $record instanceof GceRegistrationSession => 'secondary',
            default => self::byRelation($record),
        };
    }

    /** The level of all of them, or null when they are of both. @param  iterable<Model>  $records */
    public static function ofAll(iterable $records): ?string
    {
        $levels = collect($records)->map(fn ($r) => self::of($r))->filter()->unique();

        return $levels->count() === 1 ? $levels->first() : null;
    }

    private static function byRelation(Model $record): ?string
    {
        foreach (self::BY as $relation) {
            if (method_exists($record, $relation) && ($next = $record->$relation) instanceof Model && ($level = self::of($next))) {
                return $level;
            }
        }

        return null;
    }
}
