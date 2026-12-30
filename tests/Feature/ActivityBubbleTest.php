<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\ActivitySetting;
use App\Models\Applicant;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\Activity\Activity;
use App\Services\Activity\AskBrief;
use App\Services\Activity\AskService;
use App\Services\Activity\StaffActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The activity bubble, end to end as in paxhitestbed: on every staff, parent
 * and applicant page, what needs that person and nobody else's business; Ask
 * within its switch and its limit; and the quick tasks, which save what was
 * shown through the system's own code or save nothing.
 */
class ActivityBubbleTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private User $teacher;

    private ClassSection $class;

    private AcademicSession $year;

    private Term $term;

    private FeeCategory $tuition;

    private FeeCategory $pta;

    private StudentEnrollment $bih;

    private StudentEnrollment $tom;

    private Guardian $grace;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['services.gemini.api_key' => null]);
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $b = ['branch_id' => $this->branch->id];
        SchoolSetting::create($b + ['school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both']);
        $this->admin = $this->staff('Ada', 'super_admin');
        $this->teacher = $this->staff('Tim', 'teacher');
        $this->year = AcademicSession::create($b + ['name' => 'This year', 'start_date' => now()->subMonths(3), 'end_date' => now()->addMonths(6), 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create($b + ['term_number' => 1, 'name' => 'First Term', 'start_date' => now()->subMonths(3), 'end_date' => now()->addMonth(), 'is_current' => true]);
        $form = Form::create($b + ['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $this->class = ClassSection::create($b + ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $this->tuition = FeeCategory::create($b + ['name' => 'Tuition', 'code' => 'TUI', 'is_active' => true]);
        $this->pta = FeeCategory::create($b + ['name' => 'Exam fee', 'code' => 'EXM', 'is_active' => true]);

        $this->bih = $this->pupil('Bih', 'MAIN0001');
        $this->tom = $this->pupil('Tom', 'MAIN0002');
        $this->grace = $this->parentOf($this->bih, 'Mami Grace', '677000111');
    }

    private function staff(string $name, string $role): User
    {
        $user = User::create(['first_name' => $name, 'last_name' => 'Staff', 'email' => strtolower($name).'@example.test', 'password' => 'password', 'role' => $role, 'is_active' => true]);
        $user->branches()->attach($this->branch->id, ['is_default' => true]);

        return $user;
    }

    private function pupil(string $name, string $matricule): StudentEnrollment
    {
        $b = ['branch_id' => $this->branch->id];
        $pupil = Student::create($b + ['student_id' => $matricule, 'first_name' => $name, 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => now()->subMonths(3)]);

        return StudentEnrollment::create($b + ['student_id' => $pupil->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->term->id, 'class_section_id' => $this->class->id,
            'residence_type' => 'day', 'enrollment_date' => now()->subMonths(3), 'status' => 'active']);
    }

    private function parentOf(StudentEnrollment $child, string $name, string $phone): Guardian
    {
        $parent = (new Guardian)->forceFill(['branch_id' => $this->branch->id, 'portal_access' => true, 'guardian_name' => $name, 'guardian_phone' => $phone, 'emergency_contact_name' => $name, 'emergency_contact_phone' => $phone]);
        $parent->save();
        $parent->students()->attach($child->student_id, ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);

        return $parent;
    }

    private function fee(StudentEnrollment $place, float $amount, ?FeeCategory $of = null, ?string $due = null): StudentFee
    {
        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $place->id, 'fee_category_id' => ($of ?? $this->tuition)->id, 'original_amount' => $amount,
            'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => 'unpaid', 'due_date' => $due]);
    }

    private function sent(StudentFee $fee, float $amount, array $more = []): ParentPaymentSubmission
    {
        Storage::disk('local')->put('receipts/r.jpg', 'x');

        return ParentPaymentSubmission::create($more + ['branch_id' => $this->branch->id, 'guardian_id' => $this->grace->id, 'student_enrollment_id' => $fee->student_enrollment_id, 'student_fee_id' => $fee->id,
            'amount' => $amount, 'payment_method' => 'mtn_momo', 'transaction_ref' => 'MP261220.1010.A12345', 'payment_date' => today(), 'receipt_path' => 'receipts/r.jpg', 'status' => 'pending']);
    }

    private function account(string $title = 'Main Cash', string $kind = 'cash'): PaymentAccount
    {
        $type = PaymentAccountType::firstOrCreate(['slug' => $kind], ['branch_id' => $this->branch->id, 'title' => ucfirst($kind), 'status' => true]);

        return PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => $title, 'account_type_id' => $type->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
    }

    /** The list as the bubble fetches it, by key. */
    private function list(string $portal): array
    {
        return collect($this->getJson(route(['staff' => 'admin.activity', 'parent' => 'parent.activity', 'applicant' => 'apply.activity'][$portal], ['fresh' => 1]))->assertOk()->json('items'))->keyBy('key')->all();
    }

    private function gemini(array|string $answer): void
    {
        config(['services.gemini.api_key' => 'test-key']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => is_string($answer) ? $answer : json_encode($answer)]]]]]])]);
    }

    /* ------------------------------------------------------- on the pages */

    public function test_the_bubble_is_on_every_portal_and_on_no_page_of_someone_not_signed_in(): void
    {
        $this->get(route('login'))->assertOk()->assertDontSee('id="edt_act"', false);
        $this->get(route('apply.login'))->assertOk()->assertDontSee('id="edt_act"', false);
        $this->get(route('parent.login'))->assertOk()->assertDontSee('id="edt_act"', false);

        $page = $this->actingAs($this->admin)->get(route('account.show'))->assertOk()->assertSee('id="edt_act"', false)->assertSee('"portal":"staff"', false)
            ->assertSee('activity-bubble.js?v=', false)->assertSee('activity-bubble.css?v=', false)->assertSee('id="sb-activity"', false)
            // A page never waits for the list: the bubble fetches it once the page is up.
            ->assertSee('"pending":true', false);
        $this->assertStringNotContainsString('id="edt_ask_view"', $page->getContent());

        $this->actingAs($this->grace, 'guardians')->get(route('parent.dashboard'))->assertOk()->assertSee('id="edt_act"', false)->assertSee('"portal":"parent"', false);
        $this->actingAs($this->applicant(), 'applicant')->get(route('apply.dashboard'))->assertOk()->assertSee('id="edt_act"', false)->assertSee('"portal":"applicant"', false);
    }

    public function test_someone_who_must_first_choose_a_password_gets_no_bubble(): void
    {
        $this->admin->forceFill(['must_change_password' => true])->save();
        $this->actingAs($this->admin)->get(route('account.show'))->assertDontSee('id="edt_act"', false);
        $this->getJson(route('admin.activity'))->assertForbidden();
    }

    public function test_every_icon_used_is_in_the_sprite(): void
    {
        $page = $this->actingAs($this->admin)->get(route('account.show'))->getContent();
        preg_match_all('/<symbol id="edt-i-([a-z-]+)"/', $page, $m);
        $drawn = $m[1];

        $used = [];
        foreach (glob(app_path('Services/Activity/{,Tasks/}*.php'), GLOB_BRACE) as $file) {
            preg_match_all("/'([a-z-]+)', '#[0-9a-f]{6}'|'icon' => '([a-z-]+)'|\\), '([a-z-]+)', __\\(/", file_get_contents($file), $m);
            $used = array_merge($used, $m[1], $m[2], $m[3]);
        }
        foreach (glob(public_path('activity/*.js')) as $file) {
            preg_match_all("/icon\\('([a-z-]+)'\\)/", file_get_contents($file), $m);
            $used = array_merge($used, $m[1]);
        }
        $used = array_filter(array_unique($used));
        $this->assertGreaterThan(20, count($used));
        $this->assertSame([], array_values(array_diff($used, $drawn)));
    }

    public function test_counts_are_in_french_too(): void
    {
        $fr = json_decode(file_get_contents(lang_path('fr.json')), true);
        $missing = [];
        foreach (glob(app_path('Services/Activity/{,Tasks/}*.php'), GLOB_BRACE) as $file) {
            preg_match_all("/trans_choice\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", file_get_contents($file), $m);
            foreach ($m[1] as $key) {
                $key = stripslashes($key);
                if (! isset($fr[$key]) || substr_count($fr[$key], '|') !== substr_count($key, '|')) {
                    $missing[] = $key;
                }
            }
        }
        $this->assertSame([], $missing);
    }

    /* --------------------------------------------------------------- staff */

    public function test_a_queue_is_shown_to_who_may_act_on_it_and_its_count_grows(): void
    {
        $type = LeaveType::create(['branch_id' => $this->branch->id, 'title' => 'Sick', 'slug' => 'sick', 'status' => true]);
        $ask = fn (int $in) => Leave::create(['branch_id' => $this->branch->id, 'user_id' => $this->teacher->id, 'leave_type_id' => $type->id, 'apply_date' => today(), 'from_date' => today()->addDays($in), 'to_date' => today()->addDays($in + 1), 'reason' => 'Clinic', 'status' => 'pending']);
        $ask(3);
        $this->actingAs($this->admin);
        $line = $this->list('staff')['leave'];
        $this->assertSame(['now', 1, 'user-minus'], [$line['group'], $line['n'], $line['icon']]);
        $this->assertStringContainsString('status=pending', $line['url']);

        $ask(8);
        $all = $this->getJson(route('admin.activity', ['fresh' => 1]))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
        $this->assertSame(2, collect($all['items'])->firstWhere('key', 'leave')['n']);
        $this->assertSame(collect($all['items'])->where('group', 'now')->count(), $all['needs']);
        $this->assertSame(count($all['items']), $all['total']);
        $this->assertSame(30, $all['poll']);

        $this->actingAs($this->teacher);
        $this->assertArrayNotHasKey('leave', $this->list('staff'));
        $this->get(route('account.show'))->assertDontSee('data-edt-task=', false);
    }

    /** One source that breaks is left out of the list; it must not break in the tests unseen. */
    public function test_every_source_of_the_list_answers(): void
    {
        $this->fee($this->bih, 5000);
        $rita = $this->staff('Rita', 'staff');
        $rita->giveRoles(\App\Models\Role::where('name', 'receptionist')->pluck('id')->all());
        \Illuminate\Support\Facades\Log::spy();
        foreach ([$this->admin, $this->teacher, $this->staff('Bea', 'accountant'), $this->staff('Pia', 'admin'), $rita->fresh()] as $person) {
            $this->actingAs($person);
            $this->list('staff');
            $this->assertNotEmpty(app(StaffActivity::class)->links($person));
        }
        $this->actingAs($this->grace, 'guardians');
        $this->list('parent');
        $this->actingAs($this->applicant(), 'applicant');
        $this->list('applicant');
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
    }

    public function test_the_list_stays_in_its_own_portal(): void
    {
        $this->actingAs($this->grace, 'guardians')->getJson(route('admin.activity'))->assertUnauthorized();
        $this->getJson(route('apply.activity'))->assertUnauthorized();
        \Illuminate\Support\Facades\Auth::guard('guardians')->logout();
        $this->actingAs($this->admin, 'web')->getJson(route('parent.activity'))->assertUnauthorized();
    }

    public function test_asking_every_half_minute_does_not_keep_a_left_computer_signed_in(): void
    {
        config(['session.driver' => 'database']);
        $this->post(route('login'), ['email' => 'ada@example.test', 'password' => 'password'])->assertRedirect();
        $this->travel(5)->minutes();
        $at = fn () => (int) DB::table('sessions')->max('last_activity');
        $before = $at();
        $this->assertGreaterThan(0, $before);
        $this->travel(5)->minutes();
        $this->getJson(route('admin.activity'))->assertOk();
        $this->assertSame($before, $at());
    }

    /* ------------------------------------------------------------- parents */

    public function test_a_parent_is_told_of_their_own_child_only(): void
    {
        $this->fee($this->bih, 50000, null, today()->subDays(3)->toDateString());
        $this->fee($this->tom, 77777, null, today()->subDays(3)->toDateString());
        Attendance::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $this->bih->id, 'date' => today(), 'status' => 'absent', 'marked_by' => $this->admin->id]);

        $this->actingAs($this->grace, 'guardians');
        $lines = $this->list('parent');
        $late = $lines['fees_overdue_'.$this->bih->student_id];
        $this->assertSame('now', $late['group']);
        $this->assertStringContainsString('50', $late['title']);
        $this->assertSame('now', $lines['absent_'.$this->bih->student_id.'_'.today()->format('md')]['group']);
        $this->assertStringNotContainsString('Tom', json_encode($lines));
        $this->assertStringNotContainsString('77', str_replace($this->grace->guardian_phone, '', collect($lines)->pluck('title')->implode(' ')));
    }

    public function test_a_receipt_is_followed_from_sent_to_refused_to_sent_again(): void
    {
        $fee = $this->fee($this->bih, 50000, null, today()->subDays(3)->toDateString());
        $sent = $this->sent($fee, 50000);
        $this->actingAs($this->grace, 'guardians');
        $lines = $this->list('parent');
        $this->assertSame('progress', $lines['receipts_waiting']['group']);
        // What is with the office already is not asked for again.
        $this->assertArrayNotHasKey('fees_overdue_'.$this->bih->student_id, $lines);

        $sent->update(['status' => 'rejected', 'review_notes' => 'Cannot be read', 'reviewed_at' => now(), 'reviewed_by' => $this->admin->id]);
        $back = $this->list('parent')['receipt_back_'.$sent->id];
        $this->assertSame(['now', 'receipt'], [$back['group'], $back['task']]);
        $this->assertStringContainsString('Cannot be read', $back['sub']);

        $this->sent($fee, 50000, ['transaction_ref' => 'MP261221.1010.B12345']);
        $this->assertArrayNotHasKey('receipt_back_'.$sent->id, $this->list('parent'));
    }

    /* ---------------------------------------------------------- applicants */

    private function applicant(): Applicant
    {
        return Applicant::firstOrCreate(['email' => 'ann@example.test'], ['first_name' => 'Ann', 'last_name' => 'Applicant', 'password' => 'password']);
    }

    public function test_an_applicant_sees_where_the_application_is(): void
    {
        $applicant = $this->applicant();
        $application = \App\Models\AdmissionApplication::create(['branch_id' => $this->branch->id, 'applicant_id' => $applicant->id, 'application_number' => 'APP-0001', 'academic_session_id' => $this->year->id,
            'form_id' => $this->class->form_id, 'first_name' => 'Kum', 'last_name' => 'Child', 'date_of_birth' => '2014-01-01', 'gender' => 'male', 'guardian_name' => 'Ann', 'guardian_phone' => '677222333',
            'guardian_email' => 'ann@example.test', 'guardian_relationship' => 'mother', 'emergency_contact_name' => 'Ann', 'emergency_contact_phone' => '677222333', 'status' => 'pending']);
        $this->actingAs($applicant, 'applicant');
        $lines = $this->list('applicant');
        $this->assertCount(1, $lines);
        $line = reset($lines);
        $this->assertSame('progress', $line['group']);
        $this->assertStringContainsString((string) $application->id, $line['url']);
    }

    /* ----------------------------------------------------------------- ask */

    public function test_ask_is_off_until_the_school_and_the_key_say_so(): void
    {
        $this->actingAs($this->grace, 'guardians');
        $this->postJson(route('parent.activity.ask'), ['question' => 'How much do I owe?'])->assertOk()->assertJson(['ok' => false, 'message' => 'Ask is switched off.']);

        // Switched on, but no key: still off, and the box is not shown.
        (new ActivitySetting(['ask_parent' => true]))->save();
        $this->postJson(route('parent.activity.ask'), ['question' => 'How much do I owe?'])->assertJson(['ok' => false]);
        $this->get(route('parent.dashboard'))->assertDontSee('id="edt_ask_view"', false);

        config(['services.gemini.api_key' => 'test-key']);
        $this->get(route('parent.dashboard'))->assertSee('id="edt_ask_view"', false)->assertSee('sent to Google Gemini');
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('ask_questions')->count());
    }

    public function test_ask_answers_from_the_parents_own_records_and_sends_no_more_than_that(): void
    {
        $fee = $this->fee($this->bih, 50000);
        $this->fee($this->tom, 77777);
        (new ActivitySetting(['ask_parent' => true, 'limit_parent' => 2]))->save();
        $this->gemini(['answer' => "**Owed:** <script>alert(1)</script>\n- one\n- two", 'links' => ['payments', 'evil', 'http://x'], 'follow_up' => ['Next?']]);

        $this->actingAs($this->grace, 'guardians');
        $r = $this->postJson(route('parent.activity.ask'), ['question' => 'How much do we owe?', 'history' => [['q' => 'Hi', 'a' => 'Hello'], 'junk'], 'page' => 'Home'])->assertOk()->json();
        $this->assertTrue($r['ok']);
        $this->assertSame(1, $r['left']);
        $this->assertStringContainsString('<b>Owed:</b>', $r['html']);
        $this->assertStringContainsString('&lt;script&gt;', $r['html']);
        $this->assertStringContainsString('<ul><li>one</li><li>two</li></ul>', $r['html']);
        $this->assertSame([['Payments', route('parent.payments.index')]], $r['links']);

        Http::assertSent(function ($request) {
            $body = $request->body();
            $this->assertStringNotContainsString('test-key', $request->url());
            $this->assertSame(['test-key'], $request->header('x-goog-api-key'));
            $this->assertStringContainsString('50000', $body);
            $this->assertStringContainsString('Bih', $body);
            // Nobody else's child, and of their own no surname, matricule or phone.
            foreach (['Tom', '77777', 'Pupil', 'MAIN0001', '677000111', 'Mami'] as $private) {
                $this->assertStringNotContainsString($private, $body);
            }

            return true;
        });

        $this->assertTrue($this->postJson(route('parent.activity.ask'), ['question' => 'Again?'])->json('ok'));
        $this->postJson(route('parent.activity.ask'), ['question' => 'And again?'])->assertJson(['ok' => false, 'left' => 0, 'message' => 'You have used all your questions for today. Ask again tomorrow.']);
        $this->postJson(route('parent.activity.ask'), ['question' => str_repeat('x', 700)])->assertUnprocessable();
        $this->assertSame([2, 2], [DB::table('ask_questions')->count(), DB::table('ask_questions')->where('answered', true)->count()]);

        $this->travel(1)->days();
        $this->assertSame(2, app(AskService::class)->left('parent', $this->grace));
        $this->assertNotNull($fee);
    }

    public function test_a_busy_model_gives_way_to_a_lighter_one_and_a_failure_is_said_plainly(): void
    {
        (new ActivitySetting(['ask_staff' => true]))->save();
        config(['services.gemini.api_key' => 'test-key', 'services.gemini.model' => 'gemini-main']);
        Http::fake(['*gemini-main*' => Http::response(['error' => ['message' => 'busy']], 503), '*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'plain <b>text</b>']]]]]])]);
        $this->actingAs($this->admin);
        $r = $this->postJson(route('admin.activity.ask'), ['question' => 'What waits for me?'])->json();
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('&lt;b&gt;text', $r['html']);
        Http::assertSentCount(2);
    }

    public function test_a_refused_key_is_not_shown_to_the_person_asking(): void
    {
        (new ActivitySetting(['ask_staff' => true]))->save();
        config(['services.gemini.api_key' => 'test-key']);
        Http::fake(['*' => Http::response(['error' => ['message' => 'API key not valid: test-key']], 403)]);
        $this->actingAs($this->admin)->postJson(route('admin.activity.ask'), ['question' => 'What waits for me?'])
            ->assertJson(['ok' => false, 'message' => 'Ask could not answer just now. Please try again in a moment.', 'left' => 29])->assertDontSee('test-key');
        Http::assertSentCount(1);
    }

    public function test_a_brief_offers_only_screens_the_role_opens(): void
    {
        $screens = fn (User $who) => collect(app(AskBrief::class)->for('staff', $who)['facts']['screens_you_can_open'] ?? [])->pluck('key');
        $this->actingAs($this->teacher);
        $this->assertFalse($screens($this->teacher)->contains('screen_collect_fees_index'));
        $this->assertTrue($screens($this->teacher)->contains('screen_marks_index'));
        $this->actingAs($this->admin);
        $this->assertTrue($screens($this->admin)->contains('screen_collect_fees_index'));
    }

    /* ------------------------------------------------------------ settings */

    public function test_the_settings_screen_opens_saves_and_is_closed_to_others(): void
    {
        $page = $this->actingAs($this->admin)->get(route('admin.activity-settings.index'))->assertOk()->assertSee('Questions a person may ask in a day')->assertSee('GEMINI_API_KEY');
        $page->assertSee(route('admin.activity-settings.index'), false);

        $all = ['ask_staff' => 1, 'ask_parent' => 0, 'ask_applicant' => 0, 'limit_staff' => 40, 'limit_parent' => 12, 'limit_applicant' => 5];
        $this->put(route('admin.activity-settings.update'), $all)->assertRedirect(route('admin.activity-settings.index'))->assertSessionHas('success');
        $row = ActivitySetting::current();
        $this->assertSame([true, false, false, 40, 12, 5], [$row->askOn('staff'), $row->askOn('parent'), $row->askOn('applicant'), $row->limitFor('staff'), $row->limitFor('parent'), $row->limitFor('applicant')]);
        $this->put(route('admin.activity-settings.update'), ['limit_staff' => 0] + $all)->assertSessionHasErrors('limit_staff');
        $this->put(route('admin.activity-settings.update'), $all);
        $this->assertSame(1, ActivitySetting::count());

        $this->actingAs($this->teacher)->get(route('admin.activity-settings.index'))->assertForbidden();
        $this->put(route('admin.activity-settings.update'), $all)->assertForbidden();
    }

    /* ----------------------------------------------- receive a fee payment */

    private function pay(array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('admin.activity.task.payment.save'), $more + ['payment_method' => 'cash', 'payment_date' => today()->toDateString(), 'checked' => 1]);
    }

    public function test_tiles_and_tasks_follow_the_right_to_do_them(): void
    {
        $fee = $this->fee($this->bih, 50000);
        $this->actingAs($this->admin)->get(route('account.show'))->assertSee('data-edt-task="payment"', false)->assertSee('data-edt-task="receipts"', false)->assertSee('activity-tasks.js?v=', false);
        $this->actingAs($this->teacher)->get(route('account.show'))->assertDontSee('activity-tasks.js', false);
        $this->getJson(route('admin.activity.task.payment.students'))->assertForbidden();
        $this->pay(['student_fee_id' => $fee->id, 'amount' => 1000, 'legs' => []])->assertForbidden();
        $this->getJson(route('admin.activity.task.receipts'))->assertForbidden();
        $this->assertSame(0, Payment::count());
    }

    public function test_a_payment_is_taken_as_it_was_shown(): void
    {
        $tuition = $this->fee($this->bih, 50000, null, today()->subDays(3)->toDateString());
        $exam = $this->fee($this->bih, 20000, $this->pta, today()->addDays(30)->toDateString());
        $this->fee($this->tom, 10000);
        $cash = $this->account();
        $this->actingAs($this->admin);

        $list = $this->getJson(route('admin.activity.task.payment.students', ['q' => '']))->assertOk()->json();
        $this->assertSame(['Bih Pupil', 'Tom Pupil'], array_column($list['students'], 'name'));
        $this->assertSame(70000, (int) $list['students'][0]['owed']);
        $this->assertSame([$cash->id], array_column($list['accounts'], 'id'));
        $this->assertSame(['Bih Pupil'], array_column($this->getJson(route('admin.activity.task.payment.students', ['q' => 'MAIN0001']))->json('students'), 'name'));
        $this->assertSame(['Bih Pupil'], array_column($this->getJson(route('admin.activity.task.payment.students', ['q' => '677000111']))->json('students'), 'name'));

        $one = $this->getJson(route('admin.activity.task.payment.student', $this->bih->student_id))->assertOk()->json();
        $this->assertSame([$tuition->id, $exam->id], array_column($one['fees'], 'id'));
        $this->assertSame([true, false], array_column($one['fees'], 'overdue'));
        $this->assertSame($tuition->id, $one['suggest']);
        $this->assertNull($one['waiting']);

        $spread = $this->getJson(route('admin.activity.task.payment.spread', ['fee_id' => $tuition->id, 'amount' => 60000]))->assertOk()->json();
        $this->assertSame([[$tuition->id, 50000], [$exam->id, 10000]], array_map(fn ($l) => [$l['fee_id'], (int) $l['applied']], $spread['legs']));

        $in = ['student_fee_id' => $tuition->id, 'amount' => 60000, 'payment_account_id' => $cash->id, 'legs' => $spread['legs'], 'request_key' => 'bubble-abc-123'];
        $this->pay(['checked' => 0] + $in)->assertUnprocessable()->assertJsonValidationErrors('checked');
        $this->pay(['payment_account_id' => null] + $in)->assertUnprocessable()->assertJsonValidationErrors('payment_account_id');
        $this->pay(['payment_method' => 'mtn_momo'] + $in)->assertUnprocessable()->assertJsonValidationErrors('transaction_ref');
        $this->assertSame(0, Payment::count());

        $done = $this->pay($in)->assertOk()->assertJson(['ok' => true, 'credit' => 0, 'owed_now' => 10000])->json();
        $payment = Payment::sole();
        $this->assertStringContainsString($payment->receipt_number, $done['receipt']);
        $this->assertSame([0.0, 10000.0], [(float) $tuition->fresh()->balance, (float) $exam->fresh()->balance]);
        $this->assertSame($this->admin->id, (int) $payment->received_by);
        $this->get($done['receipt_url'])->assertOk();

        // The button pressed twice: the same receipt, no second payment.
        $this->pay($in)->assertOk()->assertJson(['ok' => true, 'receipt' => $done['receipt']]);
        $this->assertSame(1, Payment::count());
    }

    public function test_a_payment_whose_figures_changed_meanwhile_is_not_saved(): void
    {
        $fee = $this->fee($this->bih, 50000);
        $this->actingAs($this->admin);
        $legs = $this->getJson(route('admin.activity.task.payment.spread', ['fee_id' => $fee->id, 'amount' => 50000]))->json('legs');
        $fee->update(['paid_amount' => 30000, 'balance' => 20000, 'status' => 'partial']);

        $r = $this->pay(['student_fee_id' => $fee->id, 'amount' => 50000, 'legs' => $legs])->assertUnprocessable()->assertJson(['ok' => false, 'changed' => true])->json();
        $this->assertSame([20000, 30000], [(int) $r['spread']['legs'][0]['applied'], (int) $r['spread']['leftover']]);
        $this->assertSame(0, Payment::count());

        // More than is owed is kept as credit only when the family says so.
        $in = ['student_fee_id' => $fee->id, 'amount' => 50000, 'legs' => $r['spread']['legs']];
        $this->pay($in)->assertUnprocessable()->assertJsonValidationErrors('accept_credit');
        $this->pay(['accept_credit' => 1] + $in)->assertOk()->assertJson(['credit' => 30000, 'owed_now' => 0]);
    }

    public function test_a_payment_asks_what_only_the_bursar_knows(): void
    {
        $fee = $this->fee($this->bih, 50000);
        $this->account();
        $bank = $this->account('Afriland', 'bank');
        $this->actingAs($this->admin);
        $legs = function (int $amount) use (&$fee) {
            return $this->getJson(route('admin.activity.task.payment.spread', ['fee_id' => $fee->id, 'amount' => $amount]))->json('legs');
        };

        // Cash into a bank account.
        $in = ['student_fee_id' => $fee->id, 'amount' => 10000, 'payment_account_id' => $bank->id, 'legs' => $legs(10000)];
        $this->pay($in)->assertUnprocessable()->assertJsonValidationErrors('place_checked');
        $this->pay(['place_checked' => 1] + $in)->assertOk();

        // One transfer, typed for a second pupil.
        $slip = ['amount' => 10000, 'payment_account_id' => $bank->id, 'payment_method' => 'bank_transfer', 'transaction_ref' => 'SLIP-00099'];
        $this->pay($slip + ['student_fee_id' => $fee->id, 'legs' => $legs(10000)])->assertOk();
        $fee = $this->fee($this->tom, 50000);
        $slip += ['student_fee_id' => $fee->id, 'legs' => $legs(10000)];
        $this->pay($slip)->assertUnprocessable()->assertJsonValidationErrors('reference_checked');
        $this->assertSame(2, Payment::count());
        $this->pay(['reference_checked' => 1] + $slip)->assertOk();
    }

    public function test_a_receipt_already_sent_in_is_told_to_the_counter(): void
    {
        $this->sent($this->fee($this->bih, 50000), 50000);
        $this->actingAs($this->admin);
        $this->assertStringContainsString('Is this the same money?', $this->getJson(route('admin.activity.task.payment.student', $this->bih->student_id))->json('waiting'));
    }

    /* --------------------------------------------- check parents' receipts */

    public function test_receipts_are_checked_one_by_one(): void
    {
        $fee = $this->fee($this->bih, 50000);
        $first = $this->sent($fee, 20000);
        $second = $this->sent($fee, 10000, ['transaction_ref' => 'MP261221.1010.B12345']);
        $momo = $this->account('MTN float', 'mobile');
        $this->actingAs($this->admin);
        $this->assertSame([2, 'receipts'], [$this->list('staff')['receipts']['n'], $this->list('staff')['receipts']['task']]);

        $this->assertSame([$first->id, $second->id], array_column($this->getJson(route('admin.activity.task.receipts'))->assertOk()->json('queue'), 'id'));
        $one = $this->getJson(route('admin.activity.task.receipt', $first))->assertOk()->json();
        $this->assertSame(['Bih Pupil', true, true, false], [$one['who'], $one['pending'], $one['may_refuse'], $one['file']['pdf']]);
        $this->assertSame([50000, 30000], [(int) $one['lines'][0]['owed'], (int) $one['lines'][0]['after']]);
        $this->assertSame([], (array) $one['ask']);

        $approve = fn ($s, array $in) => $this->postJson(route('admin.activity.task.receipt.approve', $s), $in);
        $approve($first, ['payment_account_id' => $momo->id])->assertUnprocessable()->assertJsonValidationErrors('checked');
        $approve($first, ['checked' => 1])->assertUnprocessable()->assertJsonValidationErrors('payment_account_id');
        $approve($first, ['checked' => 1, 'payment_account_id' => $momo->id])->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(['approved', 30000.0], [$first->fresh()->status, (float) $fee->fresh()->balance]);
        $approve($first, ['checked' => 1, 'payment_account_id' => $momo->id])->assertUnprocessable()->assertJson(['ok' => false]);
        $this->assertSame(1, Payment::count());

        $reject = fn (array $in) => $this->postJson(route('admin.activity.task.receipt.reject', $second), $in);
        $reject([])->assertUnprocessable()->assertJsonValidationErrors('review_notes');
        $reject(['review_notes' => 'The receipt cannot be read.'])->assertOk();
        $this->assertSame(['rejected', 'The receipt cannot be read.'], [$second->fresh()->status, $second->fresh()->review_notes]);
        $this->assertArrayNotHasKey('receipts', $this->list('staff'));
    }

    public function test_a_reference_used_before_is_said_before_approving(): void
    {
        $fee = $this->fee($this->bih, 50000);
        $this->actingAs($this->admin);
        $one = $this->sent($fee, 10000);
        $this->postJson(route('admin.activity.task.receipt.approve', $one), ['checked' => 1])->assertOk();
        $again = $this->sent($fee, 10000);
        $this->assertArrayHasKey('reference_checked', $this->getJson(route('admin.activity.task.receipt', $again))->json('ask'));
        $this->postJson(route('admin.activity.task.receipt.approve', $again), ['checked' => 1])->assertUnprocessable()->assertJsonValidationErrors('reference_checked');
        $this->postJson(route('admin.activity.task.receipt.approve', $again), ['checked' => 1, 'reference_checked' => 1])->assertOk();
    }

    /* ----------------------------------------------- a parent's own receipt */

    public function test_a_parent_sends_a_receipt_from_the_bubble(): void
    {
        $fee = $this->fee($this->bih, 50000);
        $other = $this->fee($this->tom, 77777);
        $this->actingAs($this->grace, 'guardians');
        $this->get(route('parent.dashboard'))->assertSee('data-edt-task="receipt"', false);

        $setup = $this->getJson(route('parent.activity.receipt'))->assertOk()->json();
        $this->assertSame([$fee->id], array_column($setup['fees'], 'id'));
        $this->assertSame(50000, (int) $setup['fees'][0]['most']);

        $photo = fn () => UploadedFile::fake()->create('r.jpg', 90, 'image/jpeg');
        $in = ['student_id' => $this->bih->student_id, 'fee_id' => $fee->id, 'amount' => 20000, 'payment_method' => 'mtn_momo', 'transaction_ref' => 'MP261220.1010.A12345', 'payment_date' => today()->toDateString(), 'checked' => 1];
        $send = fn (array $more = []) => $this->postJson(route('parent.activity.receipt.send'), $more + $in + ['receipt' => $photo()]);

        $send(['checked' => 0])->assertUnprocessable()->assertJsonValidationErrors('checked');
        $this->postJson(route('parent.activity.receipt.send'), $in)->assertUnprocessable()->assertJsonValidationErrors('receipt');
        $send(['amount' => 60000])->assertUnprocessable()->assertJsonValidationErrors('amount');
        // Another family's child, and another family's fee under one's own child.
        $send(['student_id' => $this->tom->student_id, 'fee_id' => $other->id])->assertUnprocessable();
        $send(['fee_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('fee_id');
        $this->assertSame(0, ParentPaymentSubmission::count());

        $url = $send()->assertOk()->assertJson(['ok' => true])->json('url');
        $sent = ParentPaymentSubmission::sole();
        $this->assertSame([$this->grace->id, $fee->id, 'pending', 20000.0], [(int) $sent->guardian_id, (int) $sent->student_fee_id, $sent->status, (float) $sent->amount]);
        Storage::disk('local')->assertExists($sent->receipt_path);
        $this->get($url)->assertOk();

        // Sent once: the fee now says it is with the bursar.
        $this->assertNotNull($this->getJson(route('parent.activity.receipt'))->json('fees.0.pending_url'));
        $send()->assertUnprocessable()->assertJsonValidationErrors('fee_id');
        $this->assertSame(1, ParentPaymentSubmission::count());
    }

    public function test_a_parent_who_owes_nothing_has_no_tile(): void
    {
        $this->actingAs($this->grace, 'guardians')->get(route('parent.dashboard'))->assertOk()->assertDontSee('data-edt-task=', false);
        $this->assertSame([], \App\Services\Activity\Tasks\Tasks::for('parent', $this->grace));
        $this->assertSame(Activity::PORTALS, array_keys(Activity::GUARDS));
    }
}
