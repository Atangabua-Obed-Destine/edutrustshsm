<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\GradeScale;
use App\Models\Guardian;
use App\Models\Mark;
use App\Models\MarksSubmission;
use App\Models\NurseryAssessment;
use App\Models\NurseryCompetence;
use App\Models\NurseryLearningArea;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Subject;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Services\Migration\GoLiveCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A school that is already running joins the system in its third term:
 * today's pupils registered, a pupil who changed class and one who has left
 * placed in the earlier terms, the six sequences of the first two terms
 * imported class by class, approved and worked out, nursery ratings, staff,
 * parent slips, the go-live check and the signature.
 */
class DataMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private AcademicSession $session;
    /** @var array<int, Term> */
    private array $terms = [];
    /** @var array<int, Sequence> */
    private array $seq = [];
    private Batch $batch;
    private Form $primary;
    private ClassSection $p3a;
    private ClassSection $p3b;
    private Form $nursery;
    private ClassSection $n1;
    private FeeCategory $tuition;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2027-04-20 09:00'));
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Practice Nursery and Primary', 'school_code' => 'PNP',
            'school_level_mode' => 'nursery_primary', 'pass_mark' => 10, 'max_mark' => 20, 'promotion_threshold' => 10, 'student_id_prefix' => 'PNP']);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->session = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        foreach ([[1, 'First Term', '2026-09-01', '2026-12-15'], [2, 'Second Term', '2027-01-04', '2027-03-26'], [3, 'Third Term', '2027-04-12', '2027-07-15']] as [$n, $name, $from, $to]) {
            $this->terms[$n] = Term::create(['branch_id' => $this->branch->id, 'term_number' => $n, 'name' => $name, 'start_date' => $from, 'end_date' => $to, 'is_current' => $n === 3]);
        }
        $this->batch = Batch::create(['branch_id' => $this->branch->id, 'name' => '2026', 'shortcode' => '26', 'is_active' => true]);

        $this->primary = Form::create(['branch_id' => $this->branch->id, 'name' => 'Primary 3', 'short_name' => 'P3', 'level' => 'primary', 'school_level' => 'nursery_primary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => 3, 'is_active' => true]);
        $this->p3a = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->primary->id, 'section' => 'A', 'name' => 'P3A', 'max_students' => 40, 'is_active' => true]);
        $this->p3b = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->primary->id, 'section' => 'B', 'name' => 'P3B', 'max_students' => 40, 'is_active' => true]);
        $this->nursery = Form::create(['branch_id' => $this->branch->id, 'name' => 'Nursery 1', 'short_name' => 'N1', 'level' => 'nursery', 'school_level' => 'nursery_primary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $this->n1 = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nursery->id, 'section' => 'A', 'name' => 'N1', 'max_students' => 30, 'is_active' => true]);

        foreach ([['Mathematics', 'MATH'], ['English Language', 'ENG']] as [$name, $code]) {
            $s = Subject::create(['branch_id' => $this->branch->id, 'name' => $name, 'code' => $code, 'school_level' => 'nursery_primary', 'is_active' => true]);
            DB::table('form_subject')->insert(['form_id' => $this->primary->id, 'subject_id' => $s->id, 'coefficient' => 2, 'type' => 'core']);
        }
        for ($n = 1; $n <= 6; $n++) {
            $this->seq[$n] = Sequence::create(['branch_id' => $this->branch->id, 'name' => "Sequence $n", 'sequence_number' => $n, 'weight' => 1]);
            DB::table('form_sequence')->insert(['form_id' => $this->primary->id, 'term_id' => $this->terms[(int) ceil($n / 2)]->id, 'sequence_id' => $this->seq[$n]->id]);
        }
        foreach ([['A', 16, 20], ['B', 14, 15.99], ['C', 10, 13.99], ['D', 0, 9.99]] as $i => [$g, $min, $max]) {
            GradeScale::create(['branch_id' => $this->branch->id, 'grade' => $g, 'min_mark' => $min, 'max_mark' => $max, 'description' => $g, 'display_order' => $i + 1]);
        }
        $area = NurseryLearningArea::create(['branch_id' => $this->branch->id, 'name' => 'Language', 'display_order' => 1, 'is_active' => true]);
        foreach (['Listens to a story', 'Names colours'] as $i => $d) {
            NurseryCompetence::create(['branch_id' => $this->branch->id, 'nursery_learning_area_id' => $area->id, 'form_id' => $this->nursery->id, 'description' => $d, 'display_order' => $i, 'is_active' => true]);
        }
        $this->tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition Fee', 'code' => 'TUI', 'is_tuition' => true, 'is_mandatory' => true, 'is_active' => true]);
        foreach ([$this->primary, $this->nursery] as $form) {
            $this->post(route('admin.fee-structures.store'), ['form_id' => $form->id, 'fees' => [['category_id' => $this->tuition->id, 'amount' => 90000]]])->assertSessionHasNoErrors();
        }
    }

    private function csv(array $lines): UploadedFile
    {
        $text = "sep=,\n".implode("\n", array_map(fn ($l) => implode(',', array_map(fn ($v) => str_contains((string) $v, ',') ? '"'.$v.'"' : $v, $l)), $lines))."\n";

        return UploadedFile::fake()->createWithContent('file.csv', $text);
    }

    private function ok(\Illuminate\Testing\TestResponse $r): \Illuminate\Testing\TestResponse
    {
        $this->assertTrue(session()->has('success'), 'refused: '.json_encode([session('error'), session('upload_errors')]));

        return $r;
    }

    private function registerToday(): void
    {
        $head = ['matricule', 'last_name', 'first_name', 'date_of_birth', 'gender', 'mother_name', 'mother_phone'];
        $this->post(route('admin.bulk-upload.upload'), ['class_section_id' => $this->p3a->id, 'batch_id' => $this->batch->id, 'csv_file' => $this->csv([
            $head, ['PNP001', 'Ngwa', 'Peter', '14/03/2018', 'M', 'Mami Ngwa', '677000001'], ['PNP002', 'Ebot', 'Grace', '02/05/2018', 'F', 'Mami Ebot', '677000002'],
            ['PNP003', 'Tabi', 'Joel', '20/06/2018', 'M', 'Mami Tabi', '677000003'],
        ])])->assertSessionHas('success');
        $this->post(route('admin.bulk-upload.upload'), ['class_section_id' => $this->n1->id, 'batch_id' => $this->batch->id, 'csv_file' => $this->csv([
            $head, ['PNP010', 'Fon', 'Lily', '10/01/2023', 'F', 'Mami Fon', '677000010'],
        ])])->assertSessionHas('success');
    }

    private function marks(ClassSection $class, int $sequence, array $rows): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('admin.data-migration.marks.upload', [$class, $this->seq[$sequence]]), ['csv_file' => $this->csv(array_merge([['matricule', 'name', 'MATH - Mathematics', 'ENG - English Language']], $rows))]);
    }

    public function test_a_school_joining_in_the_third_term(): void
    {
        $this->registerToday();
        $billed = StudentFee::count();
        $this->assertSame(4, $billed, 'each pupil on the roll today is billed once');

        // Joel was in P3B in the first term; Mary was in P3A for two terms and has left.
        $this->ok($this->post(route('admin.data-migration.places.upload'), ['csv_file' => $this->csv([
            ['matricule', 'last_name', 'first_name', 'gender', 'date_of_birth', 'class', 'terms', 'left_on', 'left_how', 'reason'],
            ['PNP003', '', '', '', '', 'P3B', '1', '', '', ''],
            ['PNP009', 'Mbah', 'Mary', 'F', '01/02/2018', 'P3A', '1 2', '20/03/2027', 'transferred', 'Moved to Douala'],
        ])]));
        $mary = Student::where('student_id', 'PNP009')->firstOrFail();
        $this->assertSame('withdrawn', $mary->status, 'the pupil who left is recorded as gone');
        $this->assertSame(2, StudentEnrollment::where('student_id', $mary->id)->where('status', 'completed')->count());

        // The template of P3A's first sequence lists Mary, not Joel (in P3B then).
        $template = $this->get(route('admin.data-migration.marks.template', [$this->p3a, $this->seq[1]]))->assertOk()->getContent();
        $this->assertStringContainsString('PNP009', $template);
        $this->assertStringNotContainsString('PNP003', $template);
        $this->assertStringContainsString('MATH - Mathematics', $template);

        // The current term's sequences are the teachers', not an import.
        $this->marks($this->p3a, 5, [['PNP001', '', '12', '13']])->assertSessionHas('error');

        foreach ([1, 2] as $s) {
            $this->ok($this->marks($this->p3a, $s, [['PNP001', '', '14', '12'], ['PNP002', '', '9.5', 'ABS'], ['PNP009', '', '11', '10']]));
        }
        $this->marks($this->p3b, 1, [['PNP003', '', '13', '15']])->assertSessionHas('success');
        $this->marks($this->p3b, 2, [['', 'Tabi Joel', '12', '14']])->assertSessionHas('success');
        foreach ([3, 4] as $s) {
            $this->marks($this->p3a, $s, [['PNP001', '', '15', '13'], ['PNP002', '', '10', '11'], ['PNP003', '', '12', '12'], ['PNP009', '', '9', '8']])->assertSessionHas('success');
        }
        $this->assertSame(StudentFee::count(), $billed, 'places in earlier terms bill nothing');
        $this->assertSame(0, Mark::where('status', '!=', 'submitted')->count(), 'imported marks wait for approval');
        $this->assertTrue(Mark::where('is_absent', true)->exists(), 'ABS is an absence');

        // Not yet approved: nothing is worked out.
        $this->post(route('admin.data-migration.results', $this->terms[1]))->assertSessionHas('error');
        Mark::query()->update(['status' => 'approved']);
        MarksSubmission::query()->update(['status' => 'approved', 'approved_by' => $this->admin->id, 'approved_at' => now()]);

        $this->post(route('admin.data-migration.results', $this->terms[1]))->assertSessionHas('success');
        $this->post(route('admin.data-migration.results', $this->terms[2]))->assertSessionHas('success');
        $t1 = fn (ClassSection $c) => TermResult::where('term_id', $this->terms[1]->id)->whereHas('enrollment', fn ($q) => $q->where('class_section_id', $c->id))->count();
        $this->assertSame(3, $t1($this->p3a), 'term 1 in P3A: Peter, Grace and Mary who has left');
        $this->assertSame(1, $t1($this->p3b), 'term 1 in P3B: Joel, before he moved');
        $this->assertSame(4, TermResult::where('term_id', $this->terms[2]->id)->count(), 'term 2: everyone in P3A');

        // Nursery: the ratings of each term that is over.
        $c = NurseryCompetence::orderBy('id')->get();
        foreach ([1, 2] as $n) {
            $this->ok($this->post(route('admin.data-migration.ratings.upload', [$this->n1, $this->terms[$n]]), ['csv_file' => $this->csv([
                ['matricule', 'name', 'C'.$c[0]->id.' - '.$c[0]->description, 'Names colours', 'remark', 'days_present', 'days_absent'],
                ['PNP010', '', 'A', $n === 1 ? 'D' : 'A', 'A cheerful start', '58', '2'],
            ])]));
        }
        $this->assertSame(2, NurseryAssessment::where('term_id', $this->terms[1]->id)->count());
        $this->assertSame('acquired', NurseryAssessment::where('term_id', $this->terms[2]->id)->where('nursery_competence_id', $c[1]->id)->value('rating'));

        // The hub: every term over is checked, the figures are there to compare.
        $page = $this->get(route('admin.data-migration.index'))->assertOk();
        $page->assertSee('First Term: marks and results')->assertSee('Second Term: marks and results');
        $states = collect(app(GoLiveCheck::class)->checks())->keyBy('key');
        $this->assertSame('ok', $states['term-'.$this->terms[1]->id]['state']);
        $this->assertSame('ok', $states['term-'.$this->terms[2]->id]['state']);
        $this->get(route('admin.data-migration.marks'))->assertOk()->assertSee('P3B');

        $this->post(route('admin.data-migration.sign-off'), ['note' => 'Principal and bursar, with the registers and the fees book'])->assertSessionHas('success');
        $signed = GoLiveCheck::signed();
        $this->assertSame('Ada Admin', $signed['by']);
        $this->assertSame(4, $signed['figures']['pupils']);
        $this->assertSame(360000.0, (float) $signed['figures']['expected']);
    }

    public function test_a_mark_sheet_with_one_bad_line_imports_nothing(): void
    {
        $this->registerToday();
        $this->marks($this->p3a, 1, [['PNP001', '', '14', '12'], ['PNP002', '', '25', '10'], ['NOPE', '', '10', '10']])
            ->assertSessionHas('error')->assertSessionHas('upload_errors', fn ($e) => count($e) === 2);
        $this->assertSame(0, Mark::count());
        $this->assertSame(0, StudentEnrollment::where('status', 'completed')->count(), 'no place made for a refused file');
    }

    public function test_staff_logins_and_parent_slips(): void
    {
        $this->registerToday();
        $this->get(route('admin.data-migration.staff'))->assertOk();
        $this->get(route('admin.data-migration.staff.template'))->assertOk();
        $this->post(route('admin.data-migration.staff.upload'), ['csv_file' => $this->csv([
            ['staff_id', 'last_name', 'first_name', 'gender', 'phone', 'email', 'roles', 'post', 'pay', 'basic_salary'],
            ['', 'Nfor', 'Paul', 'M', '677100001', '', 'teacher', 'Class teacher', 'monthly', '85000'],
            ['', 'Ewane', 'Rose', 'F', '677100002', 'rose@example.test', 'teacher, accountant', 'Bursar', 'monthly', '120000'],
        ])])->assertSessionHas('success')->assertSessionHas('staff_added', fn ($a) => count($a) === 2 && ! empty($a[0]['password']));
        $rose = User::where('email', 'rose@example.test')->firstOrFail();
        $this->assertTrue($rose->roles()->where('name', 'accountant')->exists());
        $this->assertTrue((bool) $rose->must_change_password);

        $this->get(route('admin.data-migration.parents'))->assertOk();
        $page = $this->post(route('admin.data-migration.slips'), ['class_section_id' => $this->p3a->id])->assertOk();
        $page->assertSee('parent/claim?token=', false)->assertSee('Peter')->assertSee('Grace');
        $this->assertSame(3, Guardian::whereNotNull('invite_token')->where('invite_expires_at', '>', now()->addDays(29))->count());
    }

    public function test_the_data_pack_and_an_excel_upload(): void
    {
        $this->get(route('admin.data-migration.pack'))->assertOk()->assertHeader('content-disposition');
        $this->get(route('admin.data-migration.guide'))->assertOk()->assertSee('Second Term');

        // An Excel sheet as the school fills it: a date cell and a long phone number.
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([['last_name', 'first_name', 'date_of_birth', 'gender', 'mother_name', 'mother_phone'], ['Achu', 'Ruth', null, 'F', 'Mami Achu', 677000099]]);
        $sheet->setCellValue('C2', \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new \DateTime('2018-07-09')));
        $sheet->getStyle('C2')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $path = tempnam(sys_get_temp_dir(), 'pk').'.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
        $this->post(route('admin.bulk-upload.upload'), ['class_section_id' => $this->p3a->id, 'batch_id' => $this->batch->id,
            'csv_file' => new UploadedFile($path, 'pupils.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true)])->assertSessionHas('success');
        $ruth = Student::where('first_name', 'Ruth')->firstOrFail();
        $this->assertSame('2018-07-09', $ruth->date_of_birth->toDateString());
        $this->assertSame('677000099', $ruth->guardian?->mother_phone);
    }

    public function test_a_new_kind_of_fee_is_filed_under_its_budget_line(): void
    {
        app(\App\Services\BudgetLineTemplate::class)->load();
        $this->post(route('admin.fee-categories.store'), ['name' => 'GCE Examination Fee', 'code' => 'GCE', 'is_mandatory' => 0, 'is_active' => 1]);
        $fee = FeeCategory::where('code', 'GCE')->firstOrFail();
        $line = DB::table('default_account_mappings')->where('mapping_type', 'fee_payment')->where('category_id', $fee->id)->value('budget_line_id');
        $this->assertSame('614', DB::table('budget_lines')->where('id', $line)->value('code'));
    }

    public function test_a_secondary_school_joining_in_the_second_term_with_an_optional_subject(): void
    {
        SchoolSetting::query()->update(['school_level_mode' => 'both']);
        Term::query()->update(['is_current' => false]);
        $this->terms[2]->update(['is_current' => true]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'secondary', 'school_level' => 'secondary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => 7, 'is_active' => true]);
        $f1 = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1 A', 'max_students' => 60, 'is_active' => true]);
        $bio = Subject::create(['branch_id' => $this->branch->id, 'name' => 'Biology', 'code' => 'BIO', 'school_level' => 'secondary', 'is_active' => true]);
        $fre = Subject::create(['branch_id' => $this->branch->id, 'name' => 'French', 'code' => 'FRE', 'school_level' => 'secondary', 'is_active' => true]);
        DB::table('form_subject')->insert(['form_id' => $form->id, 'subject_id' => $bio->id, 'coefficient' => 3, 'type' => 'core']);
        DB::table('form_subject')->insert(['form_id' => $form->id, 'subject_id' => $fre->id, 'coefficient' => 2, 'type' => 'elective']);
        foreach ([1, 2] as $n) {
            DB::table('form_sequence')->insert(['form_id' => $form->id, 'term_id' => $this->terms[1]->id, 'sequence_id' => $this->seq[$n]->id]);
        }
        $this->post(route('admin.fee-structures.store'), ['form_id' => $form->id, 'fees' => [['category_id' => $this->tuition->id, 'amount' => 120000]]])->assertSessionHasNoErrors();
        $this->ok($this->post(route('admin.bulk-upload.upload'), ['class_section_id' => $f1->id, 'batch_id' => $this->batch->id, 'csv_file' => $this->csv([
            ['matricule', 'last_name', 'first_name', 'date_of_birth', 'gender', 'father_name', 'father_phone'],
            ['S001', 'Atem', 'Brian', '11/11/2014', 'M', 'Papa Atem', '677200001'], ['S002', 'Bih', 'Clara', '05/04/2014', 'F', 'Papa Bih', '677200002'],
        ])]));

        $this->ok($this->post(route('admin.data-migration.marks.upload', [$f1, $this->seq[1]]), ['csv_file' => $this->csv([
            ['matricule', 'name', 'Biology', 'FRE'], ['S001', '', '13', '15'], ['S002', '', '11', ''],
        ])]));
        $place = fn (string $m) => StudentEnrollment::where('term_id', $this->terms[1]->id)->whereHas('student', fn ($q) => $q->where('student_id', $m))->firstOrFail();
        $this->assertSame('completed', $place('S001')->status);
        $takes = fn (string $m) => DB::table('student_subjects')->where('student_enrollment_id', $place($m)->id)->pluck('subject_id')->all();
        $this->assertContains($fre->id, $takes('S001'), 'a mark in the optional subject means the pupil takes it');
        $this->assertNotContains($fre->id, $takes('S002'), 'no mark, not taken');
        $this->get(route('admin.data-migration.marks'))->assertOk()->assertSee('Form 1 A')->assertDontSee('Third Term');
    }

    public function test_only_those_with_the_right_see_it(): void
    {
        $teacher = User::create(['first_name' => 'Tim', 'last_name' => 'Teacher', 'email' => 't@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true]);
        $teacher->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($teacher)->get(route('admin.data-migration.index'))->assertForbidden();
        $this->assertNull(Setting::get(GoLiveCheck::SIGNED));
    }
}
