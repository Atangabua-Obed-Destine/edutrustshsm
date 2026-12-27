<?php

namespace Tests\Feature\Install;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\DefaultAccountMapping;
use App\Models\Designation;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\FeeStructure;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\IncomeCategory;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use App\Services\Accounting\BooksReady;
use App\Services\PaymentRecorder;
use App\Services\SchoolInstaller;
use App\Services\SchoolStandard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Round 4 review, M17 and section 5 (5, 7): a new school opened on nothing,
 * took fees, and none of it reached the books.
 */
class SchoolStandardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-10-05 09:00:00');
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The set-up page, filled in and sent. */
    private function install(array $more = []): User
    {
        $token = app(SchoolInstaller::class)->issueToken();
        $this->post(route('install.store', $token), $more + [
            'school_name' => 'Trial College', 'school_code' => 'TC', 'school_level_mode' => 'both', 'sections' => 'english',
            'start_with_standard' => '1', 'accounting_year' => 'calendar', 'first_name' => 'Ada', 'last_name' => 'Principal',
            'email' => 'ada@trial.test', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password',
        ])->assertSessionHasNoErrors();

        return User::sole();
    }

    private function person(string $role): User
    {
        $u = User::create(['first_name' => 'Pat', 'last_name' => ucfirst($role), 'email' => $role.'@trial.test', 'password' => 'password', 'role' => $role, 'is_active' => true]);
        $u->roles()->sync(Role::where('name', $role)->pluck('id'));
        $u->branches()->attach(Branch::value('id'), ['is_default' => true]);

        return $u->fresh();
    }

    private function pupil(string $residence = 'day'): StudentEnrollment
    {
        $form = Form::where('short_name', 'F1')->first();
        $class = ClassSection::firstOrCreate(['form_id' => $form->id, 'section' => 'A'], ['name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $student = Student::create(['student_id' => 'TC'.random_int(1000, 9999), 'first_name' => 'Bih', 'last_name' => 'Pupil', 'date_of_birth' => '2014-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-07']);

        return StudentEnrollment::create(['student_id' => $student->id, 'academic_session_id' => AcademicSession::current()->id, 'term_id' => Term::current()->id,
            'class_section_id' => $class->id, 'residence_type' => $residence, 'enrollment_date' => '2026-09-07', 'status' => 'active']);
    }

    public function test_a_new_school_can_work_and_its_first_fee_reaches_the_books(): void
    {
        $this->install();

        $year = AcademicSession::sole();
        $this->assertSame(['2026/2027', '2026-09-01', '2027-07-31', true], [$year->name, $year->start_date->toDateString(), $year->end_date->toDateString(), $year->is_current]);
        $this->assertSame(['First Term', 'Second Term', 'Third Term'], Term::orderBy('term_number')->pluck('name')->all());
        $this->assertSame(1, Term::current()->term_number);
        $this->assertSame(6, Sequence::count());
        $this->assertSame(['Intake 2026', '26'], [\App\Models\Batch::sole()->name, \App\Models\Batch::sole()->shortcode]);

        // Every class but the nursery has its two sequences in each term.
        foreach (Form::all() as $form) {
            $rows = DB::table('form_sequence')->where('form_id', $form->id)->join('terms', 'terms.id', '=', 'form_sequence.term_id')->pluck('term_number')->countBy();
            $this->assertEquals($form->level === 'nursery' ? [] : [1 => 2, 2 => 2, 3 => 2], $rows->all(), $form->name);
        }

        $books = FiscalYear::sole();
        $this->assertSame(['2026', '2026-01-01', '2026-12-31', true, 12], [$books->name, $books->start_date->toDateString(), $books->end_date->toDateString(), $books->is_active, $books->periods()->count()]);
        $this->assertTrue(IncomeCategory::exists() && ExpenseCategory::exists() && Designation::where('title', 'Bursar')->exists());
        $this->assertNotNull(PaymentAccount::sole()->chart_of_account_id);
        $this->assertSame([], BooksReady::missing());
        $this->assertSame([], app(SchoolStandard::class)->missing());

        foreach (['income' => IncomeCategory::class, 'expense' => ExpenseCategory::class, 'fee_payment' => FeeCategory::class] as $type => $model) {
            $this->assertEqualsCanonicalizing($model::pluck('id')->all(), DefaultAccountMapping::where('mapping_type', $type)->pluck('category_id')->all(), $type);
        }

        // Each kind of income on a line of its own, not all on 758.
        $credit = fn (string $kind) => \App\Models\ChartOfAccount::find(DefaultAccountMapping::where('mapping_type', 'income')
            ->where('category_id', IncomeCategory::where('title', $kind)->value('id'))->value('credit_account_id'))?->account_code;
        $this->assertSame('718', $credit('Donations and grants'));
        $this->assertSame('707', $credit('Canteen'));
        $this->assertSame('758', $credit('Other income'));
        $exam = FeeCategory::where('name', 'like', '%xam%')->first();
        if ($exam) {
            $this->assertSame('7063', \App\Models\ChartOfAccount::find(DefaultAccountMapping::where('mapping_type', 'fee_payment')->where('category_id', $exam->id)->value('credit_account_id'))?->account_code);
        }

        // The first fee, taken the ordinary way.
        $tuition = FeeCategory::where('code', 'TUI')->first();
        FeeStructure::create(['fee_category_id' => $tuition->id, 'academic_session_id' => $year->id, 'form_id' => Form::where('short_name', 'F1')->value('id'), 'amount' => 60000]);
        $bih = $this->pupil();
        $bih->syncFees();
        app(PaymentRecorder::class)->record(['student_enrollment_id' => $bih->id, 'amount' => 25000, 'payment_method' => 'cash', 'payment_date' => '2026-10-05',
            'payment_account_id' => PaymentAccount::value('id'), 'received_by' => User::value('id')]);

        $entry = JournalEntry::with('lines.account')->sole();
        $this->assertTrue($entry->is_posted);
        $this->assertSame($books->id, $entry->fiscal_year_id);
        $this->assertEquals([['571', 25000, 0], ['7061', 0, 25000]], $entry->lines->map(fn ($l) => [$l->account->account_code, (float) $l->debit, (float) $l->credit])->all());
        $this->assertEquals(25000, PaymentAccount::sole()->current_balance);
    }

    public function test_a_new_school_does_not_bill_boarding_to_a_day_pupil_nor_ask_form_1_for_a_stream(): void
    {
        $this->install();
        $boarding = FeeCategory::where('code', 'BRD')->first();
        FeeStructure::create(['fee_category_id' => $boarding->id, 'academic_session_id' => AcademicSession::sole()->id, 'form_id' => Form::where('short_name', 'F1')->value('id'), 'amount' => 150000]);

        $day = $this->pupil('day');
        $day->syncFees();
        $boarder = $this->pupil('boarding');
        $boarder->syncFees();
        $this->assertSame([0, 1], [$day->fees()->count(), $boarder->fees()->count()]);

        $this->assertSame(['F4', 'F5', 'LS', 'US'], Form::where('has_streams', true)->orderBy('display_order')->pluck('short_name')->all());
        $this->assertTrue(FeeCategory::where('code', 'TUI')->first()->is_tuition);
    }

    public function test_the_accounting_year_may_follow_the_school_year(): void
    {
        $this->install(['accounting_year' => 'school']);
        $books = FiscalYear::sole();
        $this->assertSame(['2026/2027', '2026-09-01', '2027-08-31'], [$books->name, $books->start_date->toDateString(), $books->end_date->toDateString()]);
    }

    public function test_a_school_that_wants_to_start_empty_does_and_is_told_what_that_means(): void
    {
        $admin = $this->install(['start_with_standard' => '0']);
        $this->assertSame([0, 0, 0, 0, 0], [AcademicSession::count(), Term::count(), Sequence::count(), FiscalYear::count(), DefaultAccountMapping::count()]);

        $this->actingAs($admin)->get(route('admin.collect-fees.index'))->assertOk()
            ->assertSee('does not reach the accounts yet')->assertSee('no fiscal year for today')->assertSee('Tuition Fee')->assertSee(route('admin.school-standard.index'), false);
        $this->actingAs($this->person('accountant'))->get(route('admin.collect-fees.index'))->assertOk()
            ->assertSee('does not reach the accounts yet')->assertSee(route('admin.account-mappings.index'), false)->assertDontSee(route('admin.school-standard.index'), false);

        $this->actingAs($admin)->get(route('admin.school-standard.index'))->assertOk()->assertSee('2026/2027')->assertSee('Office supplies');
        $this->post(route('admin.school-standard.store'), ['parts' => ['fiscal_year', 'mappings', 'cash_box']])->assertSessionHas('success');
        $this->assertSame([0, 1, 1], [AcademicSession::count(), FiscalYear::count(), PaymentAccount::count()]);
        $this->assertSame([], BooksReady::missing());
        $this->get(route('admin.collect-fees.index'))->assertOk()->assertDontSee('does not reach the accounts yet');

        $this->post(route('admin.school-standard.store'), ['parts' => []])->assertSessionHas('error');
        $this->post(route('admin.school-standard.store'), ['parts' => ['fiscal_year']])->assertSessionHas('error');
        $this->assertSame(1, FiscalYear::count());
    }

    public function test_a_school_that_has_its_own_keeps_it(): void
    {
        $admin = $this->install(['start_with_standard' => '0']);
        $this->actingAs($admin);
        AcademicSession::create(['name' => '2026/2027', 'start_date' => '2026-09-07', 'end_date' => '2027-06-30', 'status' => 'active', 'is_current' => true]);
        Sequence::create(['sequence_number' => 1, 'name' => 'Test 1', 'weight' => 40]);
        ExpenseCategory::create(['title' => 'Bank charges', 'slug' => 'bank-charges', 'status' => true]);
        $own = ExpenseCategory::create(['title' => 'Chapel roof', 'slug' => 'chapel-roof', 'status' => true]);
        FiscalYear::create(['name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-08-31', 'is_active' => true]);
        $tuition = FeeCategory::where('code', 'TUI')->first();
        $other = \App\Models\ChartOfAccount::where('account_code', '758')->value('id');
        $cash = \App\Models\ChartOfAccount::where('account_code', '571')->value('id');
        DefaultAccountMapping::create(['mapping_type' => 'fee_payment', 'category_id' => $tuition->id, 'debit_account_id' => $cash, 'credit_account_id' => $other, 'status' => 'active']);

        $standard = app(SchoolStandard::class);
        $this->assertSame(['terms', 'intake', 'income', 'designations', 'fiscal_year', 'cash_box', 'mappings', 'sheet'], array_keys($standard->missing()));
        $standard->add();

        $this->assertSame(['Test 1'], Sequence::pluck('name')->all());
        $this->assertSame(2, ExpenseCategory::count());
        // The terms lie inside the school's own year.
        $this->assertSame(['2026-09-07', '2027-06-30'], [Term::orderBy('term_number')->first()->start_date->toDateString(), Term::orderByDesc('term_number')->first()->end_date->toDateString()]);
        // The next fiscal year goes on from where the last one stopped.
        $this->assertSame(['2026-09-01', '2027-08-31'], [FiscalYear::latest('id')->first()->start_date->toDateString(), FiscalYear::latest('id')->first()->end_date->toDateString()]);
        $this->assertSame($other, DefaultAccountMapping::where('mapping_type', 'fee_payment')->where('category_id', $tuition->id)->value('credit_account_id'));
        // A kind of expense only this school knows is not guessed.
        $this->assertFalse(DefaultAccountMapping::where('mapping_type', 'expense')->where('category_id', $own->id)->exists());
        $this->assertTrue(DefaultAccountMapping::where('mapping_type', 'expense')->where('category_id', '!=', $own->id)->exists());

        $before = DefaultAccountMapping::count();
        $this->assertSame([], $standard->add());
        $this->assertSame($before, DefaultAccountMapping::count());
    }

    public function test_the_accountant_fills_the_blanks_and_keeps_what_was_set(): void
    {
        $this->install(['start_with_standard' => '0']);
        $this->actingAs($this->person('accountant'));

        $this->get(route('admin.account-mappings.index'))->assertOk()->assertSee(route('admin.account-mappings.fill-usual'), false);
        $this->post(route('admin.account-mappings.fill-usual'))->assertSessionHas('success');
        $this->assertSame(FeeCategory::count() + 4, DefaultAccountMapping::count());
        $this->get(route('admin.account-mappings.index'))->assertOk()->assertDontSee(route('admin.account-mappings.fill-usual'), false);
        $this->post(route('admin.account-mappings.fill-usual'))->assertSessionHas('error');

        $this->get(route('admin.school-standard.index'))->assertForbidden();
        $this->post(route('admin.school-standard.store'), ['parts' => ['year']])->assertForbidden();
    }

    public function test_a_french_or_bilingual_school_has_its_own_classes(): void
    {
        $this->install(['sections' => 'both', 'school_level_mode' => 'both']);
        $french = Form::where('education_system', 'french')->ordered()->pluck('name')->all();
        $this->assertCount(16, $french);
        $this->assertContains('SIL', $french);
        $this->assertTrue(Form::where('name', 'Form 1')->exists() && Subject::where('name', 'Mathématiques')->exists() && Subject::where('name', 'Mathematics')->exists());
        $this->assertSame(['Série A', 'Série C', 'Série D', 'Série TI'], Form::where('name', 'Terminale')->first()->streams()->orderBy('streams.id')->pluck('streams.name')->all());
        $this->assertTrue(Form::where('name', 'Terminale')->first()->isFinalOfLevel());
        $this->assertSame(6, DB::table('form_sequence')->where('form_id', Form::where('name', '6e')->value('id'))->count());
    }

    public function test_a_french_only_school_has_no_english_class_left(): void
    {
        $admin = $this->install(['sections' => 'french', 'school_level_mode' => 'secondary']);
        $this->assertSame(0, Form::where('education_system', 'english')->count());
        $this->assertFalse(Subject::where('name', 'Mathematics')->exists());
        $this->assertSame(6, DB::table('form_sequence')->where('form_id', Form::where('name', 'Terminale')->value('id'))->count());
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
        $this->get(route('admin.forms.index'))->assertOk()->assertSee('6e');
    }

    public function test_each_section_asks_for_its_own_papers(): void
    {
        $admin = $this->install(['sections' => 'both', 'school_level_mode' => 'secondary']);
        $this->actingAs($admin)->get(route('admin.students.create'))->assertOk()
            ->assertSee('GCE O Level, BEPC or Probatoire')->assertDontSee('required</strong>', false);

        // A pupil is told the paper of their own section.
        $labels = [];
        foreach (['Seconde' => 'french', 'Lower Sixth' => 'english'] as $name => $system) {
            $form = Form::where('name', $name)->sole();
            $class = ClassSection::create(['form_id' => $form->id, 'section' => 'A', 'name' => $name.' A', 'max_students' => 40, 'is_active' => true]);
            $enrolment = $this->pupil();
            $enrolment->update(['class_section_id' => $class->id]);
            $labels[$system] = $enrolment->student->fresh()->papersOwed()['gce_ol_certificate'];
        }
        $this->assertSame(['french' => 'BEPC or Probatoire', 'english' => 'GCE O Level Certificate'], $labels);
    }

    public function test_a_running_school_may_add_the_french_section(): void
    {
        $admin = $this->install();
        $this->actingAs($admin)->post(route('admin.school-standard.store'), ['parts' => ['french']])->assertSessionHas('success');
        $this->assertSame(16, Form::where('education_system', 'french')->count());
        $this->assertTrue(Form::where('name', 'Form 1')->exists());
        $this->assertSame('Trial College', SchoolSetting::sole()->school_name);
    }

    /** A school that was running before the accounting module came. */
    public function test_a_school_with_no_chart_of_accounts_is_offered_one(): void
    {
        $admin = $this->install(['start_with_standard' => '0']);
        DB::table('chart_of_accounts')->update(['parent_id' => null]);
        DB::table('chart_of_accounts')->delete();
        $standard = fn () => app()->make(SchoolStandard::class);
        foreach (['chart', 'cash_box', 'mappings'] as $part) {
            $this->assertArrayHasKey($part, $standard()->missing());
        }

        // The cash box alone, with nothing to link it to, is not made.
        $this->assertSame([], $standard()->add(['cash_box']));
        $this->assertSame(0, \App\Models\PaymentAccount::count());

        $this->actingAs($admin)->get(route('admin.school-standard.index'))->assertOk()->assertSee('Chart of accounts')->assertDontSee('Nothing is missing');
        $this->post(route('admin.school-standard.store'), ['parts' => array_keys($standard()->missing()), 'accounting_year' => 'calendar'])->assertSessionHasNoErrors();
        $this->assertSame([], $standard()->missing());
        $this->assertSame([], BooksReady::missing());
    }

    /** A running school adds the French section: its new classes take the sequences the school has. */
    public function test_classes_added_to_a_running_school_take_its_sequences(): void
    {
        $admin = $this->install();
        $this->actingAs($admin)->post(route('admin.school-standard.store'), ['parts' => ['french']])->assertSessionHas('success');
        $this->assertSame(6, DB::table('form_sequence')->where('form_id', Form::where('name', 'Seconde')->value('id'))->count());
        $this->assertSame(0, DB::table('form_sequence')->where('form_id', Form::where('name', 'Petite Section')->value('id'))->count());
    }

    /** A commercial or technical college: its trades are streams, with their subjects and a practicals fee. */
    public function test_a_running_school_may_add_the_commercial_and_technical_section(): void
    {
        $admin = $this->install();
        $this->actingAs($admin)->get(route('admin.school-standard.index'))->assertOk()->assertSee('Commercial and technical section');
        $this->post(route('admin.school-standard.store'), ['parts' => ['technical']])->assertSessionHas('success');

        $form4 = Form::where('name', 'Form 4')->sole();
        $this->assertContains('Accountancy', $form4->streams()->pluck('streams.name')->all());
        $this->assertContains('Motor Mechanics', Form::where('name', 'Upper Sixth')->sole()->streams()->pluck('streams.name')->all());
        $this->assertFalse(Form::where('name', 'Form 1')->sole()->has_streams);
        $this->assertSame(0, Form::where('name', 'Class 6')->sole()->streams()->count());
        $this->assertTrue(Subject::where('code', 'OFP')->where('name', 'Office Practice')->exists());
        $this->assertFalse(Subject::where('code', 'F-CGE')->exists(), 'no French subjects without a French section');

        // The practicals fee goes to the other fees, like the library or sports fee.
        $fee = FeeCategory::where('code', 'PRA')->sole();
        $rule = DefaultAccountMapping::where('mapping_type', 'fee_payment')->where('category_id', $fee->id)->sole();
        $this->assertSame(\App\Console\Commands\ChartSyscohada::current('706'), $rule->creditAccount->account_code);
        $this->assertNotNull($rule->budget_line_id, 'the practicals fee is on its line of the sheet');
        $this->assertArrayNotHasKey('sheet', app(SchoolStandard::class)->missing());

        // Asking twice adds nothing, and it is no longer offered.
        $this->get(route('admin.school-standard.index'))->assertOk()->assertDontSee('value="technical"', false);
        $this->assertSame(0, app(SchoolStandard::class)->addTechnicalSection());
        $this->assertSame(1, FeeCategory::where('code', 'PRA')->count());
    }

    public function test_a_bilingual_technical_school_has_its_trades_and_series_from_the_start(): void
    {
        $this->install(['sections' => 'both', 'school_level_mode' => 'secondary', 'technical' => '1']);
        $this->assertContains('Série CG', Form::where('name', 'Terminale')->sole()->streams()->pluck('streams.name')->all());
        $this->assertContains('Clothing and Fashion', Form::where('name', 'Lower Sixth')->sole()->streams()->pluck('streams.name')->all());
        $this->assertNotContains('Série CG', Form::where('name', 'Lower Sixth')->sole()->streams()->pluck('streams.name')->all());
        $this->assertTrue(Subject::where('code', 'F-CGE')->exists() && Subject::where('code', 'BMA')->exists());
        $this->assertTrue(DefaultAccountMapping::where('category_id', FeeCategory::where('code', 'PRA')->value('id'))->exists());
    }

    public function test_trades_may_begin_in_the_first_class(): void
    {
        $admin = $this->install();
        $this->actingAs($admin)->post(route('admin.school-standard.store'), ['parts' => ['technical'], 'trades_from_first' => '1'])->assertSessionHas('success');
        $form1 = Form::where('name', 'Form 1')->sole();
        $this->assertTrue($form1->has_streams);
        $this->assertContains('Electricity', $form1->streams()->pluck('streams.name')->all());
    }

    public function test_a_technical_school_reads_its_trades_in_french(): void
    {
        $admin = $this->install(['technical' => '1']);
        app()->setLocale('fr');
        $this->assertSame('Mécanique automobile', \App\Models\Stream::where('code', 'T-MM')->value('name') ? \App\Models\Stream::where('code', 'T-MM')->first()->name : null);
        $this->assertSame('Frais de travaux pratiques', FeeCategory::where('code', 'PRA')->first()->name);
    }
}
