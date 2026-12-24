<?php

namespace Tests\Feature\Fees;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\PaymentReversalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Fees are taken on one screen, Collect Fees (round 4, M8): the pupil is
 * found by name or matricule, everything they owe is shown before the money is
 * taken, a payment that is not cash carries its reference, and one reference
 * is one payment.
 */
class OneCollectionDeskTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private FeeCategory $tuition;
    private Term $term;
    /** @var array<string, AcademicSession> */
    private array $years = [];
    private ClassSection $class;
    private StudentEnrollment $bih;
    private StudentEnrollment $che;
    private StudentFee $bihFee;
    private StudentFee $cheFee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'nursery_primary', 'pass_mark' => 10, 'max_mark' => 20]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        foreach (['last' => ['2025/2026', false], 'now' => ['2026/2027', true], 'next' => ['2027/2028', false]] as $key => [$name, $current]) {
            $this->years[$key] = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => $name, 'start_date' => substr($name, 0, 4).'-09-01', 'end_date' => substr($name, 5).'-07-31', 'status' => $current ? 'active' : 'completed', 'is_current' => $current]);
        }
        $this->term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Primary 3', 'short_name' => 'P3', 'level' => 'primary', 'school_level' => 'nursery_primary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => 3, 'is_active' => true]);
        $this->class = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'P3A', 'max_students' => 40, 'is_active' => true]);
        $this->tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true]);

        $this->bih = $this->pupil('Bih', 'NGWA', 'TS260001');
        $this->che = $this->pupil('Che', 'FRU', 'TS260002');
        $this->bihFee = $this->fee($this->bih, 60000);
        $this->cheFee = $this->fee($this->che, 60000);
    }

    private function pupil(string $first, string $last, string $matricule): StudentEnrollment
    {
        $batch = Batch::firstOrCreate(['name' => '2026'], ['branch_id' => $this->branch->id, 'shortcode' => '26', 'is_active' => true]);
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Pat Parent', 'guardian_phone' => '677000000', 'emergency_contact_name' => 'Pat Parent', 'emergency_contact_phone' => '677000000']);
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => $matricule, 'batch_id' => $batch->id, 'first_name' => $first, 'last_name' => $last, 'date_of_birth' => '2018-05-15', 'gender' => 'female', 'guardian_id' => $guardian->id, 'status' => 'active', 'admission_date' => '2025-09-08']);

        return $this->place($student, 'now');
    }

    private function place(Student $student, string $year, string $status = 'active'): StudentEnrollment
    {
        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->years[$year]->id, 'term_id' => $this->term->id, 'class_section_id' => $this->class->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => $status]);
    }

    private function fee(StudentEnrollment $e, float $amount): StudentFee
    {
        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $e->id, 'fee_category_id' => $this->tuition->id, 'original_amount' => $amount, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => 'unpaid']);
    }

    private function pay(StudentFee $fee, array $more = [])
    {
        return $this->postJson(route('admin.collect-fees.store-payment'), $more + ['student_fee_id' => $fee->id, 'amount' => 10000, 'payment_method' => 'mtn_momo', 'payment_date' => now()->toDateString()]);
    }

    private function find(string $words)
    {
        return $this->get(route('admin.collect-fees.index', ['pupil' => $words]))->assertSuccessful();
    }

    public function test_record_payment_opens_the_one_desk_on_that_pupil(): void
    {
        $this->get(route('admin.payments.create'))->assertRedirect(route('admin.collect-fees.index'));
        $this->get(route('admin.payments.create', ['student_id' => $this->bih->student_id]))->assertRedirect(route('admin.collect-fees.index', ['pupil' => 'TS260001']));
    }

    public function test_a_pupil_is_found_by_matricule_or_name_in_any_class(): void
    {
        foreach (['ts260001', 'ngwa bih', 'Bih'] as $words) {
            $this->find($words)->assertViewHas('studentFees', fn ($fees) => $fees->pluck('id')->all() === [$this->bihFee->id]);
        }
        $this->find('Nobody')->assertSee(__('No pupil matches ":words".', ['words' => 'Nobody']));

        $dina = $this->pupil('Dina', 'TAH', 'TS260003');
        $this->find('Dina')->assertViewHas('notBilled', fn ($pupils) => $pupils->pluck('id')->all() === [$dina->student_id])->assertSee('Dina');
    }

    public function test_everything_owed_is_shown_last_year_and_next_year_by_name(): void
    {
        $student = $this->bih->student;
        $old = $this->fee($this->place($student, 'last', 'promoted'), 20000);
        $this->bih->update(['status' => 'promoted']);
        StudentEnrollment::withoutEvents(fn () => $this->ahead = $this->fee($this->place($student, 'next'), 70000));

        $this->find('TS260001')
            ->assertViewHas('studentFees', fn ($fees) => $fees->pluck('id')->sort()->values()->all() === collect([$this->bihFee->id, $old->id, $this->ahead->id])->sort()->values()->all())
            ->assertSee(__('Arrears :year', ['year' => '2025/2026']))->assertSee(__('For :year, not due yet', ['year' => '2027/2028']));

        $lines = $this->getJson(route('admin.collect-fees.split-preview', ['student_fee_id' => $this->bihFee->id, 'amount' => 100000]))->assertSuccessful()->json('lines');
        $this->assertSame([['2026/2027', null], ['2025/2026', 'arrears'], ['2027/2028', 'ahead']], array_map(fn ($l) => [$l['year'] ?? '2026/2027', $l['when']], $lines));
    }

    private StudentFee $ahead;

    public function test_a_payment_that_is_not_cash_carries_its_reference(): void
    {
        $this->pay($this->bihFee)->assertJsonValidationErrorFor('transaction_ref');
        $this->pay($this->bihFee, ['transaction_ref' => 'ok'])->assertJsonValidationErrorFor('transaction_ref');
        $this->post(route('admin.payments.store'), ['student_enrollment_id' => $this->bih->id, 'amount' => 10000, 'payment_method' => 'bank_transfer', 'payment_date' => now()->toDateString()])->assertSessionHasErrors('transaction_ref');
        $this->assertSame(0, Payment::count());

        $this->pay($this->bihFee, ['payment_method' => 'cash'])->assertSuccessful();
        $this->pay($this->bihFee, ['transaction_ref' => 'MP261224.0915'])->assertSuccessful();
        $this->assertSame('MP261224.0915', Payment::latest('id')->first()->transaction_ref);
    }

    public function test_one_reference_is_one_payment(): void
    {
        $this->pay($this->bihFee, ['transaction_ref' => 'MP261224.0915'])->assertSuccessful();
        $first = Payment::sole();

        // The same pupil: never, whatever is ticked.
        foreach (['MP261224.0915', ' mp261224.0915 '] as $again) {
            $this->pay($this->bihFee, ['transaction_ref' => $again, 'reference_checked' => 1])->assertJsonValidationErrorFor('transaction_ref')->assertSee($first->receipt_number);
        }
        // A brother or sister: one transfer may pay for both, if somebody says so.
        $this->pay($this->cheFee, ['transaction_ref' => 'MP261224.0915'])->assertJsonValidationErrorFor('reference_checked')->assertSee('Bih');
        $this->assertSame(1, Payment::count());
        $this->pay($this->cheFee, ['transaction_ref' => 'MP261224.0915', 'reference_checked' => 1])->assertSuccessful();

        // A receipt undone no longer uses its reference.
        app(PaymentReversalService::class)->reverse($first->fresh(), 'Wrong amount typed in');
        $this->pay($this->bihFee, ['transaction_ref' => 'MP261224.0915', 'reference_checked' => 1])->assertSuccessful();
    }

    public function test_what_a_parent_already_sent_in_is_approved_not_typed_again(): void
    {
        ParentPaymentSubmission::create(['branch_id' => $this->branch->id, 'guardian_id' => $this->bih->student->guardian_id, 'student_enrollment_id' => $this->bih->id, 'student_fee_id' => $this->bihFee->id, 'amount' => 10000, 'payment_method' => 'mtn_momo', 'transaction_ref' => 'MP261224.0915', 'payment_date' => now()->toDateString(), 'receipt_path' => 'x.jpg', 'status' => 'pending']);
        $this->pay($this->bihFee, ['transaction_ref' => 'MP261224.0915'])->assertJsonValidationErrorFor('transaction_ref');
        $this->assertSame(0, Payment::count());
    }

    /** The totals and the next payment on the same screen used the figures from before (section 5, 8). */
    public function test_the_answer_says_what_the_pupil_still_owes(): void
    {
        $this->pay($this->bihFee, ['payment_method' => 'cash'])->assertSuccessful()->assertJson(['pupil_owes' => 50000, 'student_id' => $this->bih->student_id]);
    }


    // ── What the review of the first version found (24 Dec) ─────────────

    public function test_a_payment_sent_twice_is_one_receipt(): void
    {
        $cash = ['payment_method' => 'cash', 'request_key' => 'window-1'];
        $first = $this->pay($this->bihFee, $cash)->assertSuccessful()->json();
        // The answer was lost on the way; the cashier presses again.
        $this->pay($this->bihFee, $cash)->assertSuccessful()->assertJson(['receipt_number' => $first['receipt_number'], 'already' => true, 'pupil_owes' => 50000]);
        $this->assertSame(1, Payment::count());

        // Another amount is not the same payment: say what happened to the first.
        $this->pay($this->bihFee, ['amount' => 20000] + $cash)->assertJsonValidationErrorFor('amount')->assertSee($first['receipt_number']);
        // The window opened again is another payment.
        $this->pay($this->bihFee, ['request_key' => 'window-2'] + $cash)->assertSuccessful()->assertJson(['already' => false]);
        $this->assertSame(2, Payment::count());

        $page = $this->find('TS260001');
        $page->assertSee('name="request_key"', false)->assertDontSee('nothing was sent');
    }

    public function test_a_reference_is_the_same_however_it_is_typed(): void
    {
        $this->pay($this->bihFee, ['transaction_ref' => 'MP261224.0915.A12345'])->assertSuccessful();
        foreach (['MP261224 0915 A12345', 'ID: mp261224.0915.a12345', 'Txn ID MP261224-0915-A12345', 'REF MP2612240915A12345'] as $again) {
            $this->pay($this->bihFee, ['transaction_ref' => $again])->assertJsonValidationErrorFor('transaction_ref');
        }
        // What a parent sends in is recognised as well.
        $sent = ParentPaymentSubmission::create(['branch_id' => $this->branch->id, 'guardian_id' => $this->bih->student->guardian_id, 'student_enrollment_id' => $this->bih->id, 'student_fee_id' => $this->bihFee->id, 'amount' => 10000, 'payment_method' => 'mtn_momo', 'transaction_ref' => 'mp261224-0915-a12345', 'payment_date' => now()->toDateString(), 'receipt_path' => 'x.jpg', 'status' => 'pending']);
        $this->get(route('admin.parent-payments.show', $sent))->assertViewHas('sameReference', fn ($uses) => $uses->count() === 1);
        $this->assertSame(1, Payment::count());
    }

    public function test_a_word_a_row_of_zeros_or_a_phone_number_is_not_a_reference(): void
    {
        foreach (['momo', 'MTN MOMO', '0000', '000-000', '677123456', '+237 677 12 34 56'] as $not) {
            $this->pay($this->bihFee, ['transaction_ref' => $not])->assertJsonValidationErrorFor('transaction_ref');
        }
        $this->assertSame(0, Payment::count());
        foreach (['8267433902', 'BIC 004512'] as $good) {
            $this->pay($this->bihFee, ['transaction_ref' => $good])->assertSuccessful();
        }
    }

    public function test_the_desk_says_a_parents_proof_is_waiting(): void
    {
        $this->find('TS260001')->assertDontSee('data-proof-waiting', false);
        $sent = ParentPaymentSubmission::create(['branch_id' => $this->branch->id, 'guardian_id' => $this->bih->student->guardian_id, 'student_enrollment_id' => $this->bih->id, 'student_fee_id' => $this->bihFee->id, 'amount' => 10000, 'payment_method' => 'mtn_momo', 'transaction_ref' => 'MP261224.0915', 'payment_date' => now()->toDateString(), 'receipt_path' => 'x.jpg', 'status' => 'pending']);

        $this->find('TS260001')->assertSee('data-proof-waiting', false)->assertSee(route('admin.parent-payments.show', $sent), false)->assertSee(format_amount(10000));
        $this->find('TS260002')->assertDontSee('data-proof-waiting', false);
        $sent->update(['status' => 'rejected']);
        $this->find('TS260001')->assertDontSee('data-proof-waiting', false);
    }


    /** Second review: what the window sends again after the receipt was reversed, or corrected. */
    public function test_a_window_does_not_answer_for_a_receipt_that_was_reversed_or_for_a_correction(): void
    {
        $cash = ['payment_method' => 'cash', 'request_key' => 'window-1'];
        $first = $this->pay($this->bihFee, $cash)->assertSuccessful()->json('receipt_number');

        foreach ([['payment_date' => now()->subDay()->toDateString()], ['payment_method' => 'mtn_momo', 'transaction_ref' => '8267433902']] as $corrected) {
            $this->pay($this->bihFee, $corrected + $cash)->assertJsonValidationErrorFor('amount')->assertSee($first);
        }

        app(PaymentReversalService::class)->reverse(Payment::sole(), 'Wrong pupil');
        $this->pay($this->bihFee, $cash)->assertJsonValidationErrorFor('amount')->assertSee('reversed');
        $this->assertSame(1, Payment::count());
        $this->pay($this->bihFee, ['request_key' => 'window-2'] + $cash)->assertSuccessful()->assertJson(['already' => false]);
    }

    public function test_a_date_is_no_reference_and_a_phone_number_is_named_as_one(): void
    {
        foreach (['12/12/2026', '12-12-26', '12.12.2026', '2026-12-12'] as $date) {
            $this->pay($this->bihFee, ['transaction_ref' => $date])->assertJsonValidationErrorFor('transaction_ref')->assertSee('is a date');
        }
        $this->pay($this->bihFee, ['transaction_ref' => '677123456'])->assertJsonValidationErrorFor('transaction_ref')->assertSee('looks like a phone number');
        $this->assertSame(0, Payment::count());
    }

    /** Round 4 review, section 5, 2: at the counter the bursar has a parent, not a class. */
    public function test_a_parent_is_found_by_phone_with_all_their_children(): void
    {
        $family = $this->bih->student->guardian;
        $family->update(['guardian_phone' => '+237 677 12 34 56', 'emergency_contact_phone' => '699000000']);
        $dina = $this->pupil('Dina', 'NGWA', 'TS260003');
        $dina->student->update(['guardian_id' => $family->id]);
        $dinaFee = $this->fee($dina, 40000);
        $old = $this->fee($this->place($dina->student, 'last', 'promoted'), 5000);

        foreach (['677123456', '677 12 34 56', '237677123456'] as $typed) {
            $this->find($typed)->assertViewHas('family', fn ($f) => $f->pluck('matricule')->sort()->values()->all() === ['TS260001', 'TS260003']);
        }

        // Found by name: the pupil first, then the brothers and sisters, with their fees.
        $this->find('Bih')
            ->assertViewHas('family', fn ($f) => $f->map(fn ($c) => [$c['name'], $c['owes'], $c['kin']])->all() === [['Bih NGWA', 60000.0, false], ['Dina NGWA', 45000.0, true]])
            ->assertViewHas('studentFees', fn ($fees) => $fees->pluck('id')->all() === [$this->bihFee->id, $old->id, $dinaFee->id])
            ->assertSee(__('Same parent'))->assertSee('data-family-pay', false)->assertDontSee('Che FRU');

        // A child who left and owes nothing is not shown; one who left owing is.
        $dina->student->update(['status' => 'withdrawn']);
        $this->find('Bih')->assertViewHas('family', fn ($f) => $f->count() === 2);
        StudentFee::whereKey([$dinaFee->id, $old->id])->update(['balance' => 0]);
        $this->find('Bih')->assertViewHas('family', fn ($f) => $f->pluck('matricule')->all() === ['TS260001']);
    }

    public function test_one_amount_settles_the_oldest_fee_first(): void
    {
        $old = $this->fee($this->place($this->bih->student, 'last', 'promoted'), 20000);

        // What the screen sends for "Take a payment": the first fee listed, and one amount for all.
        $first = $this->find('Bih')->viewData('studentFees')->first();
        $this->assertTrue($first->is($old));
        $this->pay($first, ['payment_method' => 'cash', 'amount' => 50000])->assertSuccessful()->assertJsonPath('pupil_owes', 30000);
        $this->assertSame([0.0, 30000.0], [(float) $old->fresh()->balance, (float) $this->bihFee->fresh()->balance]);
    }

    public function test_a_common_name_does_not_bring_in_families(): void
    {
        foreach (range(3, 9) as $n) {
            $this->pupil('Mary', 'NAME'.$n, 'TS26000'.$n);
        }
        $this->find('Mary')->assertViewHas('family', fn ($f) => $f->isEmpty());
        // Digits too short to be a phone are a matricule.
        $this->find('0002')->assertViewHas('family', fn ($f) => $f->pluck('matricule')->all() === ['TS260002']);
    }
}
