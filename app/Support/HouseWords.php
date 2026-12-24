<?php

namespace App\Support;

use App\Models\SchoolSetting;

/**
 * One word for one thing, on every English screen (round 4 review, section 5, 4).
 *
 * The strings were written over years and by several hands: Academic Session,
 * Academic Year and School year; Class Section and Section; Batch and Intake;
 * Student and Pupil on one page. Said here once, so that a string written
 * tomorrow keeps to the same words:
 *
 * - the year is a school year, a year's admissions are an intake, a class
 *   (Form 1) has sections (Form 1 A);
 * - a nursery and primary school has pupils; every other school has students.
 *
 * Asked only for strings that lang/en.json and the level's own word list do
 * not settle (Lang::handleMissingKeysUsing). Words with two meanings, such as
 * "session" and "form", are settled there, sentence by sentence.
 */
class HouseWords
{
    /** @var array<string, string> what is said for each word, singular and plural */
    private const WORDS = [
        'academic sessions' => 'school years', 'academic session' => 'school year',
        'academic years' => 'school years', 'academic year' => 'school year',
        'class sections' => 'sections', 'class section' => 'section',
        'batches' => 'intakes', 'batch' => 'intake',
        'subject enrollment' => 'class subjects', 'sequence enrollment' => 'class sequences',
    ];

    private const PUPIL = ['students' => 'pupils', 'student' => 'pupil'];

    private const STUDENT = ['pupils' => 'students', 'pupil' => 'student'];

    /** @var array<string, array<string, string>> */
    private static array $said = [];

    public static function say(string $text): string
    {
        // The usual string holds none of these words.
        if (! preg_match('/student|pupil|academic|class section|batch|enrollment/i', $text)) {
            return $text;
        }

        $primary = self::primaryOnly();

        return self::$said[$primary ? 'pupil' : 'student'][$text] ??= self::swap($text, self::WORDS + ($primary ? self::PUPIL : self::STUDENT));
    }

    private static function primaryOnly(): bool
    {
        try {
            // Not LevelContext::options(): with no school yet it names the
            // levels, in words, and would ask here again without end.
            return SchoolSetting::current()?->activeSchoolLevels() === ['nursery_primary'];
        } catch (\Throwable) {
            return false; // No settings table yet (a fresh install).
        }
    }

    /** @param array<string, string> $words */
    private static function swap(string $text, array $words): string
    {
        // Never a placeholder (":student") nor part of one (":student_id").
        $pattern = '/(?<![:\w-])('.implode('|', array_keys($words)).')(?![\w-])/i';
        $said = preg_replace_callback($pattern, function (array $m) use ($words, $text) {
            [$old, $at] = $m[1];
            $new = $words[strtolower($old)];
            if (ctype_upper(str_replace(' ', '', $old))) {
                return strtoupper($new);
            }
            // "New Class Section" is "New section"; "Edit Student" stays "Edit Pupil".
            $inside = isset(self::WORDS[strtolower($old)]) && preg_match('/[A-Za-z] $/', substr($text, 0, $at));

            return ctype_upper($old[0]) && ! $inside ? ucfirst($new) : $new;
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);

        // "an academic year" is now "a school year", "a batch" "an intake".
        return preg_replace(['/\b(a)n (?=school year|section|student|pupil|class )/i', '/\b(a) (?=intake)/i'], ['$1 ', '$1n '], $said);
    }
}
