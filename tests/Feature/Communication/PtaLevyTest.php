<?php

namespace Tests\Feature\Communication;

use App\Models\AcademicSession;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\Permission;
use App\Models\PtaLevy;
use App\Models\PtaLevyPayment;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Round 4 review, M14: a PTA levy could be asked for and never recorded as
 * paid, and parents saw "Outstanding" for ever.
 */
class PtaLevyTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $owner;
    private AcademicSession $session;
    /** @var array<int, Term> */
    private array $terms;
    private Form $one;
    private Form $two;
    private Student $bih;
    private Student $che;
    private PtaLevy $levy;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2025-10-06 09:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both']);
        $this->owner = $this->person('owner', 'super_admin');
        $this->actingAs($this->owner);

        $this->session = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'active', 'is_current' => true]);
        foreach ([1 => 'First Term', 2 => 'Second Term'] as $no => $name) {
            $this->terms[$no] = Term::create(['branch_id' => $this->branch->id, 'term_number' => $no, 'name' => $name, 'start_date' => $no === 1 ? '2025-09-01' : '2026-01-05', 'end_date' => $no === 1 ? '2025-12-15' : '2026-03-31', 'is_current' => $no === 1]);
        }
        $this->one = $this->form('Form 1', 1);
        $this->two = $this->form('Form 2', 2);
        $this->bih = $this->pupil('Bih', $this->one);
        $this->che = $this->pupil('Che', $this->two);

        $this->levy = PtaLevy::create(['academic_session_id' => $this->session->id, 'form_id' => null, 'amount' => 10000, 'due_date' => '2025-11-30']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $name, string $written, array $roles = []): User
    {
        $u = User::create(['first_name' => 'Pat', 'last_name' => ucfirst($name), 'email' => $name.'@example.test', 'password' => 'password', 'role' => $written, 'is_active' => true]);
        $u->roles()->sync($roles ?: Role::where('name', $written)->pluck('id')->all());
        $u->branches()->attach($this->branch->id, ['is_default' => true]);

        return $u->fresh();
    }

    private function form(string $name, int $order): Form
    {
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => $name, 'short_name' => 'F'.$order, 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => $order, 'is_active' => true]);
        ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => $name.'A', 'max_students' => 40, 'is_active' => true]);

        return $form;
    }

    private function pupil(string $name, Form $form): Student
    {
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS000'.(++$this->n), 'first_name' => $name, 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-01']);
        $this->enrol($student, $form, 1);

        return $student;
    }

    private function enrol(Student $student, Form $form, int $term): StudentEnrollment
    {
        StudentEnrollment::where('student_id', $student->id)->update(['status' => 'completed']);

        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->session->id, 'term_id' => $this->terms[$term]->id,
            'class_section_id' => $form->classSections()->value('id'), 'residence_type' => 'day', 'enrollment_date' => '2025-09-01', 'status' => 'active']);
    }

    private function pay(Student $student, float $amount, array $more = [])
    {
        return $this->post(route('admin.pta.levies.payments.store', [$this->levy, $student]), $more + [
            'amount' => $amount, 'payment_date' => '2025-10-06', 'payment_method' => 'Cash', 'into' => 'pta',
        ]);
    }

    /** A cash box and the kind of income, for money that goes into the school's accounts. */
    private function school(): array
    {
        $type = PaymentAccountType::firstOrCreate(['slug' => 'cash'], ['branch_id' => $this->branch->id, 'title' => 'Cash', 'status' => true]);
        $box = PaymentAccount::create(['branch_id' => $this->branch->id, 'account_type_id' => $type->id, 'title' => 'Cash box', 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        $kind = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'PTA', 'slug' => 'pta', 'status' => true]);

        return ['into' => 'school', 'payment_account_id' => $box->id, 'category_id' => $kind->id];
    }

    private function parentOf(Student $student): Guardian
    {
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Pat Parent', 'guardian_email' => 'parent@example.test', 'guardian_phone' => '677000000',
            'emergency_contact_name' => 'Kin', 'emergency_contact_phone' => '677000001', 'portal_access' => true, 'password' => 'password']);
        app(\App\Services\GuardianLinkService::class)->link($guardian, $student, relationship: 'guardian', primary: true, canAccessPortal: true);

        return $guardian->fresh();
    }

    public function test_a_payment_is_recorded_with_a_receipt_and_the_parent_sees_it(): void
    {
        $guardian = $this->parentOf($this->bih);

        $this->get(route('admin.pta.index'))->assertOk()->assertSee(route('admin.pta.levies.show', $this->levy), false);
        $this->get(route('admin.pta.levies.show', $this->levy))->assertOk()->assertSee('Bih Pupil')->assertSee('Che Pupil')
            ->assertSee(route('admin.pta.levies.payments.create', [$this->levy, $this->bih]), false);
        $this->get(route('admin.pta.levies.payments.create', [$this->levy, $this->bih]))->assertOk()->assertSee('Bih Pupil')->assertSee('value="10000"', false);

        $this->pay($this->bih, 4000, ['payment_method' => 'MTN Mobile Money', 'reference' => 'MP2510.0901'])->assertSessionHasNoErrors()->assertSessionHas('success')
            ->assertRedirect(route('admin.pta.levies.show', $this->levy));

        $payment = PtaLevyPayment::sole();
        $this->assertSame(['PTA-000001', 'verified', $this->owner->id, $guardian->id, null], [$payment->receipt_ref, $payment->status, $payment->verified_by, $payment->guardian_id, $payment->income_id]);
        $this->assertSame(0, Income::count(), 'the PTA keeps it: nothing enters the school\'s books');

        $this->get(route('admin.pta.levies.show', $this->levy))->assertSee(format_amount(4000))->assertSee(format_amount(6000))->assertSee('PTA-000001');
        $this->get(route('admin.pta.payments.receipt', $payment))->assertOk()->assertSee('PTA-000001')->assertSee('Bih Pupil')->assertSee('MP2510.0901')->assertSee(format_amount(6000));

        $this->pay($this->bih, 6000);
        $this->actingAs($guardian, 'guardians')->get(route('parent.pta.levies'))->assertOk()
            ->assertSee('Fully Paid')->assertDontSee('Outstanding')->assertSee('PTA-000001')->assertSee('PTA-000002');
    }

    public function test_no_more_than_what_is_left_and_only_from_a_pupil_who_is_asked(): void
    {
        $this->pay($this->bih, 7000);
        $this->pay($this->bih, 3001)->assertSessionHasErrors('amount');
        $this->pay($this->bih, 0)->assertSessionHasErrors('amount');
        $this->pay($this->bih, 1000, ['payment_date' => '2025-10-07'])->assertSessionHasErrors('payment_date');
        $this->pay($this->bih, 1000, ['payment_method' => 'Prayer'])->assertSessionHasErrors('payment_method');
        $this->pay($this->bih, 1000, ['into' => ''])->assertSessionHasErrors('into');
        $this->assertSame(1, PtaLevyPayment::count());

        // Form 2 has a levy of its own, so the one for every class is not Che's.
        $own = PtaLevy::create(['academic_session_id' => $this->session->id, 'form_id' => $this->two->id, 'amount' => 15000]);
        $this->pay($this->che, 1000)->assertSessionHas('error');
        $this->get(route('admin.pta.levies.payments.create', [$this->levy, $this->che]))->assertRedirect(route('admin.pta.levies.show', $this->levy));
        $this->assertSame(1, PtaLevyPayment::count());

        $this->get(route('admin.pta.levies.show', $this->levy))->assertSee('Che Pupil is not asked for this levy');
        $this->get(route('admin.pta.levies.show', $this->levy))->assertSee('Bih Pupil')->assertDontSee('Che Pupil');
        $this->get(route('admin.pta.levies.show', $own))->assertSee('Che Pupil')->assertDontSee('Bih Pupil');
    }

    public function test_the_list_has_each_pupil_once_with_what_is_paid_and_left(): void
    {
        $dora = $this->pupil('Dora', $this->one);
        $this->enrol($this->bih, $this->one, 2);   // moved to the second term: two rows, one pupil
        $gone = $this->pupil('Gone', $this->one);
        $gone->update(['status' => 'withdrawn']);

        $this->pay($this->bih, 10000);
        $this->pay($dora, 2500);
        $this->assertEqualsCanonicalizing([$this->bih->id, $this->che->id, $dora->id], $this->levy->pupils()->pluck('student_id')->all());

        $page = $this->get(route('admin.pta.levies.show', $this->levy))->assertOk()->assertDontSee('Gone Pupil');
        $this->assertEquals(['pupils' => 3, 'asked' => 30000.0, 'received' => 12500.0, 'left' => 17500.0, 'settled' => 1], $page->viewData('totals'));

        $this->get(route('admin.pta.levies.show', [$this->levy, 'state' => 'owing']))->assertSee('Dora Pupil')->assertSee('Che Pupil')
            ->assertDontSee(route('admin.pta.levies.payments.create', [$this->levy, $this->bih]), false);
        $this->assertSame([$this->bih->id], $this->get(route('admin.pta.levies.show', [$this->levy, 'state' => 'settled']))->viewData('pupils')->pluck('student_id')->all());
        $this->assertSame([$dora->id], $this->get(route('admin.pta.levies.show', [$this->levy, 'search' => 'dora']))->viewData('pupils')->pluck('student_id')->all());
        $this->assertSame([$this->che->id], $this->get(route('admin.pta.levies.show', [$this->levy, 'class_section_id' => $this->two->classSections()->value('id')]))->viewData('pupils')->pluck('student_id')->all());

        $csv = $this->get(route('admin.pta.levies.show', [$this->levy, 'export' => 'csv', 'state' => 'owing']));
        $this->assertStringContainsString('Dora', $csv->streamedContent() ?: $csv->getContent());
    }

    public function test_money_that_goes_into_the_schools_accounts_is_an_income_and_taking_it_back_takes_that_back(): void
    {
        $school = $this->school();
        $this->pay($this->bih, 4000, ['into' => 'school'])->assertSessionHasErrors(['payment_account_id', 'category_id']);
        $this->pay($this->bih, 4000, $school)->assertSessionHasNoErrors()->assertSessionHas('success');

        $payment = PtaLevyPayment::sole();
        $income = Income::sole();
        $this->assertSame([$income->id, 'PTA-000001'], [$payment->income_id, $income->invoice_id]);
        $this->assertStringContainsString('Bih Pupil', $income->title);
        $this->assertEquals([4000, 4000], [$income->amount, PaymentAccount::sole()->current_balance]);

        // One record of it, in one place: the income list does not take it away or change its sum.
        $this->delete(route('admin.account.income.destroy', $income))->assertSessionHas('error');
        $kept = ['category_id' => $income->category_id, 'title' => $income->title, 'date' => '2025-10-06', 'payment_method' => 'Cash', 'payment_account_id' => $income->payment_account_id];
        $this->put(route('admin.account.income.update', $income), $kept + ['amount' => 9000])->assertSessionHas('error');
        $this->put(route('admin.account.income.update', $income), $kept + ['amount' => 4000, 'note' => 'Counted twice'])->assertSessionHas('success');
        $this->assertEquals([4000, 'Counted twice'], [$income->fresh()->amount, $income->fresh()->note]);

        $this->delete(route('admin.pta.payments.destroy', $payment))->assertSessionHasErrors('reason');
        $this->assertSame(1, PtaLevyPayment::count());
        $this->delete(route('admin.pta.payments.destroy', $payment), ['reason' => 'Paid for another child'])->assertSessionHas('success');

        $this->assertSame([0, 0], [PtaLevyPayment::count(), Income::count()]);
        $this->assertEquals([0, 10000], [PaymentAccount::sole()->current_balance, $this->levy->leftFor($this->bih->id)]);

        // The receipt was given: it stays on the list, and its number is not used again.
        $this->get(route('admin.pta.levies.show', $this->levy))->assertSee('PTA-000001')->assertSee('Paid for another child');
        $this->get(route('admin.pta.payments.receipt', $payment->id))->assertOk()->assertSee('no longer counts');
        $this->pay($this->bih, 4000);
        $this->assertSame('PTA-000002', PtaLevyPayment::sole()->receipt_ref);
    }

    public function test_a_closed_month_keeps_the_schools_part_and_not_the_ptas(): void
    {
        $school = $this->school();
        Carbon::setTestNow('2025-09-20 09:00:00');
        $this->pay($this->bih, 1000, ['payment_date' => '2025-09-20'] + $school)->assertSessionHas('success');
        Carbon::setTestNow('2025-10-06 09:00:00');

        $year = FiscalYear::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-08-31', 'is_active' => true]);
        AccountingPeriod::create(['fiscal_year_id' => $year->id, 'period_number' => 1, 'name' => 'September 2025', 'start_date' => '2025-09-01', 'end_date' => '2025-09-30', 'is_closed' => true]);

        $this->pay($this->bih, 1000, ['payment_date' => '2025-09-25'] + $school);
        $this->assertSame([1, 1], [PtaLevyPayment::count(), Income::count()], 'nothing is added to the closed month');
        $this->delete(route('admin.pta.payments.destroy', PtaLevyPayment::sole()), ['reason' => 'Mistake']);
        $this->assertSame([1, 1], [PtaLevyPayment::count(), Income::count()], 'nor taken out of it');

        $this->pay($this->bih, 1000, ['payment_date' => '2025-09-25'])->assertSessionHas('success');
        $this->assertSame([2, 1], [PtaLevyPayment::count(), Income::count()]);
    }

    public function test_a_levy_with_money_is_kept_and_a_class_is_asked_once_a_year(): void
    {
        $this->pay($this->bih, 6000);
        $this->delete(route('admin.pta.levies.destroy', $this->levy))->assertSessionHas('error');
        $this->assertTrue($this->levy->fresh()->exists());

        $new = ['academic_session_id' => $this->session->id, 'form_id' => '', 'amount' => 5000];
        $this->post(route('admin.pta.levies.store'), $new)->assertSessionHasErrors('form_id');
        $this->post(route('admin.pta.levies.store'), ['amount' => 0, 'form_id' => $this->two->id] + $new)->assertSessionHasErrors('amount');
        $this->post(route('admin.pta.levies.store'), ['form_id' => $this->two->id] + $new)->assertSessionHasNoErrors();
        $this->assertSame(2, PtaLevy::count());
        $this->post(route('admin.pta.levies.store'), ['form_id' => $this->two->id] + $new)->assertSessionHasErrors('form_id');

        // A wrong amount is put right on the levy, never under what someone already paid.
        $this->put(route('admin.pta.levies.update', $this->levy), ['amount' => 5000])->assertSessionHasErrors('amount');
        $this->put(route('admin.pta.levies.update', $this->levy), ['amount' => 8000, 'due_date' => '2025-12-01', 'description' => 'Fence'])->assertSessionHasNoErrors();
        $this->assertEquals([8000, 'Fence', 2000], [$this->levy->fresh()->amount, $this->levy->fresh()->description, $this->levy->fresh()->leftFor($this->bih->id)]);

        $this->delete(route('admin.pta.payments.destroy', PtaLevyPayment::sole()), ['reason' => 'Mistake']);
        $this->delete(route('admin.pta.levies.destroy', $this->levy))->assertSessionHas('success');
        $this->assertSame(1, PtaLevy::count());
    }

    public function test_a_levy_that_is_also_in_the_class_fees_is_pointed_out(): void
    {
        $this->get(route('admin.pta.index'))->assertOk()->assertDontSee('already in the class fees');
        $fee = \App\Models\FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'PTA Levy', 'code' => 'PTA', 'is_mandatory' => true, 'is_active' => true]);
        \App\Models\FeeStructure::create(['branch_id' => $this->branch->id, 'fee_category_id' => $fee->id, 'academic_session_id' => $this->session->id, 'form_id' => $this->one->id, 'amount' => 10000]);
        $this->get(route('admin.pta.index'))->assertSee('already in the class fees');
    }

    public function test_who_may_record_and_who_may_put_it_in_the_schools_accounts(): void
    {
        $school = $this->school();
        $role = fn (string $name, array $rights) => tap(Role::create(['name' => $name, 'display_name' => $name]), fn ($r) => $r->permissions()->sync(Permission::whereIn('name', $rights)->pluck('id')));

        $this->actingAs($this->person('reader', 'staff', [$role('reader', ['pta.view'])->id]));
        $this->get(route('admin.pta.levies.show', $this->levy))->assertOk()->assertDontSee(route('admin.pta.levies.payments.create', [$this->levy, $this->bih]), false);
        $this->pay($this->bih, 1000)->assertForbidden();

        $this->actingAs($this->person('treasurer', 'staff', [$role('treasurer', ['pta.view', 'pta.create'])->id]));
        $this->get(route('admin.pta.levies.payments.create', [$this->levy, $this->bih]))->assertOk()->assertDontSee('value="school"', false);
        $this->pay($this->bih, 1000, $school)->assertSessionHasErrors('into');
        $this->pay($this->bih, 1000)->assertSessionHas('success');
        $this->delete(route('admin.pta.payments.destroy', PtaLevyPayment::sole()), ['reason' => 'Mistake'])->assertForbidden();

        // Someone who may take back PTA money, and not an income, does not undo the school's.
        $this->actingAs($this->owner);
        $this->pay($this->che, 1000, $school);
        $this->actingAs($this->person('chair', 'staff', [$role('chair', ['pta.view', 'pta.delete'])->id]));
        $this->delete(route('admin.pta.payments.destroy', PtaLevyPayment::whereNotNull('income_id')->sole()), ['reason' => 'Mistake'])->assertForbidden();
        $this->delete(route('admin.pta.payments.destroy', PtaLevyPayment::whereNull('income_id')->sole()), ['reason' => 'Mistake'])->assertSessionHas('success');
        $this->assertSame(1, PtaLevyPayment::count());
    }
}
