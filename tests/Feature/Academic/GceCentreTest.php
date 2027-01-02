<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\GceBoardPayment;
use App\Models\GceCandidate;
use App\Models\GceExternalCandidate;
use App\Models\GcePayment;
use App\Models\GcePriorResult;
use App\Models\GceRegistrationSession;
use App\Models\GceSubject;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\User;
use App\Services\DaybookService;
use App\Services\GceMoney;
use App\Services\GceRegistrationService;
use App\Support\GceCentre;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * A school that is an approved GCE centre (2027-01-01): the switch, outside
 * candidates, the Board's rules, fee lines kept as they were, and GCE money
 * split between the Board (held, a liability) and the school (its service
 * charge). Ledger figures are read with raw SQL, not back from the code.
 */
class GceCentreTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private AcademicSession $year;
    private Form $formFive;
    private ClassSection $section;
    private GceRegistrationSession $series;
    private PaymentAccount $cash;
    /** @var array<string, ChartOfAccount> */
    private array $a = [];
    /** @var array<string, GceSubject> */
    private array $s = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 10:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $this->admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test',
            'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
        ]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test College', 'school_code' => 'TC']);

        $this->year = AcademicSession::create([
            'branch_id' => $this->branch->id, 'name' => '2026/2027',
            'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true,
        ]);
        Term::create([
            'branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term',
            'start_date' => '2026-09-01', 'end_date' => '2026-12-15', 'is_current' => true,
        ]);
        $this->formFive = Form::create([
            'branch_id' => $this->branch->id, 'name' => 'Form 5', 'short_name' => 'F5', 'level' => 'first_cycle',
            'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 5, 'is_active' => true,
        ]);
        $this->section = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $this->formFive->id,
            'section' => 'A', 'name' => 'Form 5A', 'max_students' => 40, 'is_active' => true,
        ]);

        $this->series = GceRegistrationSession::create([
            'branch_id' => $this->branch->id, 'academic_session_id' => $this->year->id,
            'name' => 'June 2027 O-Level', 'level' => 'o_level', 'exam_year' => 2027, 'centre_number' => '12345',
            'closes_on' => '2026-12-31', 'status' => 'open',
            'service_charge_pupil' => 2000, 'service_charge_external' => 5000,
        ] + GceRegistrationSession::BOARD_DEFAULTS['o_level']);
        $this->series->forms()->sync([$this->formFive->id]);

        // English, French, Mathematics compulsory; Religious Studies allows the
        // 11th; Biology and Chemistry have a practical.
        foreach ([
            ['0530', 'English Language', true, false, false], ['0535', 'French', true, false, false],
            ['0570', 'Mathematics', true, false, false], ['0580', 'Religious Studies', false, true, false],
            ['0510', 'Biology', false, false, true], ['0515', 'Chemistry', false, false, true],
            ['0520', 'Physics', false, false, false], ['0525', 'Geography', false, false, false],
            ['0540', 'History', false, false, false], ['0545', 'Economics', false, false, false],
            ['0550', 'Literature in English', false, false, false], ['0555', 'Computer Science', false, false, false],
        ] as [$code, $name, $compulsory, $eleventh, $practical]) {
            $this->s[$name] = GceSubject::create([
                'branch_id' => $this->branch->id, 'code' => $code, 'name' => $name, 'level' => 'o_level', 'is_active' => true,
                'is_compulsory' => $compulsory, 'allows_eleventh' => $eleventh, 'has_practical' => $practical,
            ]);
        }

        $fy = FiscalYear::create([
            'branch_id' => $this->branch->id, 'name' => 'FY2026',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true, 'is_closed' => false,
        ]);
        $fy->generatePeriods();
        foreach ([
            ['4718', 4, 'credit', 'Money held for the GCE Board', 'liability'],
            ['7068', 7, 'credit', 'Other services', 'revenue'],
            ['571', 5, 'debit', 'Cash', 'asset'],
        ] as [$code, $class, $normal, $name, $type]) {
            $this->a[$code] = ChartOfAccount::create([
                'branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => $type, 'normal_balance' => $normal,
                'account_category' => 'detail', 'is_active' => true,
            ]);
        }
        $type = PaymentAccountType::firstOrCreate(['slug' => 'cash'], ['branch_id' => $this->branch->id, 'title' => 'Cash', 'status' => true]);
        $this->cash = PaymentAccount::create([
            'branch_id' => $this->branch->id, 'title' => 'Bursar cash', 'account_type_id' => $type->id,
            'chart_of_account_id' => $this->a['571']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ────────────────────────────────────────────────────

    private function centreOn(bool $accounts = true): void
    {
        GceCentre::put([
            'centre' => true, 'centre_number' => '12345',
            'board_account_id' => $accounts ? $this->a['4718']->id : null,
            'service_account_id' => $accounts ? $this->a['7068']->id : null,
        ]);
    }

    private function accountsOnly(): void
    {
        GceCentre::put(['centre' => false, 'centre_number' => null,
            'board_account_id' => $this->a['4718']->id, 'service_account_id' => $this->a['7068']->id]);
    }

    private function registration(): GceRegistrationService
    {
        return app(GceRegistrationService::class);
    }

    private function money(): GceMoney
    {
        return app(GceMoney::class);
    }

    /** @return array<int, int> */
    private function ids(string ...$names): array
    {
        return array_map(fn ($n) => $this->s[$n]->id, $names);
    }

    /** Six subjects with the three compulsory ones. */
    private function sound(): array
    {
        return $this->ids('English Language', 'French', 'Mathematics', 'Biology', 'Physics', 'Geography');
    }

    private function outsider(string $first = 'Paul', ?string $idCard = '111222333'): GceExternalCandidate
    {
        return GceExternalCandidate::create([
            'branch_id' => $this->branch->id, 'last_name' => 'Nkem', 'first_name' => $first, 'gender' => 'male',
            'date_of_birth' => '2004-05-01', 'place_of_birth' => 'Bamenda', 'id_card_number' => $idCard, 'phone' => '677000000',
        ]);
    }

    private function pupil(string $first = 'Ann', string $matricule = 'MAIN0001'): Student
    {
        $student = Student::create([
            'branch_id' => $this->branch->id, 'student_id' => $matricule, 'first_name' => $first, 'last_name' => 'Test',
            'date_of_birth' => '2010-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-01',
        ]);
        StudentEnrollment::create([
            'branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->year->id,
            'term_id' => Term::first()->id, 'class_section_id' => $this->section->id, 'status' => 'active', 'enrollment_date' => '2026-09-01',
        ]);

        return $student;
    }

    private function take(GceCandidate $candidate, float $amount, string $date = '2026-11-20'): GcePayment
    {
        return $this->money()->take($candidate, [
            'amount' => $amount, 'payment_date' => $date, 'payment_method' => 'Cash', 'payment_account_id' => $this->cash->id,
        ], $this->admin);
    }

    private function balanceOf(string $code): float
    {
        return (float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->where('l.account_id', $this->a[$code]->id)
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) as n')->value('n');
    }

    private function clerkWith(array $rights): User
    {
        $role = Role::create(['name' => 'gce_clerk_'.count($rights), 'display_name' => 'GCE clerk']);
        foreach ($rights as $right) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $right], ['display_name' => $right, 'group_name' => 'Test'])->id);
        }
        $user = User::create([
            'first_name' => 'Cleo', 'last_name' => 'Clerk', 'email' => 'clerk'.count($rights).'@example.test',
            'password' => 'password', 'role' => User::primaryRoleFor([$role->name]), 'is_active' => true,
        ]);
        $user->branches()->attach($this->branch->id, ['is_default' => true]);
        $user->roles()->attach($role->id);

        return $user;
    }

    // ── The switch ─────────────────────────────────────────────────

    public function test_with_the_switch_off_no_outside_candidate_can_be_entered(): void
    {
        $this->assertFalse(GceCentre::enabled());

        $this->get(route('admin.gce.external.create'))->assertNotFound();
        $this->post(route('admin.gce.external.store'), [])->assertNotFound();
        $this->get(route('admin.gce.external.index'))->assertNotFound();

        $this->expectExceptionMessage('not set up as an approved GCE centre');
        $this->registration()->register($this->series, $this->outsider(), $this->sound());
    }

    public function test_turning_it_on_needs_the_centre_number_and_is_audited(): void
    {
        $this->put(route('admin.gce.settings.update'), ['centre' => 1, 'centre_number' => ''])->assertSessionHasErrors('centre_number');
        $this->assertFalse(GceCentre::enabled());

        $this->put(route('admin.gce.settings.update'), ['centre' => 1, 'centre_number' => '12345',
            'board_account_id' => $this->a['4718']->id, 'service_account_id' => $this->a['7068']->id])->assertSessionHas('success');
        $this->assertTrue(GceCentre::enabled());
        $this->assertSame('12345', GceCentre::number());
        $this->assertDatabaseHas('audit_logs', ['model_type' => \App\Models\Setting::class]);

        $this->get(route('admin.gce.external.create'))->assertOk();
    }

    public function test_the_accounts_must_be_of_the_right_class(): void
    {
        $this->put(route('admin.gce.settings.update'), ['centre' => 0,
            'board_account_id' => $this->a['7068']->id, 'service_account_id' => $this->a['4718']->id])
            ->assertSessionHasErrors(['board_account_id', 'service_account_id']);
    }

    public function test_turning_it_off_keeps_records_readable_and_waits_for_unfinished_entries(): void
    {
        $this->centreOn();
        $person = $this->outsider();
        $candidate = $this->registration()->register($this->series, $person, $this->sound());

        // An outside entry still in draft in an open series: not yet.
        $this->put(route('admin.gce.settings.update'), ['centre' => 0])->assertSessionHas('error');
        $this->assertTrue(GceCentre::enabled());

        $this->registration()->setStatus($candidate, 'withdrawn', 'Moved abroad');
        $this->put(route('admin.gce.settings.update'), ['centre' => 0])->assertSessionHas('success');
        $this->assertFalse(GceCentre::enabled());

        // Their records stay readable; nothing new can be added.
        $this->get(route('admin.gce.external.index'))->assertOk()->assertSee('Nkem Paul');
        $this->get(route('admin.gce.external.show', $person))->assertOk();
        $this->get(route('admin.gce.candidates.edit', $candidate))->assertOk();
        $this->get(route('admin.gce.external.create'))->assertNotFound();
        $this->get(route('admin.gce.external.edit', $person))->assertNotFound();
    }

    // ── Outside candidates ─────────────────────────────────────────

    public function test_an_outside_candidate_appears_in_no_list_of_pupils(): void
    {
        $this->centreOn();
        $pupils = Student::count();
        $enrolments = StudentEnrollment::count();

        $this->post(route('admin.gce.external.store'), [
            'last_name' => 'Zebulon', 'first_name' => 'Quill', 'gender' => 'male', 'date_of_birth' => '2003-02-02',
            'id_card_number' => '999888777', 'documents' => ['birth_certificate'],
        ])->assertRedirect();
        $person = GceExternalCandidate::where('last_name', 'Zebulon')->firstOrFail();
        $this->registration()->register($this->series, $person, $this->sound());
        $this->flushSession();   // the "added" message names them

        $this->assertSame($pupils, Student::count());
        $this->assertSame($enrolments, StudentEnrollment::count());
        $this->assertTrue($this->registration()->eligible($this->series->fresh())->every(fn ($e) => $e->student?->last_name !== 'Zebulon'));
        $this->get(route('admin.students.index'))->assertOk()->assertDontSee('Zebulon');
        $this->get(route('admin.students.index', ['search' => 'Zebulon']))->assertOk()->assertDontSee('Quill');
        $this->assertSame(0, DB::table('students')->where('last_name', 'Zebulon')->count());
        $this->assertSame(0, DB::table('guardians')->count(), 'an outside candidate made no parent record');

        // They are in the GCE list, marked as outside.
        $this->get(route('admin.gce.candidates.index', $this->series))->assertOk()->assertSee('Zebulon Quill')->assertSee('Outside candidate');
    }

    public function test_the_same_person_is_offered_rather_than_made_twice(): void
    {
        $this->centreOn();
        $this->outsider('Paul', '111222333');

        // Same ID card.
        $this->post(route('admin.gce.external.store'), [
            'last_name' => 'Other', 'first_name' => 'Name', 'gender' => 'male', 'date_of_birth' => '2001-01-01', 'id_card_number' => '111222333',
        ])->assertSessionHas('same_person');
        // Same names and date of birth, no card.
        $this->post(route('admin.gce.external.store'), [
            'last_name' => 'NKEM', 'first_name' => 'paul', 'gender' => 'male', 'date_of_birth' => '2004-05-01',
        ])->assertSessionHas('same_person');
        $this->assertSame(1, GceExternalCandidate::count());

        // A different person with the same names can still be added, on purpose.
        $this->post(route('admin.gce.external.store'), [
            'last_name' => 'Nkem', 'first_name' => 'Paul', 'gender' => 'male', 'date_of_birth' => '2004-05-01', 'confirm_new' => 1,
        ])->assertRedirect();
        $this->assertSame(2, GceExternalCandidate::count());
    }

    public function test_a_person_with_entries_cannot_be_removed(): void
    {
        $this->centreOn();
        $person = $this->outsider();
        $this->registration()->register($this->series, $person, $this->sound());

        $this->delete(route('admin.gce.external.destroy', $person))->assertSessionHas('error');
        $this->assertModelExists($person);
    }

    public function test_the_database_holds_exactly_one_person_per_entry(): void
    {
        $person = $this->outsider();
        $pupil = $this->pupil();
        $row = ['branch_id' => $this->branch->id, 'gce_registration_session_id' => $this->series->id, 'status' => 'draft',
            'fee_amount' => 0, 'amount_paid' => 0, 'created_at' => now(), 'updated_at' => now()];

        foreach ([['student_id' => null, 'gce_external_candidate_id' => null], ['student_id' => $pupil->id, 'gce_external_candidate_id' => $person->id]] as $i => $who) {
            try {
                DB::table('gce_candidates')->insert($row + $who + ['candidate_number' => 'X'.$i]);
                $this->fail('The database took an entry for '.($i ? 'two people' : 'nobody'));
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }

        // Nor may the person under an entry be deleted.
        $entry = DB::table('gce_candidates')->insertGetId($row + ['student_id' => null, 'gce_external_candidate_id' => $person->id, 'candidate_number' => 'OK']);
        $this->expectException(QueryException::class);
        DB::table('gce_external_candidates')->where('id', $person->id)->delete();
        $this->assertNotNull($entry);
    }

    public function test_one_person_sits_a_series_once(): void
    {
        $this->centreOn();
        $person = $this->outsider();
        $this->registration()->register($this->series, $person, $this->sound());

        $this->expectExceptionMessage('already entered');
        $this->registration()->register($this->series, $person, $this->sound());
    }

    // ── The Board's rules ──────────────────────────────────────────

    public function test_compulsory_subjects_are_required_unless_a_pass_is_shown(): void
    {
        $this->centreOn();
        $person = $this->outsider();
        $noFrench = $this->ids('English Language', 'Mathematics', 'Biology', 'Physics', 'Geography', 'History');

        try {
            $this->registration()->register($this->series, $person, $noFrench);
            $this->fail('French was compulsory');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('French', $e->getMessage());
        }

        GcePriorResult::create(['gce_external_candidate_id' => $person->id, 'exam_year' => 2024, 'level' => 'o_level', 'subject' => 'French', 'grade' => 'C']);
        $this->assertNotNull($this->registration()->register($this->series, $person, $noFrench));
    }

    public function test_the_eleventh_subject_only_with_religious_studies(): void
    {
        $this->centreOn();
        $eleven = $this->ids('English Language', 'French', 'Mathematics', 'Biology', 'Chemistry', 'Physics',
            'Geography', 'History', 'Economics', 'Literature in English', 'Computer Science');

        try {
            $this->registration()->register($this->series, $this->outsider('A', '1'), $eleven);
            $this->fail('Eleven subjects without Religious Studies');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No more than 10', $e->getMessage());
        }

        $withRs = $this->ids('English Language', 'French', 'Mathematics', 'Biology', 'Chemistry', 'Physics',
            'Geography', 'History', 'Economics', 'Literature in English', 'Religious Studies');
        $this->assertCount(11, $this->registration()->register($this->series, $this->outsider('B', '2'), $withRs)->subjects);
    }

    public function test_four_passes_allow_single_subjects(): void
    {
        $this->centreOn();
        $person = $this->outsider();

        try {
            $this->registration()->register($this->series, $person, $this->ids('Biology'));
            $this->fail('One subject without passes');
        } catch (RuntimeException) {
        }

        foreach (['English Language', 'French', 'Mathematics', 'History'] as $subject) {
            GcePriorResult::create(['gce_external_candidate_id' => $person->id, 'exam_year' => 2025, 'level' => 'o_level', 'subject' => $subject, 'grade' => 'B']);
        }
        $this->assertCount(1, $this->registration()->register($this->series, $person, $this->ids('Biology'))->subjects);
    }

    public function test_a_level_needs_o_level_passes_or_an_accepted_equivalent(): void
    {
        $this->centreOn();
        $aLevel = GceRegistrationSession::create([
            'branch_id' => $this->branch->id, 'academic_session_id' => $this->year->id,
            'name' => 'June 2027 A-Level', 'level' => 'a_level', 'exam_year' => 2027, 'status' => 'open',
        ] + GceRegistrationSession::BOARD_DEFAULTS['a_level']);
        $maths = GceSubject::create(['branch_id' => $this->branch->id, 'code' => '0770', 'name' => 'Pure Mathematics', 'level' => 'a_level', 'is_active' => true]);
        $physics = GceSubject::create(['branch_id' => $this->branch->id, 'code' => '0780', 'name' => 'Physics', 'level' => 'a_level', 'is_active' => true, 'has_practical' => true]);

        try {
            $this->registration()->register($aLevel, $this->outsider('A', '1'), [$maths->id, $physics->id]);
            $this->fail('A Level without O Level passes');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('4 O Level passes', $e->getMessage());
        }

        $candidate = $this->registration()->register($aLevel, $this->outsider('B', '2'), [$maths->id, $physics->id],
            null, ['o_level_equivalent' => 'Baccalauréat, seen by the principal']);
        $this->assertSame('Baccalauréat, seen by the principal', $candidate->o_level_equivalent);
        // The practical is priced on the physics line.
        $this->assertSame(5000.0, (float) $candidate->feeLines->firstWhere('kind', 'practical')->amount);
    }

    public function test_an_override_needs_the_right_and_a_reason_and_is_kept(): void
    {
        $this->centreOn();
        $tooFew = $this->ids('English Language', 'French', 'Mathematics');

        // Without a reason, even the super admin is refused.
        try {
            $this->registration()->register($this->series, $this->outsider('A', '1'), $tooFew);
            $this->fail('Refused without a reason');
        } catch (RuntimeException) {
        }

        // A clerk who enters candidates but holds no override right: refused, reason or not.
        $clerk = $this->clerkWith(['gce-registration.create', 'gce-registration.view']);
        $this->actingAs($clerk);
        try {
            $this->registration()->register($this->series, $this->outsider('B', '2'), $tooFew, null, ['override_reason' => 'Please']);
            $this->fail('Refused without the right');
        } catch (RuntimeException) {
        }

        $this->actingAs($this->admin);
        $candidate = $this->registration()->register($this->series, $this->outsider('C', '3'), $tooFew, null, ['override_reason' => 'Board letter 12/2026']);
        $this->assertSame('Board letter 12/2026', $candidate->override_reason);
        $this->assertSame($this->admin->id, $candidate->override_by);
    }

    public function test_the_closing_date_is_held_by_the_server(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider('A', '1'), $this->sound());

        Carbon::setTestNow('2027-01-02 09:00:00');
        $this->assertFalse($this->series->fresh()->isOpen());

        try {
            $this->registration()->register($this->series->fresh(), $this->outsider('B', '2'), $this->sound());
            $this->fail('Entered after the closing date');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('closing date', $e->getMessage());
        }
        $this->expectExceptionMessage('closing date');
        $this->registration()->updateSubjects($candidate, $this->sound());
    }

    // ── Fees ───────────────────────────────────────────────────────

    public function test_the_fee_is_made_of_lines_kept_as_they_were_on_the_day(): void
    {
        $this->centreOn();
        $subjects = $this->ids('English Language', 'French', 'Mathematics', 'Biology', 'Chemistry', 'Physics');
        $candidate = $this->registration()->register($this->series, $this->outsider(), $subjects);

        // 8 000 + 6 × 1 000 + 2 practicals × 5 000 + G3 1 000 = 25 000 for the Board; 5 000 service charge.
        $this->assertSame(25000.0, $candidate->boardDue());
        $this->assertSame(5000.0, $candidate->serviceDue());
        $this->assertSame(30000.0, (float) $candidate->fee_amount);

        // The series' prices go up; the entry keeps its own, even when its subjects change.
        $this->series->update(['fee_per_subject' => 3000, 'practical_fee' => 9000, 'service_charge_external' => 8000]);
        $candidate = $this->registration()->updateSubjects($candidate, [...$subjects, $this->s['Geography']->id]);
        $this->assertSame(31000.0, (float) $candidate->fee_amount);

        // A pupil pays the pupils' service charge.
        $pupil = $this->registration()->register($this->series->fresh(), $this->pupil(), $this->sound());
        $this->assertSame(2000.0, $pupil->serviceDue());
    }

    // ── Money ──────────────────────────────────────────────────────

    public function test_a_payment_pays_the_board_first_and_posts_the_split(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());
        // Board 8 000 + 6 000 + 5 000 (Biology practical) + 1 000 = 20 000; service 5 000.
        $this->assertSame(20000.0, $candidate->boardDue());

        $first = $this->take($candidate, 15000);
        $this->assertSame(15000.0, (float) $first->board_part);
        $this->assertSame(0.0, (float) $first->service_part);

        $second = $this->take($candidate->fresh(), 10000);
        $this->assertSame(5000.0, (float) $second->board_part);
        $this->assertSame(5000.0, (float) $second->service_part);

        $this->assertSame(25000.0, $this->balanceOf('571'));
        $this->assertSame(-20000.0, $this->balanceOf('4718'), 'the Board\'s money is held, not income');
        $this->assertSame(-5000.0, $this->balanceOf('7068'));
        $this->assertSame(25000.0, (float) $this->cash->fresh()->current_balance);
        $this->assertTrue($candidate->fresh()->isPaid());
        $this->assertNotSame($first->receipt_number, $second->receipt_number);

        // Paying more than is owed is refused.
        $this->expectExceptionMessage('already fully paid');
        $this->take($candidate->fresh(), 1);
    }

    public function test_the_second_of_two_payments_counts_the_first(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());

        // Both clerks opened the entry when 25 000 was owed.
        $stale = $candidate->fresh();
        $this->take($candidate, 20000);

        $this->expectExceptionMessage('Only 5');
        $this->take($stale, 20000);
    }

    public function test_money_is_refused_without_the_accounts_a_fiscal_year_or_an_open_month(): void
    {
        GceCentre::put(['centre' => true, 'centre_number' => '12345', 'board_account_id' => null, 'service_account_id' => null]);
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());

        try {
            $this->take($candidate, 1000);
            $this->fail('No account for the Board\'s money');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('held on', $e->getMessage());
        }

        $this->centreOn();
        AccountingPeriod::whereDate('start_date', '2026-10-01')->update(['is_closed' => true]);
        try {
            $this->take($candidate, 1000, '2026-10-15');
            $this->fail('A closed month');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('closed', $e->getMessage());
        }

        Carbon::setTestNow('2027-01-01 09:00:00');
        $this->series->update(['closes_on' => null]);
        try {
            $this->take($candidate, 1000, '2027-01-01');
            $this->fail('No fiscal year');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No fiscal year', $e->getMessage());
        }

        $this->assertSame(0, GcePayment::count());
        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame(0.0, (float) $this->cash->fresh()->current_balance);
    }

    public function test_a_reversal_needs_a_reason_posts_its_own_entry_and_happens_once(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());
        $payment = $this->take($candidate, 10000);

        try {
            $this->money()->reverse($payment, '', $this->admin);
            $this->fail('No reason');
        } catch (RuntimeException) {
        }

        $this->money()->reverse($payment, 'Typed on the wrong candidate', $this->admin);
        $this->assertSame(0.0, $this->balanceOf('571'));
        $this->assertSame(0.0, $this->balanceOf('4718'));
        $this->assertSame(0.0, (float) $this->cash->fresh()->current_balance);
        $this->assertSame(0.0, (float) $candidate->fresh()->amount_paid);
        $this->assertSame(2, DB::table('journal_entries')->count(), 'the payment and its reversal; nothing deleted');
        $this->assertSame(10000.0, (float) $payment->fresh()->amount, 'the payment itself is never changed');

        $this->expectExceptionMessage('already been reversed');
        $this->money()->reverse($payment->fresh(), 'Again', $this->admin);
    }

    public function test_the_boards_money_is_paid_over_and_never_held_below_zero(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());
        $payment = $this->take($candidate, 25000);
        $this->assertSame(20000.0, $this->money()->held($this->series));

        $over = $this->money()->payBoard($this->series, [
            'amount' => 20000, 'payee' => 'GCE Board', 'payment_date' => '2026-11-20',
            'payment_method' => 'Cash', 'payment_account_id' => $this->cash->id,
        ], $this->admin);
        $this->assertSame('GCE Board', $over->payee);
        $this->assertSame(0.0, $this->money()->held($this->series));
        $this->assertSame(0.0, $this->balanceOf('4718'));
        $this->assertSame(5000.0, $this->balanceOf('571'));

        // Nothing more to pay over.
        try {
            $this->money()->payBoard($this->series, ['amount' => 1, 'payee' => 'GCE Board', 'payment_date' => '2026-11-20',
                'payment_method' => 'Cash', 'payment_account_id' => $this->cash->id], $this->admin);
            $this->fail('Paid over more than was held');
        } catch (RuntimeException) {
        }

        // The payment can no longer simply be reversed: its Board part has gone to the Board.
        try {
            $this->money()->reverse($payment, 'Mistake', $this->admin);
            $this->fail('Reversed money the Board already has');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('already been paid', $e->getMessage());
        }

        // Withdrawn: only the service charge can come back while the Board holds the rest.
        $this->registration()->setStatus($candidate, 'withdrawn', 'Changed school');
        try {
            $this->money()->refund($candidate->fresh(), ['board_part' => 20000, 'service_part' => 0, 'reason' => 'Withdrawn',
                'payment_date' => '2026-11-20', 'payment_method' => 'Cash', 'payment_account_id' => $this->cash->id], $this->admin);
            $this->fail('Gave back money the Board holds');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Recover it from the Board', $e->getMessage());
        }
        $refund = $this->money()->refund($candidate->fresh(), ['board_part' => 0, 'service_part' => 5000, 'reason' => 'Withdrawn',
            'payment_date' => '2026-11-20', 'payment_method' => 'Cash', 'payment_account_id' => $this->cash->id], $this->admin);
        $this->assertSame('refund', $refund->kind);
        $this->assertSame(0.0, $this->balanceOf('7068'));
        $this->assertSame(0.0, $this->balanceOf('571'));
        $this->assertSame(0.0, $this->money()->held($this->series));
    }

    public function test_a_school_that_is_not_a_centre_pays_the_centre_it_enters_through(): void
    {
        $this->accountsOnly();
        $this->series->update(['centre_name' => 'GBHS Bamenda', 'centre_number' => '54321']);
        $candidate = $this->registration()->register($this->series, $this->pupil(), $this->sound());
        $this->take($candidate, 10000);

        $this->assertSame('GBHS Bamenda (54321)', $this->money()->payeeFor($this->series->fresh()));
    }

    public function test_gce_money_is_in_the_daybook_and_the_books_agree(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());
        $payment = $this->take($candidate, 25000);

        $rows = app(DaybookService::class)->rows('2026-11-01', '2026-11-30');
        $line = $rows->firstWhere('ref', $payment->receipt_number);
        $this->assertNotNull($line);
        $this->assertSame(25000.0, $line['amount']);

        $problems = collect(app(\App\Services\Accounting\LedgerHealth::class)->checks())
            ->filter(fn ($c) => ($c['rows'] ?? collect())->isNotEmpty() && in_array($c['key'], ['book_vs_ledger', 'unbalanced', 'no_fiscal_year'], true));
        $this->assertTrue($problems->isEmpty(), 'ledger health: '.$problems->pluck('key')->implode(', '));
    }

    public function test_money_screens_are_reviewed_before_posting(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());
        $fields = ['amount' => 5000, 'payment_date' => '2026-11-20', 'payment_method' => 'Cash', 'payment_account_id' => $this->cash->id];

        $this->post(route('admin.gce.payments.store', $candidate), $fields)->assertSessionHasErrors('reviewed');
        $this->assertSame(0, GcePayment::count());

        $this->post(route('admin.gce.payments.store', $candidate), $fields + ['reviewed' => 1])->assertSessionHas('success');
        $payment = GcePayment::firstOrFail();
        $this->get(route('admin.gce.payments.receipt', $payment))->assertOk()->assertSee($payment->receipt_number);
        $this->get(route('admin.gce.candidates.edit', $candidate))->assertOk()->assertSee($payment->receipt_number);
        $this->get(route('admin.gce.board.index', $this->series))->assertOk();
        $this->get(route('admin.gce.follow-up'))->assertOk()->assertSee($this->series->name);
    }

    public function test_amounts_typed_before_are_carried_over_and_never_posted(): void
    {
        $pupil = $this->pupil();
        $id = DB::table('gce_candidates')->insertGetId([
            'branch_id' => $this->branch->id, 'gce_registration_session_id' => $this->series->id, 'student_id' => $pupil->id,
            'candidate_number' => '12345-0099', 'fee_amount' => 14000, 'amount_paid' => 9000, 'status' => 'draft',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2027_01_01_200000_gce_centre_and_external_candidates.php');
        (new \ReflectionMethod($migration, 'carryOver'))->invoke($migration);

        $payment = GcePayment::where('gce_candidate_id', $id)->firstOrFail();
        $this->assertTrue($payment->carried_over);
        $this->assertSame(9000.0, (float) $payment->amount);
        $this->assertNull($payment->journal_entry_id);
        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame(14000.0, (float) DB::table('gce_candidate_fee_lines')->where('gce_candidate_id', $id)->where('kind', 'registered')->value('amount'));

        // Reversing it touches no books either.
        $this->accountsOnly();
        $this->money()->reverse($payment, 'Was never paid', $this->admin);
        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame(0.0, (float) GceCandidate::find($id)->amount_paid);
    }

    // ── Rights ─────────────────────────────────────────────────────

    public function test_todays_gce_rights_open_nothing_new(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());
        $person = $candidate->external;

        // Everything the module had before, and nothing more.
        $this->actingAs($this->clerkWith(['gce-registration.view', 'gce-registration.create', 'gce-registration.edit', 'gce-registration.delete', 'gce-registration.export']));

        $this->get(route('admin.gce.candidates.index', $this->series))->assertOk();
        $this->get(route('admin.gce.external.index'))->assertForbidden();
        $this->get(route('admin.gce.external.show', $person))->assertForbidden();
        $this->get(route('admin.gce.settings'))->assertForbidden();
        $this->post(route('admin.gce.payments.store', $candidate), ['amount' => 100, 'reviewed' => 1])->assertForbidden();
        $this->get(route('admin.gce.payments.carried-over'))->assertForbidden();
        $this->post(route('admin.gce.board.store', $this->series), ['reviewed' => 1])->assertForbidden();
        $this->assertSame(0, GcePayment::count());
    }

    public function test_the_new_rights_are_given_to_no_role(): void
    {
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        foreach (array_keys(\Database\Seeders\RolesAndPermissionsSeeder::GCE_CENTRE) as $right) {
            $this->assertSame(0, DB::table('role_permission')->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
                ->join('roles', 'roles.id', '=', 'role_permission.role_id')
                ->where('permissions.name', $right)->where('roles.name', '!=', 'super_admin')->count(), $right);
        }
    }

    // ── Review of 2027-01-01 ───────────────────────────────────────

    private function refundOf(GceCandidate $candidate, float $board, float $service): GcePayment
    {
        return $this->money()->refund($candidate->fresh(), ['board_part' => $board, 'service_part' => $service, 'reason' => 'Subject dropped',
            'payment_date' => '2026-11-20', 'payment_method' => 'Cash', 'payment_account_id' => $this->cash->id], $this->admin);
    }

    public function test_an_entry_still_sitting_gets_back_only_what_each_part_was_overpaid(): void
    {
        $this->centreOn();
        $seven = [...$this->sound(), $this->s['History']->id];
        $candidate = $this->registration()->register($this->series, $this->outsider(), $seven);
        $payment = $this->take($candidate, (float) $candidate->fee_amount);

        // History dropped: the Board is owed 1 000 less, the service charge is unchanged.
        $this->registration()->updateSubjects($candidate->fresh(), $this->sound());
        try {
            $this->refundOf($candidate, 0, 1000);
            $this->fail('Gave back service charge the entry still owes');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Give each back from its own part', $e->getMessage());
        }
        $this->refundOf($candidate, 1000, 0);
        $this->assertSame(-20000.0, $this->balanceOf('4718'));
        $this->assertSame(-5000.0, $this->balanceOf('7068'));

        // The payment cannot be reversed past the refund taken from it.
        try {
            $this->money()->reverse($payment->fresh(), 'Mistake', $this->admin);
            $this->fail('Reversed below nothing paid');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Reverse that refund first', $e->getMessage());
        }
    }

    public function test_board_money_no_longer_owed_moves_to_the_service_charge(): void
    {
        $this->centreOn();
        $seven = [...$this->sound(), $this->s['History']->id];
        $candidate = $this->registration()->register($this->series, $this->outsider(), $seven);
        $this->take($candidate, 21000); // all of it the Board's
        $this->registration()->updateSubjects($candidate->fresh(), $this->sound());

        $second = $this->take($candidate->fresh(), 4000);
        $this->assertSame(-1000.0, (float) $second->board_part);
        $this->assertSame(5000.0, (float) $second->service_part);
        $this->assertSame(-20000.0, $this->balanceOf('4718'));
        $this->assertSame(-5000.0, $this->balanceOf('7068'));
        $this->assertSame(25000.0, $this->balanceOf('571'));
        $this->assertTrue($candidate->fresh()->isPaid());
        $this->assertSame(20000.0, $this->money()->held($this->series));
        // The first payment leans on the second now: the message names it.
        try {
            $this->money()->reverse(GcePayment::where('receipt_number', '!=', $second->receipt_number)->firstOrFail(), 'Mistake', $this->admin);
            $this->fail('Reversed a payment a later one leans on');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($second->receipt_number, $e->getMessage());
        }
    }

    public function test_board_money_on_a_paid_up_entry_is_moved_by_hand(): void
    {
        $this->centreOn();
        $seven = [...$this->sound(), $this->s['History']->id];
        $candidate = $this->registration()->register($this->series, $this->outsider(), $seven);
        $this->take($candidate, 25000); // Board 21 000, service 4 000 of 5 000
        $this->registration()->updateSubjects($candidate->fresh(), $this->sound());
        $candidate = $candidate->fresh();

        // Paid up: no payment can carry the 1 000 across, and nothing was overpaid.
        $this->assertTrue($candidate->isPaid());
        $this->assertSame(1000.0, $this->money()->movable($candidate));
        $this->get(route('admin.gce.board.index', $this->series))->assertOk()->assertSee($candidate->candidate_number);

        $this->post(route('admin.gce.payments.move', $candidate), ['reason' => 'History dropped'])->assertSessionHasErrors('reviewed');
        $this->post(route('admin.gce.payments.move', $candidate), ['reason' => 'History dropped', 'reviewed' => 1])->assertSessionHas('success');
        $move = GcePayment::where('receipt_number', 'like', 'GCEM-%')->firstOrFail();
        $this->assertSame(-20000.0, $this->balanceOf('4718'));
        $this->assertSame(-5000.0, $this->balanceOf('7068'));
        $this->assertSame(25000.0, $this->balanceOf('571'));
        $this->assertSame(25000.0, (float) $this->cash->fresh()->current_balance, 'no cash moved');
        $this->assertSame(20000.0, $this->money()->held($this->series));
        $this->assertSame(0.0, $this->money()->movable($candidate->fresh()));
        $rows = collect(app(DaybookService::class)->rows('2026-11-01', '2026-11-30'));
        $this->assertTrue($rows->isNotEmpty());
        $this->assertFalse($rows->contains(fn ($r) => ($r['ref'] ?? null) === $move->receipt_number), 'not a cash-book line');

        try {
            $this->money()->moveToService($candidate->fresh(), 'Again', $this->admin);
            $this->fail('Moved twice');
        } catch (RuntimeException) {
        }

        // Reversible like any other.
        $this->money()->reverse($move, 'Moved by mistake', $this->admin);
        $this->assertSame(-21000.0, $this->balanceOf('4718'));
        $this->assertSame(-4000.0, $this->balanceOf('7068'));
        $this->assertSame(1000.0, $this->money()->movable($candidate->fresh()));
    }

    public function test_outside_entries_stay_closed_to_staff_without_the_outside_rights(): void
    {
        $this->centreOn();
        $outside = $this->registration()->register($this->series, $this->outsider(), $this->sound());
        $own = $this->registration()->register($this->series, $this->pupil(), $this->sound());
        $clerk = $this->clerkWith(['gce-registration.view', 'gce-registration.edit', 'gce-registration.export', 'gce-registration.delete']);
        $this->actingAs($clerk);

        $this->put(route('admin.gce.candidates.update', $outside), ['gce_subject_ids' => $this->sound()])->assertForbidden();
        $this->post(route('admin.gce.candidates.status', $outside), ['status' => 'submitted'])->assertForbidden();
        $this->delete(route('admin.gce.candidates.destroy', $outside))->assertForbidden();
        $this->get(route('admin.gce.candidates.slip', $outside))->assertForbidden();
        $this->get(route('admin.gce.candidates.slip', $own))->assertOk();
        $this->get(route('admin.gce.candidates.edit', $outside))->assertOk()->assertDontSee('Save Subjects')->assertDontSee('Remove Entry');

        $csv = $this->get(route('admin.gce.candidates.export', $this->series))->streamedContent();
        $this->assertStringNotContainsString('111222333', $csv);
        $this->assertStringNotContainsString('2004-05-01', $csv);
        $this->assertStringContainsString('Nkem', $csv);
    }

    public function test_with_the_switch_off_an_outside_entry_can_only_be_withdrawn(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());
        GceCentre::put(['centre' => false]);

        try {
            $this->registration()->updateSubjects($candidate->fresh(), [...$this->sound(), $this->s['History']->id]);
            $this->fail('Changed an outside entry with the switch off');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('can only be withdrawn', $e->getMessage());
        }
        try {
            $this->registration()->setStatus($candidate->fresh(), 'submitted');
            $this->fail('Sent an outside entry with the switch off');
        } catch (RuntimeException) {
        }
        $this->registration()->setStatus($candidate->fresh(), 'withdrawn', 'The centre closed');
        $this->assertSame('withdrawn', $candidate->fresh()->status);
    }

    public function test_an_id_card_typed_another_way_is_the_same_person(): void
    {
        $this->outsider('Paul', '111222333');
        $this->assertNotNull(GceExternalCandidate::sameAs('111 222-333', null, null, null));
        $this->assertNotNull(GceExternalCandidate::sameAs('111.222/333', null, null, null));
        $this->assertSame('AB12', GceExternalCandidate::cleanIdCard(' ab-1.2 '));
    }

    public function test_earlier_passes_count_by_board_code_and_an_equivalent_needs_the_override(): void
    {
        $this->centreOn();
        $aLevel = GceRegistrationSession::create([
            'branch_id' => $this->branch->id, 'academic_session_id' => $this->year->id,
            'name' => 'June 2027 A-Level', 'level' => 'a_level', 'exam_year' => 2027, 'status' => 'open',
        ] + GceRegistrationSession::BOARD_DEFAULTS['a_level']);
        $aLevel->forms()->sync([$this->formFive->id]);
        $maths = GceSubject::create(['branch_id' => $this->branch->id, 'code' => '0770', 'name' => 'Pure Mathematics', 'level' => 'a_level', 'is_active' => true]);

        $clerk = $this->clerkWith(['gce-registration.create', 'gce-registration.edit']);
        $this->actingAs($clerk);

        // A clerk's equivalent is not taken: only a manager accepts one.
        try {
            $this->registration()->register($aLevel, $this->pupil('Ann', 'MAIN0001'), [$maths->id], null, ['o_level_equivalent' => 'A diploma']);
            $this->fail('A clerk accepted an equivalent');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('4 O Level passes', $e->getMessage());
        }

        // Passes recorded on the pupil's own page, some by the Board's code.
        $ben = $this->pupil('Ben', 'MAIN0002');
        foreach (['0530' => 'A', 'French' => 'B', '0570' => 'C', 'Biology' => 'A'] as $subject => $grade) {
            $this->post(route('admin.gce.prior-results.store', $ben), ['exam_year' => 2025, 'level' => 'o_level', 'subject' => $subject, 'grade' => $grade])
                ->assertSessionHas('success');
        }
        $this->get(route('admin.gce.prior-results.index', $ben))->assertOk()->assertSee('Biology');
        $candidate = $this->registration()->register($aLevel, $ben, [$maths->id]);
        $this->assertNull($candidate->override_reason);

        // A result is removed only from its own pupil.
        $result = GcePriorResult::where('student_id', $ben->id)->firstOrFail();
        $other = $this->pupil('Cy', 'MAIN0003');
        $this->delete(route('admin.gce.prior-results.destroy', [$other, $result]))->assertNotFound();
        $this->delete(route('admin.gce.prior-results.destroy', [$ben, $result]))->assertSessionHas('success');
    }

    public function test_reversing_a_confirmed_entrys_payment_warns_that_it_now_owes(): void
    {
        $this->centreOn();
        $candidate = $this->registration()->register($this->series, $this->outsider(), $this->sound());
        $payment = $this->take($candidate, (float) $candidate->fee_amount);
        $this->registration()->setStatus($candidate->fresh(), 'confirmed');

        $this->post(route('admin.gce.payments.reverse', $payment), ['reason' => 'Cheque bounced', 'reviewed' => 1])
            ->assertSessionHas('warning');
        $this->get(route('admin.gce.follow-up'))->assertOk()->assertSee('One confirmed entry still owes money');
    }

}
