<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\ClassCouncil;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\GradeScale;
use App\Models\Guardian;
use App\Models\Mark;
use App\Models\MarksSubmission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Services\TermResultCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What a card says must be what the school decided (paxhitestbed round 4,
 * A3, A4, A5, A9, A11, A12, A14 to A17): a coefficient changed in October
 * reaches the pupils when the school says so, a sequence that holds marks is
 * not unticked without a word, one year's marks stay in that year, a register
 * filled in late still counts, and nobody approves their own sheet.
 */
class ResultsAreSoundTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private User $teacher;
    private AcademicSession $last;
    private AcademicSession $year;
    /** @var array<int, Term> */
    private array $terms = [];
    /** @var array<int, Sequence> */
    private array $seqs = [];
    private Form $form;
    private ClassSection $f1;
    private Subject $maths;
    private Subject $english;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both', 'pass_mark' => 10, 'max_mark' => 20, 'promotion_threshold' => 10, 'currency' => 'FCFA', 'receipt_prefix' => 'RCP']);
        $this->admin = $this->user('Ada', 'super_admin');
        $this->teacher = $this->user('Tom', 'teacher');
        $this->actingAs($this->admin);

        $this->last = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2024/2025', 'start_date' => '2024-09-01', 'end_date' => '2025-07-31', 'status' => 'past', 'is_current' => false]);
        $this->year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'active', 'is_current' => true]);
        $this->terms[1] = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true]);
        $this->terms[2] = Term::create(['branch_id' => $this->branch->id, 'term_number' => 2, 'name' => 'Second Term', 'start_date' => '2026-01-05', 'end_date' => '2026-03-31', 'is_current' => false]);
        $this->form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $this->f1 = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $this->maths = Subject::create(['branch_id' => $this->branch->id, 'name' => 'Mathematics', 'code' => 'MTH', 'is_active' => true]);
        $this->english = Subject::create(['branch_id' => $this->branch->id, 'name' => 'English', 'code' => 'ENG', 'is_active' => true]);
        foreach ([$this->maths, $this->english] as $subject) {
            DB::table('form_subject')->insert(['form_id' => $this->form->id, 'subject_id' => $subject->id, 'coefficient' => 2, 'type' => 'core']);
        }
        // Two sequences in the first term, one in the second. As in practice,
        // the sequence itself does not say its term.
        foreach ([1 => 1, 2 => 1, 3 => 2] as $n => $term) {
            $this->seqs[$n] = Sequence::create(['branch_id' => $this->branch->id, 'name' => "Sequence $n", 'sequence_number' => $n, 'weight' => 1]);
            DB::table('form_sequence')->insert(['form_id' => $this->form->id, 'term_id' => $this->terms[$term]->id, 'sequence_id' => $this->seqs[$n]->id]);
        }
        GradeScale::create(['branch_id' => $this->branch->id, 'grade' => 'A', 'min_mark' => 0, 'max_mark' => 20, 'description' => 'Pass', 'display_order' => 1]);
    }

    private function user(string $name, string $role): User
    {
        $user = User::create(['first_name' => $name, 'last_name' => 'Staff', 'email' => strtolower($name).'@example.test', 'password' => 'password', 'role' => User::primaryRoleFor([$role]), 'is_active' => true]);
        $user->roles()->syncWithoutDetaching(Role::where('name', $role)->pluck('id'));
        $user->branches()->attach($this->branch->id, ['is_default' => true]);

        return $user;
    }

    private function pupil(string $name): Student
    {
        return Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS'.str_pad((string) (Student::count() + 1), 4, '0', STR_PAD_LEFT), 'first_name' => $name, 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-01']);
    }

    private function enrol(Student $student, int $term = 1, string $status = 'active', ?AcademicSession $year = null): StudentEnrollment
    {
        $year ??= $this->year;
        $row = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $year->id, 'term_id' => $this->terms[$term]->id, 'class_section_id' => $this->f1->id, 'residence_type' => 'day', 'enrollment_date' => $year->start_date, 'status' => $status]);
        foreach ([$this->maths, $this->english] as $subject) {
            StudentSubject::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $row->id, 'subject_id' => $subject->id, 'coefficient' => 2]);
        }

        return $row;
    }

    /** @param array<int, float|null> $scores enrolment id => mark */
    private function sheet(Subject $subject, int $seq, array $scores, string $status = 'approved', ?AcademicSession $year = null): MarksSubmission
    {
        foreach ($scores as $enrollmentId => $score) {
            if ($score !== null) {
                Mark::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollmentId, 'subject_id' => $subject->id, 'sequence_id' => $this->seqs[$seq]->id, 'score' => $score, 'is_absent' => false, 'status' => $status, 'entered_by' => $this->teacher->id]);
            }
        }

        return MarksSubmission::create(['branch_id' => $this->branch->id, 'class_section_id' => $this->f1->id, 'academic_session_id' => ($year ?? $this->year)->id, 'subject_id' => $subject->id, 'sequence_id' => $this->seqs[$seq]->id, 'teacher_id' => $this->teacher->id, 'status' => $status, 'total_students' => count($scores), 'marks_entered' => count(array_filter($scores, fn ($s) => $s !== null))]);
    }

    private function cards(int $term = 1, ?AcademicSession $year = null): void
    {
        app(TermResultCalculator::class)->persist($this->f1, $this->terms[$term], ($year ?? $this->year)->id);
    }

    private function card(StudentEnrollment $row, int $term = 1): TermResult
    {
        return TermResult::where('student_enrollment_id', $row->id)->where('term_id', $this->terms[$term]->id)->sole();
    }

    private function programme(float $maths): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('admin.subject-enrollments.save', $this->form), ['stream_id' => null, 'subjects' => [
            ['subject_id' => $this->maths->id, 'coefficient' => $maths, 'type' => 'core'],
            ['subject_id' => $this->english->id, 'coefficient' => 2, 'type' => 'core'],
        ]]);
    }

    private function ticks(int $term, array $seqs, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('admin.sequence-enrollments.save', $this->form), $more + ['term_id' => $this->terms[$term]->id,
            'assignments' => array_map(fn ($n) => ['stream_id' => null, 'sequence_id' => $this->seqs[$n]->id], $seqs)]);
    }

    // ── A3: a changed coefficient ─────────────────────────────────────────

    public function test_a_changed_coefficient_says_who_is_still_counted_with_the_old_one(): void
    {
        $this->enrol($this->pupil('Ann'));
        $this->enrol($this->pupil('Ben'));

        $this->programme(4)->assertOk()->assertJsonPath('behind', 2);
        $this->get(route('admin.subject-enrollments.configure', $this->form))->assertSuccessful()
            ->assertSee('data-behind', false)
            ->assertSee(trans_choice(':count pupil of this year is counted with another coefficient.|:count pupils of this year are counted with another coefficient.', 2, ['count' => 2]))
            ->assertSee('Mathematics: 2 → 4');
        // Saved again as it was: nobody is behind and nothing is said.
        $this->programme(2)->assertJsonPath('behind', 0);
        $this->get(route('admin.subject-enrollments.configure', $this->form))->assertDontSee('data-behind', false);
    }

    public function test_the_new_coefficient_is_applied_from_the_term_the_school_chooses(): void
    {
        $ann = $this->pupil('Ann');
        $first = $this->enrol($ann, 1, 'completed');
        $second = $this->enrol($ann, 2);
        $this->sheet($this->maths, 1, [$first->id => 16]);
        $this->sheet($this->english, 1, [$first->id => 10]);
        $this->sheet($this->maths, 3, [$second->id => 16]);
        $this->sheet($this->english, 3, [$second->id => 10]);
        $this->cards(1);
        $this->cards(2);
        $this->programme(4);

        $this->post(route('admin.subject-enrollments.apply', $this->form), ['from_term_id' => $this->terms[2]->id])->assertSessionHas('success');

        $of = fn ($row) => (float) StudentSubject::where('student_enrollment_id', $row->id)->where('subject_id', $this->maths->id)->value('coefficient');
        $this->assertSame([2.0, 4.0], [$of($first), $of($second)]);
        $this->assertNull($this->card($first)->marks_changed_at, 'the first term was left alone');
        $this->assertNotNull($this->card($second, 2)->marks_changed_at, 'these cards must be generated again before they are published');
        $this->cards(2);
        $this->assertEquals(14.0, (float) $this->card($second, 2)->term_average);
        $this->get(route('admin.subject-enrollments.configure', $this->form))->assertDontSee('data-behind', false);
    }

    public function test_a_term_whose_cards_are_with_the_parents_keeps_its_coefficients(): void
    {
        $row = $this->enrol($this->pupil('Ann'));
        $this->sheet($this->maths, 1, [$row->id => 16]);
        $this->cards();
        TermResult::query()->update(['is_published' => true]);
        $this->programme(4);

        $this->post(route('admin.subject-enrollments.apply', $this->form), ['from_term_id' => $this->terms[1]->id])->assertSessionHas('error', fn ($m) => str_contains($m, 'First Term'));
        $this->assertEquals(2.0, (float) StudentSubject::where('student_enrollment_id', $row->id)->where('subject_id', $this->maths->id)->value('coefficient'));
        $this->assertNull($this->card($row)->marks_changed_at);
    }

    // ── A4: set-up that holds results ─────────────────────────────────────

    public function test_a_sequence_that_holds_marks_is_not_removed_without_a_word(): void
    {
        $row = $this->enrol($this->pupil('Ann'));
        $this->sheet($this->maths, 1, [$row->id => 6]);
        $this->sheet($this->maths, 2, [$row->id => 18]);

        $this->ticks(1, [2])->assertStatus(409)->assertJsonPath('confirm', true)->assertJsonPath('message', fn ($m) => str_contains($m, 'Sequence 1') && str_contains($m, '1 '));
        $this->assertSame(2, DB::table('form_sequence')->where('term_id', $this->terms[1]->id)->count());
        // Adding one, or removing an empty one, asks nothing.
        $this->ticks(1, [1, 2, 3])->assertOk();
        $this->ticks(1, [1, 2])->assertOk();
        // Said yes, knowing.
        $this->ticks(1, [2], ['confirmed' => true])->assertOk();
        $this->assertSame(1, DB::table('form_sequence')->where('term_id', $this->terms[1]->id)->count());
        $this->assertSame(2, Mark::count(), 'the marks stay on record');
    }

    public function test_a_sequence_of_published_cards_is_not_removed_at_all(): void
    {
        $row = $this->enrol($this->pupil('Ann'));
        $this->sheet($this->maths, 1, [$row->id => 6]);
        $this->cards();
        TermResult::query()->update(['is_published' => true]);

        $this->ticks(1, [2], ['confirmed' => true])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'First Term'));
        $this->assertSame(2, DB::table('form_sequence')->where('term_id', $this->terms[1]->id)->count());
    }

    public function test_a_class_that_has_had_pupils_keeps_its_form(): void
    {
        $this->enrol($this->pupil('Ann'), 1, 'promoted', $this->last);
        $other = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 2', 'short_name' => 'F2', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 2, 'is_active' => true]);
        $change = ['form_id' => $other->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40];

        $this->put(route('admin.class-sections.update', $this->f1), $change)->assertSessionHasErrors('form_id');
        $this->assertSame($this->form->id, $this->f1->fresh()->form_id);
        $this->put(route('admin.class-sections.update', $this->f1), ['form_id' => $this->form->id, 'name' => 'Form 1 Red'] + $change)->assertSessionHasNoErrors();
        $this->assertSame('Form 1 Red', $this->f1->fresh()->name);

        $empty = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->form->id, 'section' => 'B', 'name' => 'Form 1B', 'max_students' => 40, 'is_active' => true]);
        $this->put(route('admin.class-sections.update', $empty), ['form_id' => $other->id, 'section' => 'B', 'name' => 'Form 2B', 'max_students' => 40])->assertSessionHasNoErrors();
        $this->assertSame($other->id, $empty->fresh()->form_id);
    }

    public function test_a_printed_card_keeps_the_sequences_it_was_calculated_from(): void
    {
        $row = $this->enrol($this->pupil('Ann'));
        $this->sheet($this->maths, 1, [$row->id => 6]);
        $this->sheet($this->maths, 2, [$row->id => 18]);
        $this->cards();
        DB::table('form_sequence')->where('sequence_id', $this->seqs[1]->id)->delete();

        $this->get(route('admin.report-cards.show', $this->card($row)))->assertSuccessful()
            ->assertSeeInOrder(['>Sequence 1</th>', '>Sequence 2</th>'], false);
    }

    // ── A5: one year's marks stay in that year ────────────────────────────

    public function test_marks_of_last_year_are_saved_on_last_years_sheet(): void
    {
        $old = $this->enrol($this->pupil('Old'), 1, 'promoted', $this->last);
        $other = $this->enrol($this->pupil('Other'), 1, 'promoted', $this->last);
        $new = $this->enrol($this->pupil('New'));
        Mark::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $new->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->seqs[1]->id, 'score' => 4, 'is_absent' => false, 'status' => 'draft']);

        $this->post(route('admin.marks.save'), ['class_section_id' => $this->f1->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->seqs[1]->id, 'marks' => [['enrollment_id' => $old->id, 'score' => 12], ['enrollment_id' => $other->id, 'score' => '']]])->assertSessionHas('success');

        $sheet = MarksSubmission::sole();
        $this->assertSame($this->last->id, $sheet->academic_session_id);
        $this->assertEquals([12.0, 1, 2], [(float) $sheet->class_average, $sheet->marks_entered, $sheet->total_students], 'its figures are of last year\'s class only');
    }

    public function test_a_sheet_that_mixes_two_years_is_refused(): void
    {
        $old = $this->enrol($this->pupil('Old'), 1, 'promoted', $this->last);
        $new = $this->enrol($this->pupil('New'));

        $this->post(route('admin.marks.save'), ['class_section_id' => $this->f1->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->seqs[1]->id, 'marks' => [['enrollment_id' => $old->id, 'score' => 12], ['enrollment_id' => $new->id, 'score' => 13]]])->assertSessionHas('error');
        $this->assertSame(0, Mark::count());
    }

    public function test_last_years_approved_sheet_is_not_opened_again_from_this_year(): void
    {
        $old = $this->enrol($this->pupil('Old'), 1, 'promoted', $this->last);
        $this->sheet($this->maths, 1, [$old->id => 12], 'approved', $this->last);

        $this->post(route('admin.marks.save'), ['class_section_id' => $this->f1->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->seqs[1]->id, 'marks' => [['enrollment_id' => $old->id, 'score' => 19]]])->assertSessionHas('error');
        $this->assertEquals(12, (float) Mark::sole()->score);
    }

    public function test_the_council_screen_is_of_one_year(): void
    {
        ClassCouncil::create(['branch_id' => $this->branch->id, 'class_section_id' => $this->f1->id, 'term_id' => $this->terms[1]->id, 'academic_session_id' => $this->last->id, 'reference' => 'CC-OLD', 'status' => 'concluded', 'meeting_date' => '2024-12-10']);

        $this->get(route('admin.councils.index', ['term_id' => $this->terms[1]->id]))->assertSuccessful()
            ->assertViewHas('councils', fn ($c) => $c->isEmpty())
            ->assertViewHas('without', fn ($w) => $w->pluck('id')->contains($this->f1->id));
        $this->get(route('admin.councils.index', ['term_id' => $this->terms[1]->id, 'academic_session_id' => $this->last->id]))
            ->assertViewHas('councils', fn ($c) => $c->count() === 1);
    }

    public function test_a_past_years_cards_are_checked_against_that_year(): void
    {
        $old = $this->enrol($this->pupil('Old'), 1, 'promoted', $this->last);
        $this->sheet($this->maths, 1, [$old->id => 12], 'approved', $this->last);
        $this->sheet($this->maths, 2, [$old->id => 12], 'approved', $this->last);
        $this->cards(1, $this->last);

        // English was never approved last year; this year's sheets say nothing about it.
        $this->post(route('admin.report-cards.publish'), ['class_section_id' => $this->f1->id, 'term_id' => $this->terms[1]->id, 'academic_session_id' => $this->last->id])
            ->assertSessionHas('incomplete', ['English']);
    }

    // ── A9: the register of a finished term ───────────────────────────────

    public function test_a_register_filled_in_late_still_counts_on_the_first_terms_card(): void
    {
        $this->travelTo('2026-01-12');
        $ann = $this->pupil('Ann');
        $first = $this->enrol($ann, 1, 'completed');
        $second = $this->enrol($ann, 2);
        Attendance::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $first->id, 'date' => '2025-10-06', 'status' => 'absent']);

        // Opened again after the class moved on, the day is there.
        $this->get(route('admin.attendance.index', ['class_section_id' => $this->f1->id, 'date' => '2025-10-06']))->assertSuccessful()
            ->assertViewHas('existingAttendance', fn ($rows) => $rows->get($second->id)?->status === 'absent');
        // Corrected, it is the same day, not a second one.
        $this->post(route('admin.attendance.store'), ['class_section_id' => $this->f1->id, 'date' => '2025-10-06', 'attendance' => [$second->id => ['status' => 'present']]])->assertSessionHas('success');
        $this->assertSame('present', Attendance::sole()->status);
        // A day never taken goes to the term it belongs to.
        $this->post(route('admin.attendance.store'), ['class_section_id' => $this->f1->id, 'date' => '2025-10-07', 'attendance' => [$second->id => ['status' => 'absent']]])->assertSessionHas('success');
        $this->assertSame($first->id, Attendance::whereDate('date', '2025-10-07')->sole()->student_enrollment_id);

        $this->sheet($this->maths, 1, [$first->id => 12]);
        $this->cards();
        $this->assertSame([1, 1], [$this->card($first)->days_present, $this->card($first)->days_absent]);
    }

    public function test_the_attendance_report_and_the_parent_see_the_whole_year(): void
    {
        $this->travelTo('2026-01-12');
        $ann = $this->pupil('Ann');
        $first = $this->enrol($ann, 1, 'completed');
        $second = $this->enrol($ann, 2);
        Attendance::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $first->id, 'date' => '2025-10-06', 'status' => 'absent']);
        Attendance::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $second->id, 'date' => '2026-01-09', 'status' => 'present']);

        $this->get(route('admin.attendance.report', ['class_section_id' => $this->f1->id, 'start_date' => '2025-09-01', 'end_date' => '2026-01-12']))->assertSuccessful()
            ->assertViewHas('reportData', fn ($r) => [$r->first()->present, $r->first()->absent] === [1, 1])
            ->assertViewHas('summary', fn ($s) => $s->total_days === 2);

        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'emergency_contact_name' => 'Mami', 'emergency_contact_phone' => '677000111', 'portal_access' => true]);
        $guardian->students()->attach($ann->id, ['is_primary' => true, 'can_access_portal' => true]);
        $this->actingAs($guardian, 'guardians')->get(route('parent.attendance.index', $ann->id))->assertSuccessful()
            ->assertViewHas('summary', fn ($s) => [$s['present'], $s['absent'], $s['total']] === [1, 1, 2]);
    }

    // ── A11, A12: what the card prints ────────────────────────────────────

    public function test_a_quarter_mark_is_printed_as_it_was_given(): void
    {
        $row = $this->enrol($this->pupil('Ann'));
        $this->sheet($this->maths, 1, [$row->id => 9.75]);
        $sheet = $this->sheet($this->maths, 2, [$row->id => 12.3], 'draft');
        $this->cards();

        $this->get(route('admin.report-cards.show', $this->card($row)))->assertSuccessful()->assertSee('9.75')->assertDontSee('9.8');
        $this->post(route('admin.marks.save'), ['class_section_id' => $this->f1->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->seqs[2]->id, 'marks' => [['enrollment_id' => $row->id, 'score' => '9.75']]])->assertSessionHas('success');
        $this->assertSame(['9.75', '9.75'], [(string) $sheet->fresh()->highest_mark, (string) $sheet->fresh()->lowest_mark]);
    }

    public function test_last_years_card_prints_last_years_name(): void
    {
        $old = $this->enrol($this->pupil('Old'), 1, 'promoted', $this->last);
        $this->sheet($this->maths, 1, [$old->id => 12], 'approved', $this->last);
        $this->cards(1, $this->last);

        $this->get(route('admin.report-cards.show', $this->card($old)))->assertSuccessful()->assertSee('2024/2025')->assertDontSee('2025/2026');
    }

    public function test_a_pupil_without_marks_is_not_printed_as_a_failure(): void
    {
        $ann = $this->enrol($this->pupil('Ann'));
        $ben = $this->enrol($this->pupil('Ben'));
        $this->sheet($this->maths, 1, [$ann->id => 12, $ben->id => null]);
        $this->cards();

        $this->get(route('admin.report-cards.show', $this->card($ben)))->assertSuccessful()
            ->assertDontSee('BELOW PASS MARK')->assertDontSee('0.00/20')->assertSee(__('No marks this term, so no average and no rank.'));
        $this->get(route('admin.report-cards.show', $this->card($ann)))->assertSee('PASS')->assertSee('12.00');
    }

    // ── A14: who approves, and what they see ──────────────────────────────

    private function deskTeacher(): User
    {
        $this->teacher->roles()->syncWithoutDetaching([Role::where('name', 'teacher')->value('id'), Role::where('name', 'receptionist')->value('id')]);
        Role::where('name', 'receptionist')->sole()->permissions()->syncWithoutDetaching(
            \App\Models\Permission::whereIn('name', ['marks-entry.edit', 'exam-publishing.view', 'exam-publishing.publish'])->pluck('id')
        );
        $this->f1->update(['class_teacher_id' => $this->teacher->id]);
        \App\Models\TeacherSubjectAssignment::create(['branch_id' => $this->branch->id, 'user_id' => $this->teacher->id, 'subject_id' => $this->maths->id, 'class_section_id' => $this->f1->id, 'academic_session_id' => $this->year->id]);

        return User::find($this->teacher->id);
    }

    public function test_nobody_approves_their_own_marks(): void
    {
        $row = $this->enrol($this->pupil('Ann'));
        $sheet = $this->sheet($this->maths, 1, [$row->id => 19], 'draft');
        $teacher = $this->deskTeacher();

        $this->actingAs($teacher)->post(route('admin.marks.submit', $sheet))->assertSessionHas('success');
        $this->actingAs($teacher)->post(route('admin.marks.approve', $sheet))->assertSessionHas('error', __('These are your own marks: someone else approves them.'));
        $this->assertSame('submitted', $sheet->fresh()->status);
        $this->actingAs($teacher)->post(route('admin.exam-publishing.bulk-transition'), ['submission_ids' => [$sheet->id], 'transition_to' => 'approved']);
        $this->assertSame('submitted', $sheet->fresh()->status);

        // The principal, who may have typed them for an absent teacher.
        $this->actingAs($this->admin)->post(route('admin.marks.approve', $sheet))->assertSessionHas('success');
        $this->assertSame('approved', $sheet->fresh()->status);
    }

    public function test_the_publish_right_alone_does_not_approve(): void
    {
        $row = $this->enrol($this->pupil('Ann'));
        $sheet = $this->sheet($this->maths, 1, [$row->id => 19], 'submitted');
        $clerk = $this->user('Cleo', 'receptionist');
        $role = Role::where('name', 'receptionist')->sole();
        $role->permissions()->sync(\App\Models\Permission::whereIn('name', ['exam-publishing.view', 'exam-publishing.publish'])->pluck('id'));

        $this->actingAs($clerk)->post(route('admin.exam-publishing.bulk-transition'), ['submission_ids' => [$sheet->id], 'transition_to' => 'approved'])->assertForbidden();
        $this->assertSame('submitted', $sheet->fresh()->status);
        $sheet->update(['status' => 'approved']);
        $this->actingAs($clerk)->post(route('admin.exam-publishing.bulk-transition'), ['submission_ids' => [$sheet->id], 'transition_to' => 'published'])->assertSessionHas('success');
    }

    public function test_pupils_without_a_mark_are_named_before_a_sheet_goes_on(): void
    {
        $ann = $this->enrol($this->pupil('Ann'));
        $ben = $this->enrol($this->pupil('Ben'));
        $sheet = $this->sheet($this->maths, 1, [$ann->id => 12, $ben->id => null], 'draft');
        $filter = ['academic_session_id' => $this->year->id, 'form_id' => $this->form->id, 'class_section_id' => $this->f1->id, 'subject_id' => $this->maths->id, 'term_id' => $this->terms[1]->id, 'sequence_id' => $this->seqs[1]->id];

        $this->post(route('admin.marks.submit', $sheet))->assertSessionHas('error', fn ($m) => str_contains($m, 'Ben') && ! str_contains($m, 'Ann'));
        $this->assertSame('draft', $sheet->fresh()->status);
        // The page names the pupils and sends how many it named.
        $this->get(route('admin.marks.index', $filter))->assertSuccessful()->assertSee('name="without_mark" value="1"', false);
        $this->post(route('admin.marks.submit', $sheet), ['without_mark' => 1])->assertSessionHas('success');

        $this->post(route('admin.marks.approve', $sheet))->assertSessionHas('error', fn ($m) => str_contains($m, 'Ben'));
        $this->post(route('admin.exam-publishing.bulk-transition'), ['submission_ids' => [$sheet->id], 'transition_to' => 'approved'])->assertSessionHas('error', fn ($m) => str_contains($m, 'Ben'));
        $this->assertSame('submitted', $sheet->fresh()->status);
        $this->post(route('admin.exam-publishing.bulk-transition'), ['submission_ids' => [$sheet->id], 'transition_to' => 'approved', 'without_mark' => 1])->assertSessionHas('success');
        $this->assertSame('approved', $sheet->fresh()->status);
    }

    // ── A15, A16: marks out of 100, and the grade scale ───────────────────

    private function settings(array $change): \Illuminate\Testing\TestResponse
    {
        return $this->put(route('admin.settings.update'), $change + ['school_name' => 'Test School', 'school_code' => 'TS', 'currency' => 'FCFA', 'receipt_prefix' => 'RCP', 'pass_mark' => 10, 'promotion_threshold' => 10, 'max_mark' => 20]);
    }

    public function test_a_school_that_marks_out_of_100_can_pass_at_50(): void
    {
        $this->settings(['max_mark' => 100, 'pass_mark' => 50, 'promotion_threshold' => 45])->assertSessionHasNoErrors();
        $this->assertEquals([100, 50, 45], [(float) SchoolSetting::current()->max_mark, (float) SchoolSetting::current()->pass_mark, (float) SchoolSetting::current()->promotion_threshold]);
        $this->settings(['max_mark' => 20, 'pass_mark' => 50])->assertSessionHasErrors('pass_mark');
        $this->settings(['max_mark' => 20, 'promotion_threshold' => 45])->assertSessionHasErrors('promotion_threshold');
        // The page says why, once: it used to come back without a word.
        $page = $this->get(route('admin.settings.index'))->assertSee('data-not-saved', false)->getContent();
        $this->assertSame(1, substr_count($page, __('The promotion threshold cannot be more than the maximum mark.')));
        $this->get(route('admin.settings.index'))->assertDontSee('data-not-saved', false);
    }

    public function test_the_screens_say_out_of_100(): void
    {
        SchoolSetting::current()->update(['max_mark' => 100, 'pass_mark' => 50]);
        // "2025/2026" is not a mark.
        $this->year->update(['name' => 'This year']);
        $this->last->update(['name' => 'Last year']);
        $row = $this->enrol($this->pupil('Ann'));
        $this->sheet($this->maths, 1, [$row->id => 45]);
        $this->cards();
        $card = $this->card($row);

        $shown = $this->get(route('admin.report-cards.show', $card))->assertSee('45.00/100')->assertSee('<span class="fail">45.00 / 100</span>', false)->getContent();
        // The picture of the QR code and the day it is issued are not marks.
        $words = preg_replace(['#data:image/png;base64,[^"]+#', '#\d{2}/\d{2}/\d{4}#'], '', $shown);
        $this->assertStringNotContainsString('/20', $words);
        $this->assertStringNotContainsString('/ 20', $words);
        $list = ['academic_session_id' => $this->year->id, 'form_id' => $this->form->id, 'class_section_id' => $this->f1->id, 'term_id' => $this->terms[1]->id];
        $this->get(route('admin.report-cards.index', $list))->assertSee('45.00/100')->assertDontSee('45.00/20');
        $this->get(route('admin.exam-publishing.index', $list + ['sequence_id' => $this->seqs[1]->id]))->assertSuccessful()->assertDontSee('/20')
            ->assertViewHas('subjectRows', fn ($rows) => (int) $rows->firstWhere('subject_id', $this->maths->id)->pass_count === 0);
    }

    public function test_a_grade_scale_that_makes_no_sense_changes_nothing(): void
    {
        $band = fn ($grade, $min, $max) => ['grade' => $grade, 'min_mark' => $min, 'max_mark' => $max, 'description' => $grade.' band'];
        $save = fn (array $bands) => $this->put(route('admin.settings.grade-scale'), ['grades' => $bands]);

        $save([$band('A', 20, 0)])->assertSessionHasErrors();
        $save([$band('A', 10, 20), $band('B', 0, 12)])->assertSessionHasErrors();      // overlap
        $save([$band('A', 15, 20), $band('B', 0, 9.9)])->assertSessionHasErrors();     // 12 is in no band
        $save([$band('A', 10, 20), $band('A', 0, 9.9)])->assertSessionHasErrors();     // the same letter twice
        $save([$band('A', 10, 25), $band('B', 0, 9.9)])->assertSessionHasErrors();     // over the maximum
        $this->assertSame(1, GradeScale::count(), 'the scale in use is untouched');

        $save([$band('A', 10, 20), $band('B', 0, 9.9)])->assertSessionHasNoErrors();
        $this->assertSame(['A', 'B'], GradeScale::orderBy('display_order')->pluck('grade')->all());
        // 10 to 20 and 0 to 10 share the mark 10, which counts in the higher band.
        $save([$band('A', 10, 20), $band('B', 0, 10)])->assertSessionHasNoErrors();
    }

    // ── A17 ───────────────────────────────────────────────────────────────

    public function test_a_recent_submission_opens_on_its_own_term(): void
    {
        $row = $this->enrol($this->pupil('Ann'));
        $this->sheet($this->maths, 1, [$row->id => 12]);

        $page = $this->get(route('admin.marks.index'))->assertSuccessful()->getContent();
        preg_match_all('#href="([^"]*admin/marks\?[^"]*subject_id='.$this->maths->id.'[^"]*)"#', $page, $links);
        $links = array_values(array_filter(array_map('html_entity_decode', $links[1]), fn ($l) => str_contains($l, 'academic_session_id')));
        $this->assertNotEmpty($links);
        foreach ($links as $link) {
            $this->get($link)->assertSuccessful()->assertViewHas('enrollments', fn ($e) => $e->count() === 1);
        }
    }

    // ── D1: a card keeps what it is out of ────────────────────────────────

    /** Ann, 17 out of 20 and passed, with her card. */
    private function annsCard(): TermResult
    {
        $row = $this->enrol($this->pupil('Ann'));
        $this->sheet($this->maths, 1, [$row->id => 17]);
        GradeScale::query()->delete();
        foreach ([['A', 16, 20, 'Excellent'], ['B', 10, 15.9, 'Good'], ['F', 0, 9.9, 'Weak']] as $i => [$grade, $min, $max, $said]) {
            GradeScale::create(['branch_id' => $this->branch->id, 'grade' => $grade, 'min_mark' => $min, 'max_mark' => $max, 'description' => $said, 'display_order' => $i + 1]);
        }
        $this->cards();

        return $this->card($row);
    }

    public function test_a_card_given_out_of_20_stays_out_of_20(): void
    {
        $this->year->update(['name' => 'This year']);
        $card = $this->annsCard();
        // The next school year marks out of 100, with a scale of its own.
        SchoolSetting::current()->update(['max_mark' => 100, 'pass_mark' => 50]);
        GradeScale::query()->delete();
        GradeScale::create(['branch_id' => $this->branch->id, 'grade' => 'Z', 'min_mark' => 0, 'max_mark' => 100, 'description' => 'New words', 'display_order' => 1]);

        $this->get(route('admin.report-cards.show', $card))->assertSuccessful()
            ->assertSee('17.00/20')->assertDontSee('/100')->assertDontSee('BELOW PASS MARK')->assertSee('Excellent')->assertDontSee('New words');
        $list = ['academic_session_id' => $this->year->id, 'form_id' => $this->form->id, 'class_section_id' => $this->f1->id, 'term_id' => $this->terms[1]->id];
        $this->get(route('admin.report-cards.index', $list))->assertSee('17.00/20')->assertDontSee('17.00/100');
        // Generated after the change, a card is out of 100.
        $this->cards();
        $this->get(route('admin.report-cards.show', $card))->assertSee('17.00/100');
    }

    public function test_the_maximum_does_not_change_over_marks_already_written(): void
    {
        $this->annsCard();

        $this->settings(['max_mark' => 100, 'pass_mark' => 50, 'promotion_threshold' => 50])->assertSessionHasErrors('max_mark');
        $this->assertEquals(20, SchoolSetting::current()->max_mark);
        $this->get(route('admin.settings.index'))->assertSee('1 mark of this year is already written out of 20.');
        // Everything else can still be changed.
        $this->settings(['pass_mark' => 12])->assertSessionHasNoErrors();
        $this->assertEquals(12, SchoolSetting::current()->pass_mark);
    }

    public function test_before_the_first_mark_the_grade_scale_follows_the_new_maximum(): void
    {
        $this->annsCard();
        Mark::query()->delete();

        $this->settings(['max_mark' => 100, 'pass_mark' => 50, 'promotion_threshold' => 50])->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'stretched to 100'));
        $this->assertEquals([['A', 80, 100], ['B', 50, 79.9], ['F', 0, 49.9]],
            GradeScale::orderByDesc('min_mark')->get()->map(fn ($g) => [$g->grade, (float) $g->min_mark, (float) $g->max_mark])->all());
        // And back again, as it was.
        $this->settings([])->assertSessionHasNoErrors();
        $this->assertEquals([['A', 16, 20], ['B', 10, 15.9], ['F', 0, 9.9]],
            GradeScale::orderByDesc('min_mark')->get()->map(fn ($g) => [$g->grade, (float) $g->min_mark, (float) $g->max_mark])->all());
    }

    // ── e1 to e5 ──────────────────────────────────────────────────────────

    public function test_the_analysis_counts_each_average_once_and_a_nought_too(): void
    {
        $rows = collect(['Ann' => 0, 'Ben' => 10, 'Cat' => 15.95])->map(function ($score, $name) {
            $row = $this->enrol($this->pupil($name));
            Mark::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $row->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->seqs[1]->id, 'score' => $score, 'is_absent' => false, 'status' => 'approved', 'entered_by' => $this->teacher->id]);

            return $row;
        });
        GradeScale::query()->delete();
        foreach ([['A', 16, 20], ['B', 10, 15.9], ['F', 0, 10]] as $i => [$grade, $min, $max]) {
            GradeScale::create(['branch_id' => $this->branch->id, 'grade' => $grade, 'min_mark' => $min, 'max_mark' => $max, 'description' => $grade, 'display_order' => $i + 1]);
        }
        $this->sheet($this->maths, 1, []);
        $this->cards();
        TermResult::query()->update(['is_published' => true]);

        $this->get(route('admin.analytics.index', ['academic_session_id' => $this->year->id, 'term_id' => $this->terms[1]->id]))->assertSuccessful()
            ->assertViewHas('report', fn ($r) => collect($r['bands'])->pluck('count', 'grade')->all() === ['A' => 0, 'B' => 2, 'F' => 1]
                && (float) $r['headline']['lowest'] === 0.0 && (float) $r['headline']['pass_rate'] === 66.7);
    }

    public function test_the_highest_and_lowest_mark_are_written_as_given(): void
    {
        $row = $this->enrol($this->pupil('Ann'));
        $this->sheet($this->maths, 1, [$row->id => 9.75])->update(['highest_mark' => 9.75, 'lowest_mark' => 9.75, 'average_mark' => 9.75]);
        $filter = ['academic_session_id' => $this->year->id, 'form_id' => $this->form->id, 'class_section_id' => $this->f1->id, 'subject_id' => $this->maths->id, 'term_id' => $this->terms[1]->id, 'sequence_id' => $this->seqs[1]->id];

        $this->get(route('admin.marks.index', $filter))->assertSuccessful()->assertDontSee('>9.8<', false)->assertSee('>9.75<', false);
    }

    public function test_publishing_where_there_are_no_cards_says_so(): void
    {
        $this->enrol($this->pupil('Ann'));
        $this->post(route('admin.report-cards.publish'), ['class_section_id' => $this->f1->id, 'term_id' => $this->terms[1]->id, 'academic_session_id' => $this->year->id, 'publish_anyway' => 1])
            ->assertSessionHas('error', __('No report cards here yet: press Generate first.'));
    }

    public function test_a_new_coefficient_is_offered_from_the_term_in_progress(): void
    {
        $ann = $this->pupil('Ann');
        $this->enrol($ann, 1, 'completed');
        $this->enrol($ann, 2);
        $this->terms[1]->update(['is_current' => false]);
        $this->terms[2]->update(['is_current' => true]);
        $this->programme(4);
        $page = fn () => preg_replace('/\s+/', ' ', $this->get(route('admin.subject-enrollments.configure', $this->form))->getContent());

        $this->assertMatchesRegularExpression('/<option value="'.$this->terms[2]->id.'"[^>]* selected/', $page());
        $this->terms[2]->update(['is_current' => false]);
        $this->terms[1]->update(['is_current' => true]);
        $this->assertMatchesRegularExpression('/<option value="'.$this->terms[1]->id.'"[^>]* selected/', $page());
    }

    public function test_the_sequences_of_a_term_are_those_of_the_whole_form(): void
    {
        $arts = \App\Models\Stream::create(['branch_id' => $this->branch->id, 'name' => 'Arts', 'code' => 'ART', 'is_active' => true]);
        $this->form->update(['has_streams' => true]);
        $this->form->streams()->syncWithoutDetaching([$arts->id]);
        // An older school: ticked once for each stream.
        DB::table('form_sequence')->insert(['form_id' => $this->form->id, 'term_id' => $this->terms[1]->id, 'sequence_id' => $this->seqs[1]->id, 'stream_id' => $arts->id]);

        $this->get(route('admin.sequence-enrollments.configure', $this->form))->assertSuccessful()->assertDontSee('Arts')
            ->assertViewHas('enrollments', fn ($e) => $e->count() === 3);
        $this->get(route('admin.sequence-enrollments.index'))->assertViewHas('enrollmentCounts', fn ($c) => $c[$this->form->id] === 3);
        $this->ticks(1, [1, 2])->assertOk()->assertJsonPath('count', 2);
        $rows = DB::table('form_sequence')->where('form_id', $this->form->id)->where('term_id', $this->terms[1]->id)->get();
        $this->assertSame([2, 0], [$rows->count(), $rows->whereNotNull('stream_id')->count()]);
    }
}
