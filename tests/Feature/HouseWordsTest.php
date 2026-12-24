<?php

namespace Tests\Feature;

use App\Models\SchoolSetting;
use App\Support\HouseWords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Round 4 review, section 5, 4: one word for one thing. The year was an
 * Academic Session, an Academic Year and a School year; the child a Student
 * and a Pupil, sometimes in one sentence.
 */
class HouseWordsTest extends TestCase
{
    use RefreshDatabase;

    private function school(string $mode): void
    {
        SchoolSetting::query()->delete();
        SchoolSetting::create(['school_name' => 'Trial School', 'school_code' => 'TS', 'school_level_mode' => $mode]);
        app('translator')->setLoaded([]); // the lists are read once per request
    }

    public function test_a_year_a_section_and_an_intake_have_one_name_each(): void
    {
        $this->school('secondary');
        foreach ([
            'Academic Session' => 'School year', 'Academic Year' => 'School year', 'Session' => 'School year',
            'Academic > Batches' => 'Academic > Intakes', 'Add a Batch' => 'Add an intake',
            'New Class Section' => 'New section', 'Form' => 'Class', 'All forms' => 'All classes',
            'Please create and activate an academic session before uploading students.' => 'Please create and activate a school year before uploading students.',
        ] as $written => $said) {
            $this->assertSame($said, __($written));
        }
        // Other meanings of the same words are left alone.
        foreach (['Your session timed out. Please sign in again.', 'e.g., Form 3A', 'Form 1–5'] as $same) {
            $this->assertSame($same, __($same));
        }
    }

    public function test_a_primary_school_has_pupils_and_a_secondary_school_students(): void
    {
        $this->school('secondary');
        $this->assertSame('Take the student off the roll. Students: 3, Bih, :student', __('Take the pupil off the roll. Pupils: :n, :pupil, :student', ['n' => 3, 'pupil' => 'Bih']));
        $this->assertSame('2 students', trans_choice('{1} :count pupil|[2,*] :count pupils', 2, ['count' => 2]));

        $this->school('nursery_primary');
        $this->assertSame('Take the pupil off the roll', __('Take the student off the roll'));
        $this->assertSame('New pupil', __('New student'));
        $this->assertSame('PUPIL', HouseWords::say('STUDENT'));
    }

    /** The install page speaks before there is a school. */
    public function test_words_are_said_with_no_school_set_up(): void
    {
        SchoolSetting::query()->delete();
        app('translator')->setLoaded([]);
        $this->assertSame('School year', __('Academic Session'));
        $this->assertSame('New student', __('New pupil'));
    }

    public function test_french_is_not_touched(): void
    {
        $this->school('secondary');
        app()->setLocale('fr');
        $this->assertSame('Année scolaire', __('Academic Session'));
        $this->assertSame('Année scolaire', __('Session'));
        $this->assertSame('A pupil with no French', __('A pupil with no French'));
    }

    /** Whatever a screen may say, in either kind of school. */
    public function test_no_string_of_the_app_says_the_other_word(): void
    {
        preg_match_all('/__\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $this->source(), $found);
        $strings = array_unique(array_map('stripslashes', $found[1]));
        $this->assertGreaterThan(5000, count($strings));

        foreach (['secondary' => 'pupils?', 'nursery_primary' => 'students?'] as $mode => $other) {
            $this->school($mode);
            $wrong = array_filter($strings, fn ($s) => preg_match('/(?<![:\w-])('.$other.'|academic (session|year)s?|class sections?|batch(es)?)(?![\w-])/i', __($s)));
            $this->assertSame([], array_values(array_map(fn ($s) => __($s), $wrong)), $mode);
        }
    }

    private function source(): string
    {
        $all = '';
        foreach ([app_path(), resource_path('views')] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $all .= str_ends_with($file->getFilename(), '.php') ? file_get_contents($file->getPathname()) : '';
            }
        }

        return $all;
    }
}
