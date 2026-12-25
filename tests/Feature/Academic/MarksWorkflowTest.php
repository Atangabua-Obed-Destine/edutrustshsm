<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\GradeScale;
use App\Models\Mark;
use App\Models\MarksSubmission;
use App\Models\MarksWorkflowLog;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use App\Services\MarksWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The workflow rules lived as a map inside one bulk action and as ad-hoc `if`
 * checks elsewhere, while submit, approve and returnMarks had NO state check at
 * all — a draft could be approved directly and a published submission
 * re-approved. Now that report cards only count approved marks, that matters.
 */
class MarksWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private ClassSection $section;
    private Subject $subject;
    private Sequence $sequence;
    private StudentEnrollment $enrollment;
    private Term $term;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);

        $this->admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin',
            'email' => 'admin@example.test', 'password' => 'password',
            'role' => 'super_admin', 'is_active' => true,
        ]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $session = AcademicSession::create([
            'branch_id' => $this->branch->id, 'name' => '2025/2026',
            'start_date' => '2025-09-01', 'end_date' => '2026-07-31',
            'status' => 'active', 'is_current' => true,
        ]);
        $this->term = Term::create([
            'branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term',
            'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true,
        ]);
        $form = Form::create([
            'branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1',
            'level' => 'first_cycle', 'school_level' => 'secondary',
            'has_streams' => false, 'display_order' => 1, 'is_active' => true,
        ]);
        $this->section = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $form->id,
            'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true,
        ]);
        $this->subject = Subject::create([
            'branch_id' => $this->branch->id, 'name' => 'Maths', 'code' => 'MTH', 'is_active' => true,
        ]);
        DB::table('form_subject')->insert([
            'form_id' => $form->id, 'subject_id' => $this->subject->id,
            'coefficient' => 1, 'type' => 'core',
        ]);
        $this->sequence = Sequence::create([
            'branch_id' => $this->branch->id, 'name' => 'Seq 1', 'sequence_number' => 1, 'weight' => 1,
        ]);
        DB::table('form_sequence')->insert([
            'form_id' => $form->id, 'term_id' => $this->term->id, 'sequence_id' => $this->sequence->id,
        ]);

        GradeScale::create([
            'branch_id' => $this->branch->id, 'grade' => 'A',
            'min_mark' => 0, 'max_mark' => 20, 'description' => 'Pass', 'display_order' => 1,
        ]);

        $student = Student::create([
            'branch_id' => $this->branch->id, 'student_id' => 'MAIN0001',
            'first_name' => 'Ann', 'last_name' => 'Test',
            'date_of_birth' => '2012-01-01', 'gender' => 'female',
            'status' => 'active', 'admission_date' => '2025-09-01',
        ]);
        $this->enrollment = StudentEnrollment::create([
            'branch_id' => $this->branch->id, 'student_id' => $student->id,
            'academic_session_id' => $session->id, 'term_id' => $this->term->id,
            'class_section_id' => $this->section->id, 'residence_type' => 'day',
            'enrollment_date' => '2025-09-01', 'status' => 'active',
        ]);
        StudentSubject::create([
            'branch_id' => $this->branch->id,
            'student_enrollment_id' => $this->enrollment->id,
            'subject_id' => $this->subject->id, 'coefficient' => 1,
        ]);
    }

    private function submission(string $status = 'draft'): MarksSubmission
    {
        $submission = MarksSubmission::create([
            'branch_id' => $this->branch->id,
            'class_section_id' => $this->section->id,
            'subject_id' => $this->subject->id,
            'sequence_id' => $this->sequence->id,
            'teacher_id' => $this->admin->id,
            'status' => $status,
        ]);

        Mark::create([
            'branch_id' => $this->branch->id,
            'student_enrollment_id' => $this->enrollment->id,
            'subject_id' => $this->subject->id,
            'sequence_id' => $this->sequence->id,
            'score' => 15, 'is_absent' => false, 'status' => $status,
        ]);

        return $submission;
    }

    private function workflow(): MarksWorkflowService
    {
        return app(MarksWorkflowService::class);
    }

    public function test_the_happy_path_runs_draft_to_published(): void
    {
        $submission = $this->submission('draft');

        $this->workflow()->apply($submission, 'submitted');
        $this->assertSame('submitted', $submission->fresh()->status);

        $this->workflow()->apply($submission->fresh(), 'approved');
        $this->assertSame('approved', $submission->fresh()->status);

        $this->workflow()->apply($submission->fresh(), 'published');
        $this->assertSame('published', $submission->fresh()->status);
    }

    public function test_a_draft_cannot_be_approved_directly(): void
    {
        $submission = $this->submission('draft');

        // Regression: approve() had no state check at all.
        $this->expectException(RuntimeException::class);
        $this->workflow()->apply($submission, 'approved');
    }

    public function test_a_published_submission_cannot_be_reapproved(): void
    {
        $submission = $this->submission('published');

        $this->expectException(RuntimeException::class);
        $this->workflow()->apply($submission, 'approved');
    }

    public function test_marks_move_with_their_submission(): void
    {
        $submission = $this->submission('draft');

        $this->workflow()->apply($submission, 'submitted');
        $this->workflow()->apply($submission->fresh(), 'approved');

        // The two used to be able to disagree about the state of a class.
        $this->assertSame('approved', Mark::firstOrFail()->status);
        $this->assertSame('approved', $submission->fresh()->status);
    }

    public function test_returning_requires_a_reason(): void
    {
        $submission = $this->submission('submitted');

        $this->expectExceptionMessage('Say what needs correcting');
        $this->workflow()->apply($submission, 'returned');
    }

    public function test_returned_marks_can_be_resubmitted(): void
    {
        $submission = $this->submission('submitted');

        $this->workflow()->apply($submission, 'returned', 'Two scores are missing');
        $this->assertSame('returned', $submission->fresh()->status);

        $this->workflow()->apply($submission->fresh(), 'submitted');
        $this->assertSame('submitted', $submission->fresh()->status);
    }

    public function test_unpublishing_steps_back_to_approved(): void
    {
        $submission = $this->submission('published');

        $this->workflow()->apply($submission, 'unpublished');

        $this->assertSame('approved', $submission->fresh()->status);
        $this->assertSame('approved', Mark::firstOrFail()->status);
    }

    public function test_every_transition_is_logged(): void
    {
        $submission = $this->submission('draft');

        $this->workflow()->apply($submission, 'submitted');
        $this->workflow()->apply($submission->fresh(), 'returned', 'Check question 4');
        $this->workflow()->apply($submission->fresh(), 'submitted');

        $log = MarksWorkflowLog::orderBy('id')->get();

        $this->assertCount(3, $log);
        $this->assertSame('draft', $log[0]->from_status);
        $this->assertSame('returned', $log[1]->to_status);
        $this->assertSame('Check question 4', $log[1]->note);
        $this->assertSame($this->admin->id, $log[2]->user_id);
    }

    public function test_marks_cannot_be_edited_once_approved(): void
    {
        $submission = $this->submission('approved');

        $this->post(route('admin.marks.save'), [
            'class_section_id' => $this->section->id,
            'subject_id' => $this->subject->id,
            'sequence_id' => $this->sequence->id,
            'marks' => [
                ['enrollment_id' => $this->enrollment->id, 'score' => 3],
            ],
        ])->assertSessionHas('error');

        // Regression: saving overwrote approved marks AND reset them to draft,
        // leaving the submission reading "approved" while its marks did not.
        $mark = Mark::firstOrFail();
        $this->assertEquals(15, (float) $mark->score);
        $this->assertSame('approved', $mark->status);
        $this->assertSame('approved', $submission->fresh()->status);
    }

    public function test_marks_can_be_edited_while_returned(): void
    {
        $this->submission('returned');

        $this->post(route('admin.marks.save'), [
            'class_section_id' => $this->section->id,
            'subject_id' => $this->subject->id,
            'sequence_id' => $this->sequence->id,
            'marks' => [
                ['enrollment_id' => $this->enrollment->id, 'score' => 11],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertEquals(11, (float) Mark::firstOrFail()->score);
    }

    public function test_a_returned_sheet_offers_resubmit_and_goes_back_for_approval(): void
    {
        // The service always allowed returned → submitted, but the screen only
        // showed the button for drafts, so a corrected sheet was stuck.
        $session = AcademicSession::current();
        $submission = MarksSubmission::create([
            'branch_id' => $this->branch->id,
            'academic_session_id' => $session->id,
            'class_section_id' => $this->section->id,
            'subject_id' => $this->subject->id,
            'sequence_id' => $this->sequence->id,
            'teacher_id' => $this->admin->id,
            'status' => 'returned',
            'admin_comment' => 'Two scores are missing',
            'marks_entered' => 1, 'total_students' => 1,
        ]);

        $this->get(route('admin.marks.index', [
            'academic_session_id' => $session->id,
            'form_id' => $this->section->form_id,
            'class_section_id' => $this->section->id,
            'subject_id' => $this->subject->id,
            'term_id' => $this->term->id,
            'sequence_id' => $this->sequence->id,
        ]))->assertOk()
            ->assertSee(route('admin.marks.submit', $submission))
            ->assertSee('Resubmit for Approval');

        $this->post(route('admin.marks.save'), [
            'class_section_id' => $this->section->id,
            'subject_id' => $this->subject->id,
            'sequence_id' => $this->sequence->id,
            'marks' => [['enrollment_id' => $this->enrollment->id, 'score' => 12]],
        ])->assertSessionHas('success');

        $this->post(route('admin.marks.submit', $submission))->assertSessionHas('success');

        $this->assertSame('submitted', $submission->fresh()->status);
        $this->assertSame('submitted', Mark::firstOrFail()->status);
    }

    public function test_a_bulk_transition_skips_and_names_what_it_cannot_move(): void
    {
        $ready = $this->submission('submitted');

        $other = Subject::create([
            'branch_id' => $this->branch->id, 'name' => 'Art', 'code' => 'ART', 'is_active' => true,
        ]);
        $notReady = MarksSubmission::create([
            'branch_id' => $this->branch->id,
            'class_section_id' => $this->section->id,
            'subject_id' => $other->id,
            'sequence_id' => $this->sequence->id,
            'teacher_id' => $this->admin->id,
            'status' => 'draft',
        ]);

        $result = $this->workflow()->applyMany(
            MarksSubmission::with('subject')->whereIn('id', [$ready->id, $notReady->id])->get(),
            'approved'
        );

        $this->assertSame(1, $result['applied']);
        $this->assertSame(['Art'], $result['skipped']);
        $this->assertSame('approved', $ready->fresh()->status);
        $this->assertSame('draft', $notReady->fresh()->status);
    }

    public function test_the_controller_reports_an_invalid_transition(): void
    {
        $submission = $this->submission('draft');

        $this->post(route('admin.marks.approve', $submission))
            ->assertSessionHas('error');

        $this->assertSame('draft', $submission->fresh()->status);
    }

    public function test_publishing_from_the_screen_requires_approval_first(): void
    {
        $submission = $this->submission('submitted');

        $this->post(route('admin.exam-publishing.publish-subject'), [
            'submission_id' => $submission->id,
        ])->assertSessionHas('error');

        $this->assertSame('submitted', $submission->fresh()->status);
    }

    private function saveSheet(array $marks, array $extra = [])
    {
        return $this->post(route('admin.marks.save'), array_merge(['class_section_id' => $this->section->id, 'subject_id' => $this->subject->id,
            'sequence_id' => $this->sequence->id, 'marks' => $marks], $extra));
    }

    private function pupilNo(int $n): StudentEnrollment
    {
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'MAIN000'.($n + 1), 'first_name' => 'Pupil'.$n, 'last_name' => 'Test',
            'date_of_birth' => '2012-01-01', 'gender' => 'male', 'status' => 'active', 'admission_date' => '2025-09-01']);
        $enrollment = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->enrollment->academic_session_id,
            'term_id' => $this->term->id, 'class_section_id' => $this->section->id, 'residence_type' => 'day', 'enrollment_date' => '2025-09-01', 'status' => 'active']);
        StudentSubject::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'subject_id' => $this->subject->id, 'coefficient' => 1]);

        return $enrollment;
    }

    /** One row as the sheet sends it: the score typed, and the value the box had when drawn. */
    private function row(StudentEnrollment $e, $score, string $was, bool $absent = false): array
    {
        return array_filter(['enrollment_id' => $e->id, 'score' => $score, 'was' => $was, 'is_absent' => $absent ? '1' : null], fn ($v) => $v !== null) + ['was' => $was];
    }

    private function colleague(): User
    {
        $b = User::create(['first_name' => 'Head', 'last_name' => 'Teacher', 'email' => 'head@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $b->branches()->attach($this->branch->id, ['is_default' => true]);

        return $b;
    }

    private function scoreOf(StudentEnrollment $e)
    {
        return Mark::where('student_enrollment_id', $e->id)->value('score');
    }

    /** a) An empty sheet shared by two teachers: boxes I never touched raise no question (paxhitestbed round 4, R4). */
    public function test_boxes_left_untouched_on_a_shared_sheet_raise_no_question(): void
    {
        [$p1, $p2, $p3] = [$this->enrollment, $this->pupilNo(2), $this->pupilNo(3)];
        $me = $this->admin;
        $openedAt = now()->subMinutes(5)->timestamp;   // I opened the sheet before the colleague saved (the old page sent this)
        $this->actingAs($this->colleague());
        $this->saveSheet([$this->row($p1, 14, ''), $this->row($p2, 13, '')]);   // the colleague does pupils 1 and 2

        $this->actingAs($me);
        $this->saveSheet([$this->row($p1, '', ''), $this->row($p2, '', ''), $this->row($p3, 11, '')], ['opened_at' => $openedAt])   // drawn empty; I do pupil 3
            ->assertSessionHas('success')->assertSessionMissing('mark_conflicts');
        $this->assertEquals([14, 13, 11], [$this->scoreOf($p1), $this->scoreOf($p2), $this->scoreOf($p3)]);
    }

    /** b) A colleague corrects a box I never touched: no question, and the correction stays (R4). */
    public function test_a_colleagues_correction_to_a_box_i_did_not_touch_stands(): void
    {
        [$p1, $p2] = [$this->enrollment, $this->pupilNo(2)];
        $this->saveSheet([$this->row($p1, 14, '')]);
        $me = $this->admin;
        $this->actingAs($this->colleague());
        $this->saveSheet([$this->row($p1, 15, '14')]);                       // 14 corrected to 15

        $this->actingAs($me);
        $this->saveSheet([$this->row($p1, 14, '14'), $this->row($p2, 10, '')])   // my page still shows 14; I do pupil 2
            ->assertSessionHas('success')->assertSessionMissing('mark_conflicts');
        $this->assertEquals(15, $this->scoreOf($p1), 'the correction is not undone');
        $this->assertEquals(10, $this->scoreOf($p2));
    }

    /** c) After a conflict, correcting a mark I saved myself a moment before is not a conflict with myself (R4). */
    public function test_correcting_my_own_mark_after_a_conflict_is_not_a_conflict(): void
    {
        [$p1, $p2] = [$this->enrollment, $this->pupilNo(2)];
        $me = $this->admin;
        $this->actingAs($this->colleague());
        $this->saveSheet([$this->row($p1, 14, '')]);
        $this->actingAs($me);
        $this->saveSheet([$this->row($p1, 9, ''), $this->row($p2, 12, '')])->assertSessionHas('mark_conflicts');
        $this->assertEquals(12, $this->scoreOf($p2), 'the rest was saved');

        // The redrawn page: pupil 2 drawn as 12 (saved), pupil 1 asked about, drawn as the saved 14.
        $this->saveSheet([$this->row($p1, 9, '14'), $this->row($p2, 13, '12')], ['asked' => [$p1->id => 1], 'resolve' => [$p1->id => 'saved']])
            ->assertSessionHas('success')->assertSessionMissing('mark_conflicts');
        $this->assertEquals(13, $this->scoreOf($p2));
        $this->assertEquals(14, $this->scoreOf($p1));
    }

    /** d) "Keep mine" when mine is Absent: the absence is written, and the redraw shows it ticked (R4, data loss). */
    public function test_keep_mine_writes_an_absence_and_the_redraw_keeps_the_tick(): void
    {
        $p1 = $this->enrollment;
        $me = $this->admin;
        $this->actingAs($this->colleague());
        $this->saveSheet([$this->row($p1, 17, '')]);
        $this->actingAs($me);
        $this->saveSheet([$this->row($p1, null, '', absent: true)])
            ->assertSessionHas('mark_conflicts', fn ($c) => $c[$p1->id]['yours'] === 'Absent' && $c[$p1->id]['saved'] === '17');

        $html = $this->get(route('admin.marks.index', ['academic_session_id' => $p1->academic_session_id, 'form_id' => $this->section->form_id,
            'class_section_id' => $this->section->id, 'subject_id' => $this->subject->id, 'term_id' => $this->term->id, 'sequence_id' => $this->sequence->id]))->getContent();
        $this->assertMatchesRegularExpression('/id="absent-'.$p1->id.'"[^>]*checked/s', $html, 'mine (Absent) is redrawn');
        $this->assertStringContainsString('name="marks['.$p1->id.'][was]" value="17"', $html);

        // Sent again unanswered: asked again, nothing written.
        $this->saveSheet([$this->row($p1, null, '17', absent: true)], ['asked' => [$p1->id => 1]])->assertSessionHas('mark_conflicts');
        $this->assertEquals(17, $this->scoreOf($p1));

        $this->saveSheet([$this->row($p1, null, '17', absent: true)], ['asked' => [$p1->id => 1], 'resolve' => [$p1->id => 'mine']])->assertSessionHas('success');
        $mark = Mark::where('student_enrollment_id', $p1->id)->firstOrFail();
        $this->assertTrue((bool) $mark->is_absent);
        $this->assertNull($mark->score);
    }

    /** An answer counts only for the value it was given for: saved again since the question, it is asked again (round 4 review, 2). */
    public function test_keep_mine_does_not_overwrite_a_change_made_after_the_question(): void
    {
        $p1 = $this->enrollment;
        $me = $this->admin;
        $this->saveSheet([$this->row($p1, 12, '')]);
        $colleague = $this->colleague();
        $this->actingAs($colleague);
        $this->saveSheet([$this->row($p1, 14, '12')]);
        $this->actingAs($me);
        $this->saveSheet([$this->row($p1, 13, '12')])->assertSessionHas('mark_conflicts');   // drawn 12, I typed 13: asked, shown 14

        $this->actingAs($colleague);
        $this->saveSheet([$this->row($p1, 15, '14')]);                                      // the colleague makes it 15 meanwhile
        $this->actingAs($me);
        $this->saveSheet([$this->row($p1, 13, '14')], ['asked' => [$p1->id => 1], 'resolve' => [$p1->id => 'mine']])
            ->assertSessionHas('mark_conflicts', fn ($c) => $c[$p1->id]['saved'] === '15');
        $this->assertEquals(15, $this->scoreOf($p1), 'the 15 nobody asked me about stands');

        $this->saveSheet([$this->row($p1, 13, '15')], ['asked' => [$p1->id => 1], 'resolve' => [$p1->id => 'mine']])->assertSessionHas('success');
        $this->assertEquals(13, $this->scoreOf($p1), 'answered for the 15: mine is written');
    }

    /** "Keep mine" with a blank: the answer is the confirmation, no separate erase tick needed (R4). */
    public function test_keep_mine_with_a_blank_erases_without_the_erase_tick(): void
    {
        $p1 = $this->enrollment;
        $me = $this->admin;
        $this->actingAs($this->colleague());
        $this->saveSheet([$this->row($p1, 17, '')]);
        $this->actingAs($me);
        $this->saveSheet([$this->row($p1, '', '9')])->assertSessionHas('mark_conflicts');   // I cleared my 9; the colleague had saved 17

        $this->saveSheet([$this->row($p1, '', '17')], ['asked' => [$p1->id => 1], 'resolve' => [$p1->id => 'mine']])->assertSessionHas('success');
        $this->assertNull($this->scoreOf($p1));
    }

    /** Pressing Save on an unchanged sheet changes nothing: "changed by" names only who changed a mark (R8). */
    public function test_saving_an_unchanged_mark_does_not_restamp_it(): void
    {
        $this->saveSheet([['enrollment_id' => $this->enrollment->id, 'score' => 12]]);
        $mark = Mark::firstOrFail();
        $stamp = $mark->updated_at;

        $other = User::create(['first_name' => 'Tom', 'last_name' => 'Other', 'email' => 'tom@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $other->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->travel(30)->minutes();
        $this->actingAs($other);
        $this->saveSheet([['enrollment_id' => $this->enrollment->id, 'score' => 12]], ['opened_at' => now()->timestamp])->assertSessionHas('success');

        $this->assertSame($this->admin->id, $mark->fresh()->entered_by, 'still the one who entered it');
        $this->assertTrue($stamp->equalTo($mark->fresh()->updated_at), 'not restamped');
    }

    /** A blank box never erases a saved mark unless that is asked for (U7). */
    public function test_a_blank_box_does_not_erase_a_saved_mark_unless_asked(): void
    {
        $this->saveSheet([['enrollment_id' => $this->enrollment->id, 'score' => 12]]);

        $this->saveSheet([['enrollment_id' => $this->enrollment->id, 'score' => null]], ['opened_at' => now()->addMinute()->timestamp])
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'Ann Test'));
        $this->assertEquals(12, Mark::firstOrFail()->score, 'kept');

        $this->saveSheet([['enrollment_id' => $this->enrollment->id, 'score' => null]], ['opened_at' => now()->addMinute()->timestamp, 'clear_blanks' => 1]);
        $this->assertNull(Mark::firstOrFail()->score, 'erased when asked');
    }

    /** A quarter mark is kept as typed, shown as typed, and the sheet saves again (paxhitestbed round 4, R3/A11). */
    public function test_a_quarter_mark_is_kept_and_the_sheet_saves_again(): void
    {
        $this->saveSheet([['enrollment_id' => $this->enrollment->id, 'score' => 9.75]])->assertSessionHas('success');
        $this->assertEquals(9.75, (float) Mark::firstOrFail()->score, 'not rounded to 9.8');
        $this->assertEquals(9.75, (float) MarksSubmission::firstOrFail()->class_average, 'the average uses the same figure');

        $html = $this->get(route('admin.marks.index', ['academic_session_id' => $this->enrollment->academic_session_id, 'form_id' => $this->section->form_id,
            'class_section_id' => $this->section->id, 'subject_id' => $this->subject->id, 'term_id' => $this->term->id, 'sequence_id' => $this->sequence->id]))->assertOk()->getContent();
        $this->assertStringContainsString('value="9.75"', $html);
        $this->assertStringNotContainsString('step="0.25"', $html, 'no step the browser could hold a saved mark against');

        // Saving the sheet again, unchanged, goes through.
        $this->saveSheet([['enrollment_id' => $this->enrollment->id, 'score' => 9.75]], ['opened_at' => now()->addMinute()->timestamp])->assertSessionHas('success');

        // More than two decimals is refused in words that name the pupil, and the saved mark stays.
        $this->saveSheet([['enrollment_id' => $this->enrollment->id, 'score' => 9.755]])
            ->assertSessionHasNoErrors()->assertSessionHas('error', fn ($m) => str_contains($m, 'Ann Test 9.755'));
        $this->assertEquals(9.75, (float) Mark::firstOrFail()->score);
    }
}
