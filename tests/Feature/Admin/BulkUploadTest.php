<?php

namespace Tests\Feature\Admin;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\FeeStructure;
use App\Models\Form;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Migration day: a school's pupil list arrives as whatever Excel saved, in
 * French or English, and may be uploaded twice while it is being corrected.
 */
class BulkUploadTest extends TestCase
{
    use RefreshDatabase;

    private ClassSection $section;
    private Batch $batch;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'nursery_primary', 'pass_mark' => 10, 'max_mark' => 20]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $year = AcademicSession::create(['branch_id' => $branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        Term::create(['branch_id' => $branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $this->batch = Batch::create(['branch_id' => $branch->id, 'name' => '2026', 'shortcode' => '26', 'is_active' => true]);
        $form = Form::create(['branch_id' => $branch->id, 'name' => 'Primary 3', 'short_name' => 'P3', 'level' => 'primary', 'school_level' => 'nursery_primary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => 3, 'is_active' => true]);
        $this->section = ClassSection::create(['branch_id' => $branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'P3A', 'max_students' => 40, 'is_active' => true]);

        $tuition = FeeCategory::create(['branch_id' => $branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true, 'is_mandatory' => true]);
        FeeStructure::create(['branch_id' => $branch->id, 'academic_session_id' => $year->id, 'fee_category_id' => $tuition->id, 'form_id' => $form->id, 'amount' => 60000]);
    }

    private function upload(string $contents)
    {
        $file = UploadedFile::fake()->createWithContent('pupils.csv', $contents);

        return $this->post(route('admin.bulk-upload.upload'), [
            'csv_file' => $file, 'class_section_id' => $this->section->id, 'batch_id' => $this->batch->id,
        ]);
    }

    /** What a French Excel saves: semicolons, Windows-1252, day-first dates. */
    private function frenchExcelFile(): string
    {
        $csv = "Matricule;Nom;Prénom;Date de naissance;Sexe;Lieu de naissance;Father_Phone\r\n"
            ."OLD-0042;NGOÉ;Marie;05/06/2017;F;Bafoussam;677111222\r\n"
            .";TABI;Che;15/05/18;M;Bamenda;677333444\r\n"
            .";FRU;Ada;31/02/2017;X;;\r\n"
            .";;;;;;\r\n";

        return mb_convert_encoding($csv, 'Windows-1252', 'UTF-8');
    }

    public function test_a_french_excel_file_imports_with_fees_matricules_and_clear_errors(): void
    {
        $this->upload($this->frenchExcelFile())->assertRedirect()->assertSessionHas('success');

        $this->assertSame(2, Student::count());

        $marie = Student::where('student_id', 'OLD-0042')->firstOrFail();
        $this->assertSame('NGOÉ', $marie->last_name, 'accents survive the Windows encoding');
        $this->assertSame('2017-06-05', $marie->date_of_birth->toDateString(), 'day first: 5 June, not 6 May');
        $this->assertSame('female', $marie->gender);
        $this->assertSame('677111222', $marie->guardian->father_phone);

        $che = Student::where('first_name', 'Che')->firstOrFail();
        $this->assertSame('TS260001', $che->student_id, 'same matricule rule as the registration form');
        $this->assertSame('2018-05-15', $che->date_of_birth->toDateString());
        $this->assertSame($this->batch->id, $che->batch_id);

        $this->assertSame(2, StudentFee::count(), 'each pupil is billed the class fees');

        $errors = implode("\n", session('upload_errors'));
        $this->assertStringContainsString('FRU Ada', $errors);
        $this->assertStringContainsString('31/02/2017', $errors);
        $this->assertStringContainsString('"X"', $errors);
        $this->assertStringContainsString('phone', $errors);
    }

    public function test_uploading_the_same_file_again_adds_nobody_twice(): void
    {
        $this->upload($this->frenchExcelFile());
        $this->upload($this->frenchExcelFile())->assertSessionHas('error');

        $this->assertSame(2, Student::count());
        $this->assertStringContainsString('OLD-0042', implode("\n", session('upload_errors')));
    }

    public function test_the_template_round_trips(): void
    {
        $template = $this->get(route('admin.bulk-upload.template'))->assertSuccessful()->getContent();

        $this->upload("\xEF\xBB\xBF".$template)->assertSessionHas('success');

        $pupil = Student::firstOrFail();
        $this->assertSame('NGWA', $pupil->last_name);
        $this->assertSame('2018-05-15', $pupil->date_of_birth->toDateString());
    }

    /** Excel's 2.37677E+11 is not a phone number: refused, not stored (paxhitestbed round 4, U6). */
    public function test_a_phone_excel_turned_into_a_number_is_refused(): void
    {
        $this->upload("Nom;Prénom;Date de naissance;Sexe;Father_Phone\r\nNGOE;Marie;05/06/2017;F;2.37677E+11\r\n")->assertRedirect();

        $this->assertSame(0, Student::count());
        $this->assertStringContainsString('lost its digits in Excel', implode("\n", session('upload_errors')));
    }

    /** "abc" for a phone, a pupil born 1960, and the same child with other capitals are refused or skipped (round 4, H4). */
    public function test_bad_phones_unbelievable_dates_and_a_full_class_are_refused(): void
    {
        $this->upload("last_name,first_name,date_of_birth,gender,father_phone\nNGWA,Bih,15/05/2018,F,677000001\nGHI,Hope,15/05/1960,F,677000002\nJKL,Ivo,15/05/2018,M,abc\nngwa,BIH,15/05/2018,F,677000001\n");

        $this->assertSame(['Bih'], Student::pluck('first_name')->all());
        $errors = implode("\n", session('upload_errors') ?? []);
        $this->assertStringContainsString('past school age', $errors);
        $this->assertStringContainsString('"abc" is not a phone number', $errors);
        $this->assertStringContainsString('already registered as', implode("\n", (array) session('upload_skipped')) . $errors . json_encode(session()->all()));

        $this->section->update(['max_students' => 1]);
        $this->upload("last_name,first_name,date_of_birth,gender,father_phone\nMNO,Che,15/05/2018,M,677000003\n");
        $this->assertSame(1, Student::count(), 'the class is full');
        $this->assertStringContainsString('P3A is full', implode("\n", session('upload_errors') ?? []));
    }

    /** An existing school's file: a Primary 3 pupil admitted in Nursery at 3 is accepted (round 4 review, 1). */
    public function test_a_pupil_admitted_young_years_ago_is_accepted_from_a_file(): void
    {
        $born = today()->subYears(8)->subMonths(3)->format('d/m/Y');
        $admitted = today()->subYears(5)->format('d/m/Y');
        $this->upload("last_name,first_name,date_of_birth,gender,father_phone,admission_date\nNGWA,Bih,{$born},F,677000001,{$admitted}\n");

        $this->assertSame(['Bih'], Student::pluck('first_name')->all(), json_encode(session('upload_errors')));
    }


    public function test_a_quotation_mark_too_many_is_named_and_the_other_pupils_come_in(): void
    {
        $this->upload("matricule,last_name,first_name,date_of_birth,gender,place_of_birth,father_phone\nOLD-1,TABI,Che,15/05/2018,M,Bamenda,677333444\n"
            ."OLD-2,NGWA,Bih,16/05/2018,F,\"Bamenda,677333445\nOLD-3,FRU,Ada,17/05/2018,F,Buea,677333446\n")->assertSessionHas('success');

        $this->assertSame(['OLD-1'], Student::pluck('student_id')->all());
        $this->assertStringContainsString('place of birth is too long, or a quotation mark too many has taken the next lines with it', implode("\n", session('upload_errors')));
    }


    public function test_an_address_typed_on_two_lines_in_one_cell_is_an_address(): void
    {
        $this->upload("matricule,last_name,first_name,date_of_birth,gender,home_address,father_phone\nOLD-1,TABI,Che,15/05/2018,M,\"Mile 4, Nkwen,\nBehind the market\",677333444\n")->assertSessionHas('success');
        $this->assertSame('Mile 4, Nkwen, Behind the market', Student::where('student_id', 'OLD-1')->sole()->home_address);
    }
}
