<?php

namespace App\Support;

use App\Models\Student;

/**
 * The same child registered twice (paxhitestbed round 4, H4).
 *
 * Joy Fon, born 14 May 2022, registered twice in a row became BHA260006 and
 * BHA260007 without a word. The same first name, surname and birth date stop
 * the registration until the clerk opens the record already there or says
 * deliberately that this is another child. Twins have different first names,
 * so they are never stopped. Case and spacing do not count.
 */
class PupilAlreadyRegistered
{
    public static function find(?string $firstName, ?string $lastName, $dateOfBirth): ?Student
    {
        $key = self::nameKey($firstName, $lastName);
        if (trim((string) $firstName) === '' || trim((string) $lastName) === '' || ! $dateOfBirth) {
            return null;
        }

        return Student::whereDate('date_of_birth', \Illuminate\Support\Carbon::parse($dateOfBirth)->toDateString())
            ->get(['id', 'student_id', 'first_name', 'last_name', 'other_names', 'date_of_birth'])
            ->first(fn (Student $s) => self::nameKey($s->first_name, $s->last_name) === $key);
    }

    /**
     * The words of the name, sorted: "Fon Joy" typed the wrong way round and
     * "Marie-Claire" against "Marie Claire" are the same child. Twins still
     * differ by their first names.
     */
    public static function nameKey(?string $firstName, ?string $lastName): string
    {
        $words = preg_split('/[\s\-\'’.]+/u', mb_strtolower(trim($firstName.' '.$lastName)), -1, PREG_SPLIT_NO_EMPTY);
        sort($words);

        return implode(' ', $words);
    }

    /** What the screen shows: the matricule, the name and where to open it. */
    public static function describe(Student $student): array
    {
        return [
            'id' => $student->id,
            'student_id' => $student->student_id,
            'name' => trim($student->first_name.' '.$student->last_name),
            'born' => $student->date_of_birth?->format('d/m/Y'),
            'url' => route('admin.students.show', $student),
        ];
    }
}
