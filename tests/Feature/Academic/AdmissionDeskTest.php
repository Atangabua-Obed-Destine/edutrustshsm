<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\Applicant;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The admissions desk (round 4, P8, P9 and P13): an application is enrolled
 * once, a matricule never meets another, next year's pupils can be admitted
 * now, a paper that is not out yet does not stop a pupil, and a record is
 * completed when the papers come.
 */
class AdmissionDeskTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private AcademicSession $year;
    private AcademicSession $nextYear;
    private Term $first;
    private Term $second;
    private ClassSection $class;
    private ClassSection $sixth;
    private Batch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-10 09:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'secondary']);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->nextYear = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2027/2028', 'start_date' => '2027-09-01', 'end_date' => '2028-07-31', 'status' => 'upcoming', 'is_current' => false]);
        AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'past', 'is_current' => false]);
        $this->first = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => false]);
        $this->second = Term::create(['branch_id' => $this->branch->id, 'term_number' => 2, 'name' => 'Second Term', 'start_date' => '2027-01-04', 'end_date' => '2027-03-26', 'is_current' => true]);
        $this->class = $this->section('Form 1', 'first_cycle', 1);
        $this->sixth = $this->section('Lower Sixth', 'second_cycle', 6);
        $this->batch = Batch::create(['branch_id' => $this->branch->id, 'name' => '2026', 'shortcode' => '26', 'is_active' => true]);
    }

    private function section(string $form, string $level, int $order): ClassSection
    {
        $f = Form::create(['branch_id' => $this->branch->id, 'name' => $form, 'short_name' => 'F'.$order, 'level' => $level, 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => $order, 'is_active' => true]);

        return ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $f->id, 'section' => 'A', 'name' => $form.' A', 'max_students' => 40, 'is_active' => true]);
    }

    private function application(array $more = []): AdmissionApplication
    {
        $applicant = Applicant::firstOrCreate(['email' => 'ann@example.test'], ['first_name' => 'Ann', 'last_name' => 'Applicant', 'password' => 'password']);

        return AdmissionApplication::create($more + [
            'branch_id' => $this->branch->id, 'applicant_id' => $applicant->id, 'application_number' => 'APP-'.str_pad((string) (AdmissionApplication::count() + 1), 4, '0', STR_PAD_LEFT),
            'academic_session_id' => $this->year->id, 'form_id' => $this->class->form_id,
            'first_name' => 'Ann', 'last_name' => 'Applicant', 'date_of_birth' => '2014-01-01', 'gender' => 'female',
            'emergency_contact_name' => 'Guardian', 'emergency_contact_phone' => '670000000', 'status' => 'accepted',
        ]);
    }

    private function enrol(AdmissionApplication $application, array $more = [])
    {
        return $this->from(route('admin.admissions.applications.show', $application))->post(route('admin.admissions.applications.enrol', $application), $more + [
            'form_id' => $this->class->form_id, 'batch_id' => $this->batch->id, 'class_section_id' => $this->class->id, 'term_id' => $this->second->id, 'residence_type' => 'day', 'admission_date' => '2027-02-10',
        ]);
    }

    private function pupil(string $matricule, array $more = []): Student
    {
        return Student::create($more + ['branch_id' => $this->branch->id, 'student_id' => $matricule, 'first_name' => 'Bih', 'last_name' => 'NGWA', 'date_of_birth' => '2014-05-15', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-08']);
    }

    private function seat(Student $student, ClassSection $class): StudentEnrollment
    {
        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->second->id, 'class_section_id' => $class->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);
    }

    private function family(): Applicant
    {
        $applicant = Applicant::create(['first_name' => 'Ann', 'last_name' => 'Applicant', 'email' => 'ann@example.test', 'password' => 'password']);
        $this->actingAs($applicant, 'applicant');

        return $applicant;
    }

    // ── P8 ────────────────────────────────────────────────────────────────

    public function test_an_application_is_enrolled_once_whatever_an_old_page_sends(): void
    {
        $application = $this->application();
        $this->enrol($application)->assertSessionHasNoErrors()->assertSessionHas('success');

        // The page opened before that still shows every button.
        $this->patch(route('admin.admissions.applications.update-status', $application), ['status' => 'under_review'])->assertSessionHas('error');
        $this->post(route('admin.admissions.applications.reject', $application), ['admin_notes' => 'Changed our mind'])->assertSessionHas('error');
        $this->post(route('admin.admissions.applications.accept', $application))->assertSessionHas('error');
        $this->enrol($application, ['another_child' => '1'])->assertSessionHas('error');

        $this->assertSame('enrolled', $application->fresh()->status);
        $this->assertSame(1, Student::count());

        // Reopened by an older version of the program: the pupil is the proof.
        $application->fresh()->update(['status' => 'accepted']);
        $this->enrol($application, ['another_child' => '1'])->assertSessionHas('error');
        $this->assertSame(1, Student::count());
    }

    public function test_a_new_matricule_never_meets_one_on_file(): void
    {
        $this->pupil('TS260001');
        $this->pupil('TS260009');
        $this->pupil('TS26X12');

        $application = $this->application();
        $this->enrol($application)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('TS260010', $application->fresh()->student->student_id);
    }

    public function test_a_pupil_can_be_admitted_for_next_year(): void
    {
        // The family chooses the year among those that are open.
        $this->family();
        $this->get(route('apply.create'))->assertOk()->assertSee('2027/2028')->assertDontSee('2025/2026');
        $form = ['form_id' => $this->class->form_id, 'first_name' => 'Ann', 'last_name' => 'Applicant', 'date_of_birth' => '2016-01-01', 'gender' => 'female', 'emergency_contact_name' => 'Guardian', 'emergency_contact_phone' => '670000000'];
        $past = AcademicSession::where('name', '2025/2026')->value('id');
        $this->post(route('apply.store'), $form + ['academic_session_id' => $past])->assertSessionHasErrors('academic_session_id');
        $this->post(route('apply.store'), $form)->assertSessionHasErrors('academic_session_id');
        $this->post(route('apply.store'), $form + ['academic_session_id' => $this->nextYear->id])->assertSessionHasNoErrors();
        $application = AdmissionApplication::sole();
        $this->assertSame($this->nextYear->id, (int) $application->academic_session_id);

        // Enrolled in that year, from its first term, whatever term is running now.
        $this->actingAs($this->admin, 'web');
        $application->update(['status' => 'accepted']);
        $this->get(route('admin.admissions.applications.show', $application))->assertOk()->assertSee('name="academic_session_id"', false);
        $this->enrol($application)->assertSessionHasNoErrors()->assertSessionHas('success');
        $place = StudentEnrollment::sole();
        $this->assertSame([$this->nextYear->id, $this->first->id], [(int) $place->academic_session_id, (int) $place->term_id]);

        // A child wanted this year after all is put in this year.
        $other = $this->application(['academic_session_id' => $this->nextYear->id, 'first_name' => 'Che']);
        $this->enrol($other, ['academic_session_id' => $this->year->id])->assertSessionHasNoErrors();
        $place = $other->fresh()->student->enrollments()->sole();
        $this->assertSame([$this->year->id, $this->second->id], [(int) $place->academic_session_id, (int) $place->term_id]);

        // The places counted are those of the year entered.
        $this->class->update(['max_students' => 1]);
        $full = $this->application(['academic_session_id' => $this->nextYear->id, 'first_name' => 'Dora']);
        $this->enrol($full)->assertSessionHasErrors('class_section_id');
    }

    public function test_an_application_for_a_year_that_is_over_enters_the_present_one(): void
    {
        $old = $this->application(['academic_session_id' => AcademicSession::where('name', '2025/2026')->value('id')]);
        $this->enrol($old)->assertSessionHasNoErrors();
        $this->assertSame($this->year->id, (int) StudentEnrollment::sole()->academic_session_id);
    }

    // ── P13 ───────────────────────────────────────────────────────────────

    public function test_a_pupil_enters_the_sixth_form_before_the_certificate_is_out(): void
    {
        $this->get(route('admin.students.create'))->assertOk()->assertDontSee('Mandatory for Second Cycle');
        $this->post(route('admin.students.store'), [
            'batch_id' => $this->batch->id, 'admission_date' => '2027-02-10', 'form_id' => $this->sixth->form_id, 'class_section_id' => $this->sixth->id, 'term_id' => $this->second->id, 'residence_type' => 'day',
            'first_name' => 'Eno', 'last_name' => 'TABI', 'date_of_birth' => '2010-03-01', 'gender' => 'male', 'emergency_contact_name' => 'Guardian', 'emergency_contact_phone' => '670000000',
        ])->assertSessionHasNoErrors();
        $eno = Student::sole();

        $this->get(route('admin.students.show', $eno))->assertOk()->assertSee('Still to bring')->assertSee('data-owes="gce_ol_certificate"', false);

        // The family is not stopped either.
        $this->family();
        $this->post(route('apply.store'), ['academic_session_id' => $this->year->id, 'form_id' => $this->sixth->form_id, 'first_name' => 'Ann', 'last_name' => 'Applicant', 'date_of_birth' => '2010-01-01', 'gender' => 'female', 'emergency_contact_name' => 'Guardian', 'emergency_contact_phone' => '670000000'])->assertSessionHasNoErrors();
    }

    public function test_the_school_can_list_who_owes_which_paper(): void
    {
        $eno = $this->pupil('TS260001', ['first_name' => 'Eno', 'birth_certificate' => 'b.pdf']);
        $this->seat($eno, $this->sixth);
        $fon = $this->pupil('TS260002', ['first_name' => 'Fon', 'birth_certificate' => 'b.pdf', 'gce_ol_certificate' => 'g.pdf']);
        $this->seat($fon, $this->sixth);
        $gana = $this->pupil('TS260003', ['first_name' => 'Gana']);
        $this->seat($gana, $this->class);
        // Those who left owe nothing any more.
        $this->pupil('TS260004', ['first_name' => 'Hawa', 'status' => 'withdrawn']);

        $listed = fn (string $paper) => $this->get(route('admin.students.index', ['owes' => $paper]))->assertOk()->viewData('students')->pluck('first_name')->sort()->values()->all();
        $this->assertSame(['Eno'], $listed('gce_ol_certificate'));
        $this->assertSame(['Gana'], $listed('birth_certificate'));
        $this->assertSame(['Gana'], $listed('primary_certificate'));
        $this->assertSame(['Eno', 'Gana'], $listed('any'));
        $this->get(route('admin.students.index', ['owes' => 'any']))->assertSee('Still to bring')->assertSee('GCE O Level Certificate');
    }

    // ── P9 ────────────────────────────────────────────────────────────────

    /** The edit form as it stands for this pupil, with the changes made. */
    private function save(Student $student, array $changes)
    {
        $student->refresh();

        return $this->put(route('admin.students.update', $student), $changes + [
            'first_name' => $student->first_name, 'last_name' => $student->last_name, 'date_of_birth' => $student->date_of_birth->toDateString(), 'gender' => $student->gender, 'status' => $student->status,
            'emergency_contact_name' => 'Guardian', 'emergency_contact_phone' => '670000000',
        ]);
    }

    public function test_a_record_is_completed_when_the_papers_come(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $eno = $this->pupil('TS260001', ['first_name' => 'Eno', 'birth_certificate' => 'students/documents/old.pdf']);
        $this->seat($eno, $this->sixth);

        $this->get(route('admin.students.edit', $eno))->assertOk()
            ->assertSee('enctype="multipart/form-data"', false)->assertSee('name="gce_ol_certificate_file"', false)->assertSee('name="allergies"', false)->assertSee('name="blood_group"', false);
        $this->save($eno, [
            'blood_group' => 'O+', 'allergies' => 'Groundnuts', 'medical_conditions' => 'Asthma', 'special_needs' => 'Sits in front', 'town' => 'Buea', 'region_of_origin' => 'South West', 'previous_school' => 'GHS Buea', 'previous_class' => 'Form 5',
            'gce_ol_certificate_file' => UploadedFile::fake()->create('ol.pdf', 10, 'application/pdf'), 'photo_file' => UploadedFile::fake()->image('eno.jpg'),
        ])->assertSessionHasNoErrors();
        $eno->refresh();
        $this->assertSame(['O+', 'Groundnuts', 'Asthma', 'Sits in front', 'Buea', 'South West', 'GHS Buea', 'Form 5'], [$eno->blood_group, $eno->allergies, $eno->medical_conditions, $eno->special_needs, $eno->town, $eno->region_of_origin, $eno->previous_school, $eno->previous_class]);
        Storage::disk('local')->assertExists($eno->gce_ol_certificate);
        Storage::disk('public')->assertExists($eno->photo);
        $this->assertSame('students/documents/old.pdf', $eno->birth_certificate, 'a paper not sent again stays');

        $this->get(route('admin.students.show', $eno))->assertSee('Groundnuts')->assertSee('Asthma')->assertDontSee('Still to bring');

        // A page opened before these boxes existed sends none of them, and empties nothing.
        $this->save($eno, ['nationality' => 'Cameroonian'])->assertSessionHasNoErrors();
        $this->assertSame(['O+', 'Groundnuts'], [$eno->fresh()->blood_group, $eno->fresh()->allergies]);

        $this->save($eno, ['birth_certificate_file' => UploadedFile::fake()->create('virus.exe', 10)])->assertSessionHasErrors('birth_certificate_file');
    }

    public function test_a_change_to_the_family_says_whose_it_also_is(): void
    {
        $family = Guardian::create(['branch_id' => $this->branch->id, 'father_name' => 'Peter', 'emergency_contact_name' => 'Guardian', 'emergency_contact_phone' => '670000000']);
        $bih = $this->pupil('TS260001', ['guardian_id' => $family->id]);
        $this->pupil('TS260002', ['guardian_id' => $family->id, 'first_name' => 'Che']);

        $this->save($bih, ['father_name' => 'Peter'])->assertSessionHas('success', fn ($m) => ! str_contains($m, 'Che'));
        $this->save($bih, ['father_name' => 'Paul'])->assertSessionHas('success', fn ($m) => str_contains($m, 'Che NGWA'));
    }

    // ── the second reading of round 4: s3, s5, s8 ─────────────────────────

    public function test_nobody_is_registered_into_no_class(): void
    {
        $sent = [
            'batch_id' => $this->batch->id, 'admission_date' => '2027-02-10', 'form_id' => $this->class->form_id, 'class_section_id' => $this->class->id, 'term_id' => $this->second->id, 'residence_type' => 'day',
            'first_name' => 'Eno', 'last_name' => 'TABI', 'date_of_birth' => '2014-03-01', 'gender' => 'male', 'emergency_contact_name' => 'Guardian', 'emergency_contact_phone' => '670000000',
        ];
        $this->year->update(['is_current' => false, 'status' => 'past']);

        $this->get(route('admin.students.create'))->assertRedirect(route('admin.students.index'))->assertSessionHas('error', fn ($said) => str_contains($said, 'No school year is open'));
        $this->from(route('admin.students.create'))->post(route('admin.students.store'), $sent)->assertSessionHas('error', fn ($said) => str_contains($said, 'No school year is open'))->assertSessionHasInput('first_name', 'Eno');
        $this->assertSame(0, Student::count());
    }

    public function test_a_list_with_nobody_in_it_says_what_that_means(): void
    {
        $list = fn (array $ask) => $this->get(route('admin.students.index', $ask))->assertOk();
        $list([])->assertSee('Begin by admitting a new student.');
        $this->seat($this->pupil('TS260001', ['birth_certificate' => 'b.pdf', 'primary_certificate' => 'p.pdf']), $this->class);

        $list(['owes' => 'birth_certificate'])->assertSee('Nobody still has to bring this.')->assertDontSee('Begin by admitting');
        $list(['search' => 'Zeno'])->assertSee('No student fits all of this.')->assertDontSee('Begin by admitting');
    }

    public function test_a_paper_on_the_wrong_pupil_can_be_taken_off(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('students/documents/ann.pdf', 'x');
        Storage::disk('local')->put('students/documents/shared.pdf', 'x');
        Storage::disk('public')->put('students/photos/bih.jpg', 'x');
        $bih = $this->pupil('TS260001', ['birth_certificate' => 'students/documents/ann.pdf', 'primary_certificate' => 'students/documents/shared.pdf', 'photo' => 'students/photos/bih.jpg']);
        // The application Bih came from shows the same file.
        $this->application(['primary_certificate' => 'students/documents/shared.pdf']);
        $this->get(route('admin.students.edit', $bih))->assertOk()->assertSee('name="take_off[]" value="birth_certificate"', false)->assertDontSee('name="take_off[]" value="medical_certificate"', false);

        $this->save($bih, ['take_off' => ['birth_certificate', 'primary_certificate']])->assertSessionHasNoErrors();
        $this->assertSame([null, null, 'students/photos/bih.jpg'], array_values($bih->fresh()->only(['birth_certificate', 'primary_certificate', 'photo'])));
        Storage::disk('local')->assertMissing('students/documents/ann.pdf');
        Storage::disk('local')->assertExists('students/documents/shared.pdf');
        Storage::disk('public')->assertExists('students/photos/bih.jpg');

        // A box of another name takes nothing off.
        $this->save($bih, ['take_off' => ['first_name']])->assertSessionHasErrors('take_off.0');
        // A file chosen for the same box takes its place.
        $this->save($bih, ['take_off' => ['photo'], 'photo_file' => \Illuminate\Http\UploadedFile::fake()->image('new.jpg')])->assertSessionHasNoErrors();
        $this->assertNotNull($bih->fresh()->photo);
        $this->assertNotSame('students/photos/bih.jpg', $bih->fresh()->photo);
    }
}
