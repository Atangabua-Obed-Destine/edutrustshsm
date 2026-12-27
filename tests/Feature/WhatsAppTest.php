<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\Applicant;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\MarksEntryDeadline;
use App\Models\MarksSubmission;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\ResultHold;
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
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppBatch;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Services\Activity\StaffActivity;
use App\Services\GuardianMergeService;
use App\Services\PaymentRecorder;
use App\Services\PaymentReversalService;
use App\Services\WhatsApp\MessageWriter;
use App\Services\WhatsApp\Meta;
use App\Services\WhatsApp\News;
use App\Services\WhatsApp\Outbox;
use App\Services\WhatsApp\Planner;
use App\Services\WhatsApp\Texts;
use App\Support\ResultsWhenOwing;
use App\Support\WhatsAppNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as Call;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * WhatsApp, end to end as in paxhitestbed, to the family: a message a member
 * of staff sends with one press from their own WhatsApp, and the messages the
 * school's own number sends by itself to those who agreed. Meta is played by
 * the test; nothing leaves the computer.
 */
class WhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'TTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTTT';

    private const SECRET = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    private Branch $branch;

    private User $admin;

    private User $teacher;

    private ClassSection $class;

    private AcademicSession $year;

    private Term $term;

    private FeeCategory $tuition;

    private FeeCategory $exam;

    private StudentEnrollment $bih;

    private StudentEnrollment $tom;

    private Guardian $grace;

    private Guardian $paul;

    /** What Meta answers to a message: null is yes; [status, error] or an exception otherwise. */
    private mixed $meta = null;

    /** Templates Meta says it has. */
    private array $texts = [];

    /** @var list<Call> */
    private array $calls = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // A Tuesday morning in the second month of the term.
        $this->travelTo(Carbon::parse('2026-10-13 10:00:00'));
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => fn (Call $call) => $this->answer($call)]);
        config(['whatsapp.practice' => false]);
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $b = ['branch_id' => $this->branch->id];
        SchoolSetting::create($b + ['school_name' => 'Hilltop School', 'school_code' => 'HS', 'school_level_mode' => 'both']);
        $this->admin = $this->staff('Ada', 'super_admin');
        $this->teacher = $this->staff('Tim', 'teacher');
        $this->year = AcademicSession::create($b + ['name' => '2026/2027', 'start_date' => '2026-09-07', 'end_date' => '2027-07-30', 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create($b + ['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $form = Form::create($b + ['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $this->class = ClassSection::create($b + ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $this->tuition = FeeCategory::create($b + ['name' => 'Tuition', 'code' => 'TUI', 'is_active' => true]);
        $this->exam = FeeCategory::create($b + ['name' => 'Exam fee', 'code' => 'EXM', 'is_active' => true]);

        $this->bih = $this->pupil('Bih', 'MAIN0001');
        $this->tom = $this->pupil('Tom', 'MAIN0002');
        $this->grace = $this->parentOf($this->bih, 'Mami Grace', '677000111');
        $this->paul = $this->parentOf($this->tom, 'Papa Paul', '677000222');
    }

    /* --------------------------------------------------------- the helpers */

    private function staff(string $name, string $role): User
    {
        $user = User::create(['first_name' => $name, 'last_name' => 'Staff', 'email' => strtolower($name).'@example.test', 'password' => 'password', 'role' => $role, 'is_active' => true]);
        $user->branches()->attach($this->branch->id, ['is_default' => true]);

        return $user;
    }

    private function pupil(string $name, string $matricule): StudentEnrollment
    {
        $b = ['branch_id' => $this->branch->id];
        $pupil = Student::create($b + ['student_id' => $matricule, 'first_name' => $name, 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-07']);

        return StudentEnrollment::create($b + ['student_id' => $pupil->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->term->id, 'class_section_id' => $this->class->id,
            'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);
    }

    private function parentOf(StudentEnrollment $child, string $name, string $phone, array $pivot = []): Guardian
    {
        $parent = (new Guardian)->forceFill(['branch_id' => $this->branch->id, 'portal_access' => true, 'guardian_name' => $name, 'guardian_phone' => $phone, 'emergency_contact_name' => $name, 'emergency_contact_phone' => $phone]);
        $parent->save();
        $parent->students()->attach($child->student_id, $pivot + ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);

        return $parent;
    }

    private function fee(StudentEnrollment $place, float $amount, ?string $due, ?FeeCategory $of = null): StudentFee
    {
        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $place->id, 'fee_category_id' => ($of ?? $this->tuition)->id, 'original_amount' => $amount,
            'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => 'unpaid', 'due_date' => $due]);
    }

    private function pay(StudentEnrollment $place, float $amount, array $more = []): Payment
    {
        $type = PaymentAccountType::firstOrCreate(['slug' => 'cash'], ['branch_id' => $this->branch->id, 'title' => 'Cash', 'status' => true]);
        $account = PaymentAccount::firstOrCreate(['title' => 'Main Cash'], ['branch_id' => $this->branch->id, 'account_type_id' => $type->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);

        return app(PaymentRecorder::class)->record($more + ['branch_id' => $this->branch->id, 'student_enrollment_id' => $place->id, 'amount' => $amount, 'payment_method' => 'cash',
            'payment_date' => now()->toDateString(), 'payment_account_id' => $account->id, 'received_by' => $this->admin->id]);
    }

    private function receiptSent(StudentFee $fee, Guardian $by, float $amount): ParentPaymentSubmission
    {
        return ParentPaymentSubmission::create(['branch_id' => $this->branch->id, 'guardian_id' => $by->id, 'student_enrollment_id' => $fee->student_enrollment_id, 'student_fee_id' => $fee->id,
            'amount' => $amount, 'payment_method' => 'mtn_momo', 'transaction_ref' => 'MP261013.1010.A12345', 'payment_date' => now()->toDateString(), 'receipt_path' => 'receipts/r.jpg', 'status' => 'pending']);
    }

    private function yes(Guardian|Applicant|User $person, ?string $number = null, string $language = 'en'): void
    {
        WhatsAppConsent::answer($person, true, 'portal', $number, $language);
    }

    /** The school's number is connected, its texts approved, and these kinds are on. */
    private function connect(array $modes = [], array $settings = []): WhatsAppAccount
    {
        $account = WhatsAppAccount::current();
        $account->forceFill(['enabled' => true, 'phone_number_id' => '1000000001', 'waba_id' => '2000000002', 'access_token' => self::TOKEN, 'app_secret' => self::SECRET,
            'home' => WhatsAppAccount::home(), 'modes' => $modes, 'settings' => $settings]);
        foreach (Texts::kinds() as $kind) {
            foreach (Texts::LANGUAGES as $language) {
                $account->setTemplate($kind, $language, ['name' => Texts::name($kind), 'status' => 'APPROVED']);
            }
        }
        $account->save();

        return $account;
    }

    /** Meta, as far as the system can see. */
    private function answer(Call $call)
    {
        $this->calls[] = $call;
        if (str_ends_with($call->url(), '/messages')) {
            if ($this->meta instanceof \Throwable) {
                throw $this->meta;
            }
            if ($this->meta !== null) {
                return Http::response(['error' => $this->meta[1]], $this->meta[0]);
            }

            return Http::response(['messages' => [['id' => 'wamid.T'.(++$this->n)]]]);
        }

        return match (true) {
            str_contains($call->url(), '/message_templates') && $call->method() === 'GET' => Http::response(['data' => $this->texts]),
            str_contains($call->url(), '/message_templates') => Http::response(['id' => '9', 'status' => 'PENDING', 'category' => 'UTILITY']),
            str_contains($call->url(), '/subscribed_apps'), str_contains($call->url(), '/register') => Http::response(['success' => true]),
            default => Http::response(['display_phone_number' => '+237 6 77 00 00 00', 'verified_name' => 'Hilltop', 'quality_rating' => 'GREEN', 'whatsapp_business_manager_messaging_limit' => 'TIER_250']),
        };
    }

    private function allApproved(): void
    {
        $this->texts = collect(Texts::kinds())->crossJoin(Texts::LANGUAGES)->map(fn ($p) => ['name' => Texts::name($p[0]), 'language' => $p[1], 'status' => 'APPROVED', 'category' => 'UTILITY', 'rejected_reason' => 'NONE'])->all();
    }

    /** @return list<Call> what was handed to Meta to be sent */
    private function messages(): array
    {
        return array_values(array_filter($this->calls, fn (Call $c) => str_ends_with($c->url(), '/messages')));
    }

    /** The day's lists, made as if none had been made today. */
    private function day(): array
    {
        WhatsAppAccount::current()->forceFill(['planned_on' => null])->save();

        return app(Planner::class)->day();
    }

    private function run_(): array
    {
        return app(Outbox::class)->run();
    }

    private function tell(): int
    {
        return app(News::class)->tell();
    }

    private function hook(array $value, string $field = 'messages', ?string $secret = null)
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2000000002', 'changes' => [['field' => $field, 'value' => $value]]]]]);

        return $this->call('POST', route('whatsapp.webhook.receive'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, $secret ?? self::SECRET)], $raw);
    }

    private function writes(string $from, string $text, string $id)
    {
        return $this->hook(['messages' => [['id' => $id, 'from' => $from, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]])->assertOk();
    }

    private function card(StudentEnrollment $place, bool $published = false): TermResult
    {
        $card = TermResult::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $place->id, 'term_id' => $this->term->id, 'total_weighted_score' => 24, 'total_coefficient' => 2, 'term_average' => 12, 'is_published' => $published]);
        $card->forceFill(['calculated_at' => now()])->save();

        return $card;
    }

    private function publish()
    {
        return $this->actingAs($this->admin)->post(route('admin.report-cards.publish'), ['class_section_id' => $this->class->id, 'term_id' => $this->term->id, 'publish_anyway' => 1])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    /** What goes out for a fee, straight into the line. */
    private function late(StudentEnrollment $place, Guardian $to): WhatsAppMessage
    {
        $this->fee($place, 50000, '2026-10-01');
        $this->yes($to);
        $this->day();

        return WhatsAppMessage::where('person_id', $to->id)->latest('id')->firstOrFail();
    }

    /* --------------------------------------- off until the school wants it */

    public function test_nothing_goes_before_the_school_has_connected_and_chosen(): void
    {
        $this->fee($this->bih, 50000, '2026-10-01');
        $this->yes($this->grace);

        $account = WhatsAppAccount::current();
        $this->assertFalse($account->enabled);
        $this->assertFalse(WhatsAppAccount::asks());
        foreach (Texts::kinds() as $kind) {
            $this->assertSame('off', $account->mode($kind));
        }
        $this->assertSame([], $this->day());

        // On, but no number; connected, but the texts are not approved.
        $account->forceFill(['enabled' => true, 'modes' => ['fee_late' => 'auto']])->save();
        $this->assertSame([], $this->day());
        $account->forceFill(['phone_number_id' => '1', 'waba_id' => '2', 'access_token' => self::TOKEN, 'home' => WhatsAppAccount::home()])->save();
        $this->assertSame([], $this->day());
        $this->pay($this->bih, 1000);
        $this->assertSame(0, $this->tell());
        $this->assertSame(0, WhatsAppMessage::count());

        $this->artisan('whatsapp:work')->assertSuccessful();
        $this->assertSame([], $this->calls);
    }

    public function test_the_keys_are_locked_in_the_database_and_never_shown(): void
    {
        $account = $this->connect();
        $row = (array) DB::table('whatsapp_accounts')->first();
        $this->assertStringNotContainsString('TTTT', $row['access_token']);
        $this->assertStringNotContainsString('a1a1', $row['app_secret']);
        $this->assertStringNotContainsString('TTTT', $account->fresh()->toJson());
        $this->assertSame(self::TOKEN, $account->fresh()->token());

        $page = $this->actingAs($this->admin)->get(route('admin.whatsapp-settings.show'))->assertOk()->assertSee('/whatsapp/webhook', false)->getContent();
        $this->assertStringNotContainsString('TTTT', $page);
        $this->assertStringNotContainsString('a1a1a1', $page);
    }

    public function test_a_copy_of_the_system_writes_to_nobody(): void
    {
        $this->connect(['fee_late' => 'auto'])->forceFill(['home' => 'the server it was copied from'])->save();
        $this->fee($this->bih, 50000, '2026-10-01');
        $this->yes($this->grace);
        $this->assertSame([], $this->day());
        $this->assertStringContainsString('copy of the system', (string) $this->run_()['why']);

        // Until somebody says that this is the school's own.
        $this->allApproved();
        $this->actingAs($this->admin)->post(route('admin.whatsapp-settings.check'))->assertSessionHas('success');
        $this->day();
        $this->assertSame(1, $this->run_()['sent']);
    }

    /* --------------------------------------------------------- connecting */

    public function test_the_texts_follow_metas_rules_and_name_no_level(): void
    {
        foreach (Texts::kinds() as $kind) {
            foreach (Texts::LANGUAGES as $language) {
                $t = Texts::text($kind, $language);
                $this->assertLessThanOrEqual(1024, mb_strlen($t));
                $this->assertDoesNotMatchRegularExpression('/^\s*\{\{|\}\}\s*$|\}\}\s*\{\{/', $t, $kind);
                $this->assertDoesNotMatchRegularExpression('/pupil|student|élève|étudiant/i', $t, $kind);
                preg_match_all('/\{\{(\d+)\}\}/', $t, $m);
                $this->assertSame(range(1, count(Texts::example($kind))), array_map('intval', $m[1]), "{$kind} {$language}");
                $this->assertLessThanOrEqual(60, mb_strlen(Texts::footer($language)));
            }
        }
    }

    public function test_connecting_checks_the_number_and_keeps_the_keys_out_of_the_audit(): void
    {
        $this->allApproved();
        $this->actingAs($this->admin)->post(route('admin.whatsapp-settings.connect'), ['phone_number_id' => '1000000001', 'waba_id' => '2000000002', 'access_token' => self::TOKEN, 'app_secret' => self::SECRET])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $account = WhatsAppAccount::current();
        $this->assertSame('+237 6 77 00 00 00', $account->display_number);
        $this->assertSame(250, $account->dailyLimit());
        $this->assertTrue($account->approved('paid', 'fr'));
        $this->assertTrue(collect($this->calls)->contains(fn ($c) => str_contains($c->url(), '/2000000002/subscribed_apps')));
        foreach ($this->calls as $call) {
            $this->assertTrue($call->hasHeader('Authorization', 'Bearer '.self::TOKEN));
            $this->assertStringNotContainsString('TTTT', $call->url());
        }
        $this->assertSame(0, AuditLog::where(fn ($q) => $q->where('new_values', 'like', '%TTTT%')->orWhere('new_values', 'like', '%a1a1a1%')->orWhere('old_values', 'like', '%TTTT%'))->count());

        // Empty key boxes keep the saved keys.
        $this->post(route('admin.whatsapp-settings.connect'), ['phone_number_id' => '1000000001', 'waba_id' => '2000000002'])->assertSessionHasNoErrors();
        $this->assertSame(self::TOKEN, WhatsAppAccount::current()->token());

        // The six digits go to Meta and are kept nowhere.
        $this->post(route('admin.whatsapp-settings.register'), ['pin' => '738291'])->assertSessionHas('success');
        $this->assertTrue(collect($this->calls)->contains(fn ($c) => str_contains($c->url(), '/1000000001/register') && $c->data()['pin'] === '738291'));
        $this->assertStringNotContainsString('738291', json_encode([DB::table('whatsapp_accounts')->get(), DB::table('audit_logs')->get()]));

        $this->post(route('admin.whatsapp-settings.connect'), ['phone_number_id' => '+237 677', 'waba_id' => 'x', 'access_token' => 'short', 'app_secret' => 'short'])
            ->assertSessionHasErrors(['phone_number_id', 'waba_id', 'access_token', 'app_secret']);
    }

    public function test_every_text_is_handed_to_meta_once(): void
    {
        $this->connect()->forceFill(['templates' => []])->save();
        $this->actingAs($this->admin)->post(route('admin.whatsapp-settings.texts'))->assertSessionHas('success');
        $asked = array_filter($this->calls, fn ($c) => $c->method() === 'POST' && str_contains($c->url(), '/message_templates'));
        $this->assertCount(count(Texts::kinds()) * 2, $asked);
        $this->assertFalse(WhatsAppAccount::current()->approved('paid', 'en'));

        $this->allApproved();
        $before = count($asked);
        $this->post(route('admin.whatsapp-settings.texts'))->assertSessionHas('success');
        $this->assertCount($before, array_filter($this->calls, fn ($c) => $c->method() === 'POST' && str_contains($c->url(), '/message_templates')));
        $this->assertTrue(WhatsAppAccount::current()->approved('paid', 'en'));
    }

    public function test_the_settings_are_saved_and_the_hours_must_make_sense(): void
    {
        $this->connect();
        $form = ['enabled' => 1, 'ask' => 1, 'days_before_1' => 7, 'days_before_2' => 1, 'late_every' => 14, 'late_times' => 3, 'deadline_1' => 3, 'deadline_2' => 1, 'from' => '08:00', 'until' => '18:00', 'modes' => ['fee_late' => 'check', 'paid' => 'auto']];
        $this->actingAs($this->admin)->put(route('admin.whatsapp-settings.save'), $form)->assertSessionHasNoErrors()->assertSessionHas('success');
        $account = WhatsAppAccount::current();
        $this->assertTrue($account->enabled);
        $this->assertSame(['check', 'auto', 'off'], [$account->mode('fee_late'), $account->mode('paid'), $account->mode('results')]);
        $this->assertSame(self::TOKEN, $account->token());
        $this->assertTrue(WhatsAppAccount::asks());

        $this->put(route('admin.whatsapp-settings.save'), ['until' => '07:00'] + $form)->assertSessionHasErrors('until');
        $this->put(route('admin.whatsapp-settings.save'), ['modes' => ['paid' => 'check']] + $form)->assertSessionHasErrors('modes.paid');

        // Not switched on without a number.
        $this->post(route('admin.whatsapp-settings.disconnect'))->assertSessionHas('success');
        $this->assertNull(WhatsAppAccount::current()->token());
        $this->put(route('admin.whatsapp-settings.save'), $form)->assertSessionHas('error');
        $this->assertFalse(WhatsAppAccount::current()->enabled);
    }

    /* -------------------------------------------------------------- fees */

    public function test_a_late_fee_goes_only_to_those_who_agreed_and_says_who_was_left_out(): void
    {
        $this->connect(['fee_late' => 'check']);
        $this->fee($this->bih, 50000, '2026-10-01');
        $this->fee($this->tom, 50000, '2026-10-01');
        $eve = $this->pupil('Eve', 'MAIN0003');
        $this->fee($eve, 50000, '2026-10-12'); // one day late: too soon to call it late
        $this->yes($this->grace);
        $this->yes($this->parentOf($eve, 'Mami Eve', '677000333'));

        $this->assertSame(['fee_late' => 1], $this->day());
        $list = WhatsAppBatch::sole();
        $m = $list->messages()->sole();
        $this->assertSame([$this->grace->id, '237677000111', 'check'], [$m->person_id, $m->number, $m->status]);
        foreach (['Hello Mami Grace', 'Hilltop School', 'Bih Pupil (Tuition)', format_currency(50000), '01/10/2026'] as $said) {
            $this->assertStringContainsString($said, $m->body);
        }
        $this->assertCount(1, $list->left_out);
        $left = array_values($list->left_out)[0];
        $this->assertStringContainsString('Tom Pupil', $left['name']);
        $this->assertStringContainsString('not said yes', $left['why']);

        // Nothing before the office lets it go, and the same day adds nobody twice.
        $this->assertSame(0, $this->run_()['sent']);
        $this->assertSame([], $this->messages());
        $this->day();
        $this->assertSame(1, WhatsAppMessage::count());

        $this->actingAs($this->admin)->get(route('admin.whatsapp.index'))->assertOk()->assertSee('Lists to check');
        $this->get(route('admin.whatsapp.batch', $list))->assertOk()->assertSee('Mami Grace')->assertSee('has not reached us yet')->assertSee('Tom Pupil');
        $this->post(route('admin.whatsapp.let-go', $list), [])->assertSessionHasErrors('messages');
        $this->post(route('admin.whatsapp.let-go', $list), ['messages' => [$m->id]])->assertSessionHas('success');
        $this->post(route('admin.whatsapp.let-go', $list), ['messages' => [$m->id]])->assertSessionHas('error');

        $this->assertSame(1, $this->run_()['sent']);
        $this->assertSame(0, $this->run_()['sent']);
        $sent = $this->messages();
        $this->assertCount(1, $sent);
        $this->assertSame(['237677000111', 'family_fee_late_1', 'en'], [$sent[0]->data()['to'], $sent[0]->data()['template']['name'], $sent[0]->data()['template']['language']['code']]);
        $this->assertCount(5, $sent[0]->data()['template']['components'][0]['parameters']);
        $this->assertSame(['sent', 'wamid.T1'], [$m->fresh()->status, $m->fresh()->wamid]);
    }

    public function test_the_unticked_are_left_out_and_a_list_can_be_dropped(): void
    {
        $this->connect(['fee_late' => 'check']);
        foreach ([[$this->bih, $this->grace], [$this->tom, $this->paul]] as [$place, $parent]) {
            $this->fee($place, 50000, '2026-10-01');
            $this->yes($parent);
        }
        $this->day();
        [$a, $b] = WhatsAppMessage::orderBy('id')->get()->all();
        $this->actingAs($this->admin)->post(route('admin.whatsapp.let-go', $a->batch_id), ['messages' => [$a->id]])->assertSessionHas('success');
        $this->assertSame(['waiting', 'skipped'], [$a->fresh()->status, $b->fresh()->status]);

        $this->travel(15)->days();
        $this->day();
        $list = WhatsAppBatch::latest('id')->first();
        $this->post(route('admin.whatsapp.drop', $list))->assertSessionHas('success');
        $this->assertSame(0, $list->messages()->where('status', '!=', 'skipped')->count());

        // A list nobody looked at is out of date after a few days.
        $this->travel(16)->days();
        $this->day();
        $old = WhatsAppBatch::latest('id')->first();
        $this->assertSame('check', $old->status);
        $this->travel(5)->days();
        $this->day();
        $this->assertSame('dropped', $old->fresh()->status);
    }

    public function test_not_at_night_and_not_on_a_sunday(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $this->late($this->bih, $this->grace);
        foreach (['2026-10-13 05:00', '2026-10-13 19:00', '2026-10-13 23:30', '2026-10-18 10:00'] as $when) {
            $this->travelTo(Carbon::parse($when));
            $this->assertSame(0, $this->run_()['sent'], $when);
        }
        $this->travelTo(Carbon::parse('2026-10-14 08:00'));
        $this->assertSame(1, $this->run_()['sent']);
    }

    public function test_late_again_every_two_weeks_and_not_for_ever(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $this->late($this->bih, $this->grace);
        $so = fn () => WhatsAppMessage::where('kind', 'fee_late')->count();
        foreach ([1 => 1, 10 => 1, 14 => 2, 20 => 2, 28 => 3, 42 => 3, 70 => 3] as $days => $times) {
            $this->travelTo(Carbon::parse('2026-10-13 10:00')->addDays($days));
            $this->day();
            $this->assertSame($times, $so(), "after {$days} days");
        }
    }

    public function test_children_of_one_family_are_in_one_message(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $sam = $this->pupil('Sam', 'MAIN0003');
        $this->grace->students()->attach($sam->student_id, ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);
        $this->fee($sam, 20000, '2026-10-05');
        $m = $this->late($this->bih, $this->grace);
        $this->assertSame(1, WhatsAppMessage::count());
        foreach (['Bih Pupil', 'Sam Pupil', format_currency(70000), '01/10/2026'] as $said) {
            $this->assertStringContainsString($said, $m->body);
        }

        // One child's receipt is being looked at: the other is still asked for.
        $this->receiptSent(StudentFee::where('student_enrollment_id', $sam->id)->sole(), $this->grace, 20000);
        $this->run_();
        $this->assertStringNotContainsString('Sam Pupil', $m->fresh()->body);
        $this->assertStringContainsString(format_currency(50000), $m->fresh()->body);
    }

    public function test_paid_between_the_list_and_the_sending(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $m = $this->late($this->bih, $this->grace);
        $this->assertSame('waiting', $m->status);
        $this->pay($this->bih, 50000);
        $this->assertSame(['sent' => 0, 'skipped' => 1], array_intersect_key($this->run_(), ['sent' => 1, 'skipped' => 1]));
        $this->assertStringContainsString('Paid in the meantime', $m->fresh()->error);
        $this->assertSame([], $this->messages());
    }

    public function test_no_reminder_while_a_receipt_waits_to_be_checked(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $fee = $this->fee($this->bih, 50000, '2026-10-01');
        $this->yes($this->grace);
        $this->receiptSent($fee, $this->grace, 50000);
        $this->day();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    public function test_a_parent_kept_away_from_a_child_hears_nothing(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $this->yes($this->paul);
        $this->bih->student->guardians()->attach($this->paul->id, ['relationship' => 'Father', 'is_primary' => false, 'can_access_portal' => false]);
        $this->fee($this->bih, 50000, '2026-10-01');
        $this->day();
        $this->assertSame(0, WhatsAppMessage::count());

        // Entitled, he is written to, for the main contact has not agreed.
        $this->bih->student->guardians()->updateExistingPivot($this->paul->id, ['can_access_portal' => true]);
        $this->day();
        $m = WhatsAppMessage::sole();
        $this->assertSame($this->paul->id, $m->person_id);

        // And not once the school takes that away before it leaves.
        $this->bih->student->guardians()->updateExistingPivot($this->paul->id, ['can_access_portal' => false]);
        $this->run_();
        $this->assertSame('skipped', $m->fresh()->status);
    }

    public function test_a_fee_due_soon_is_told_a_week_and_a_day_before(): void
    {
        $this->connect(['fee_due' => 'auto']);
        $fee = $this->fee($this->bih, 50000, '2026-10-22'); // a Thursday, nine days ahead
        $this->yes($this->grace);
        $so = fn () => WhatsAppMessage::where('kind', 'fee_due')->count();
        foreach (['2026-10-14' => 0, '2026-10-15' => 1, '2026-10-16' => 1, '2026-10-20' => 1, '2026-10-21' => 2, '2026-10-22' => 2] as $day => $times) {
            $this->travelTo(Carbon::parse($day.' 09:00'));
            $this->day();
            $this->assertSame($times, $so(), $day);
        }
        // The date is moved before they leave.
        $fee->update(['due_date' => '2026-12-01']);
        $this->run_();
        $this->assertSame(0, WhatsAppMessage::whereNotIn('status', ['skipped'])->count());
    }

    /* ----------------------------------------------- one person's own news */

    public function test_a_payment_is_told_once_after_five_minutes(): void
    {
        $this->connect(['paid' => 'auto']);
        $this->fee($this->bih, 50000, '2026-10-01');
        $this->fee($this->bih, 10000, '2026-12-01', $this->exam);
        $this->yes($this->grace);

        $payment = $this->pay($this->bih, 55000);
        $this->assertSame(0, WhatsAppMessage::count()); // the page is not done yet
        $this->assertSame(1, $this->tell());
        $m = WhatsAppMessage::sole();
        foreach ([format_currency(55000), $payment->receipt_number, 'Bih Pupil (Tuition, Exam fee)', 'Left to pay: '.format_currency(5000)] as $said) {
            $this->assertStringContainsString($said, $m->body);
        }
        $this->assertSame(0, $this->run_()['sent']);
        $this->travel(6)->minutes();
        $this->assertSame(1, $this->run_()['sent']);

        $payment->update(['notes' => 'Looked at']);
        $this->assertSame(0, $this->tell());

        // Never agreed: nothing, even about their own payment.
        $this->fee($this->tom, 5000, '2026-10-01');
        $this->pay($this->tom, 5000);
        $this->assertSame(0, $this->tell());
    }

    public function test_a_payment_taken_back_is_not_thanked_for(): void
    {
        $this->connect(['paid' => 'auto']);
        $this->fee($this->bih, 50000, '2026-10-01');
        $this->yes($this->grace);
        $payment = $this->pay($this->bih, 50000);
        $this->tell();
        $this->actingAs($this->admin);
        app(PaymentReversalService::class)->reverse($payment, 'Typed on the wrong child');
        $this->travel(6)->minutes();
        $this->run_();
        $this->assertSame('skipped', WhatsAppMessage::where('kind', 'paid')->sole()->status);
        $this->assertSame([], $this->messages());
    }

    public function test_old_money_and_money_that_did_not_come_are_no_news(): void
    {
        $this->connect(['paid' => 'auto']);
        $this->fee($this->bih, 50000, '2026-10-01');
        $this->yes($this->grace);
        $this->pay($this->bih, 1000, ['payment_date' => '2026-09-20']);
        $this->pay($this->bih, 1000, ['payment_method' => Payment::NON_CASH_METHODS[0], 'payment_account_id' => null]);
        $this->assertSame(0, $this->tell());
    }

    public function test_a_receipt_refused_is_told_to_the_parent_who_sent_it(): void
    {
        $this->connect(['refused' => 'auto']);
        $row = $this->receiptSent($this->fee($this->bih, 50000, '2026-10-01'), $this->grace, 50000);
        $this->yes($this->grace, '237677000999', 'fr');
        $this->actingAs($this->admin)->post(route('admin.parent-payments.reject', $row), ['review_notes' => "The picture\n\ncannot be read."])->assertSessionHasNoErrors();
        $this->tell();
        $m = WhatsAppMessage::sole();
        $this->assertSame(['refused', 'fr', '237677000999'], [$m->kind, $m->language, $m->number]);
        $this->assertStringContainsString('Raison donnée : The picture cannot be read. Veuillez', $m->body);
        $this->travel(6)->minutes();
        $this->run_();
        foreach ($this->messages()[0]->data()['template']['components'][0]['parameters'] as $value) {
            $this->assertDoesNotMatchRegularExpression('/[\n\t]| {4}|^$/', $value['text']);
        }
    }

    public function test_news_of_an_application_does_not_say_which(): void
    {
        $this->connect(['application' => 'auto']);
        $applicant = Applicant::create(['first_name' => 'Ann', 'last_name' => 'Applicant', 'email' => 'ann@example.test', 'password' => 'password', 'phone' => '677000444']);
        $this->yes($applicant);
        $application = $this->applies($applicant);
        $application->update(['status' => 'under_review']);
        $this->assertSame(0, $this->tell());
        $application->update(['status' => 'rejected']);
        $this->assertSame(1, $this->tell());
        $m = WhatsAppMessage::sole();
        $this->assertStringContainsString('APP-0001', $m->body);
        $this->assertDoesNotMatchRegularExpression('/reject|refus|accept|admit/i', $m->body);

        // Decided otherwise before it left: only the last word goes.
        $application->update(['status' => 'accepted']);
        $this->tell();
        $this->travel(6)->minutes();
        $this->run_();
        $this->assertSame(['skipped', 'sent'], WhatsAppMessage::orderBy('id')->pluck('status')->all());
    }

    private function applies(Applicant $applicant): AdmissionApplication
    {
        return AdmissionApplication::create(['branch_id' => $this->branch->id, 'applicant_id' => $applicant->id, 'application_number' => 'APP-0001', 'academic_session_id' => $this->year->id, 'form_id' => $this->class->form_id,
            'first_name' => 'Ann', 'last_name' => 'Applicant', 'date_of_birth' => '2014-01-01', 'gender' => 'female', 'emergency_contact_name' => 'Guardian', 'emergency_contact_phone' => '670000000', 'status' => 'pending']);
    }

    /* ------------------------------------------------------------ results */

    public function test_report_cards_are_told_once_without_a_mark_and_not_where_kept_back(): void
    {
        $this->connect(['results' => 'check']);
        $sam = $this->pupil('Sam', 'MAIN0003');
        $this->grace->students()->attach($sam->student_id, ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);
        $this->yes($this->grace);
        $this->yes($this->paul);
        [$b, $s, $t] = [$this->card($this->bih), $this->card($sam), $this->card($this->tom)];
        ResultHold::create(['branch_id' => $this->branch->id, 'student_id' => $this->tom->student_id, 'academic_session_id' => $this->year->id, 'term_id' => $this->term->id, 'reason' => 'A mark is disputed', 'held_by' => $this->admin->id, 'held_at' => now()]);

        $this->publish();
        $this->assertSame(1, $this->tell());
        $m = WhatsAppMessage::sole();
        $this->assertSame('check', $m->status);
        $this->assertStringContainsString('Bih Pupil and Sam Pupil', $m->body);
        $this->assertStringContainsString('First Term', $m->body);
        $this->assertDoesNotMatchRegularExpression('/\b12\b|average|\/20/', $m->body);
        $this->assertStringContainsString('withheld', json_encode(WhatsAppBatch::sole()->left_out));

        // Published again: nobody hears twice.
        $this->publish();
        $this->assertSame(0, $this->tell());

        // Tom's card is let go: his father hears it now.
        $this->post(route('admin.report-cards.release', ResultHold::sole()), ['release_reason' => 'Settled'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->tell());
        $toms = WhatsAppMessage::where('person_id', $this->paul->id)->sole();

        // Taken back before the messages leave: nobody is told.
        WhatsAppMessage::query()->update(['status' => 'waiting']);
        TermResult::query()->update(['is_published' => false]);
        $this->travel(31)->minutes();
        $this->run_();
        $this->assertSame([], $this->messages());
        $this->assertSame('skipped', $toms->fresh()->status);
    }

    public function test_no_card_is_announced_to_a_family_that_must_pay_first(): void
    {
        $this->connect(['results' => 'auto']);
        Setting::put(ResultsWhenOwing::SETTING, ResultsWhenOwing::HOLD, 'results');
        $this->fee($this->bih, 50000, '2026-10-01');
        $this->yes($this->grace);
        $this->card($this->bih);
        $this->publish();
        $this->assertSame(0, $this->tell());
        $this->assertSame(0, WhatsAppMessage::count());
    }

    /* ----------------------------------------------------------- teachers */

    public function test_teachers_with_marks_to_send_in_are_reminded_before_the_deadline(): void
    {
        $this->connect(['deadline' => 'auto']);
        $maths = Subject::create(['branch_id' => $this->branch->id, 'name' => 'Maths', 'code' => 'MTH', 'is_active' => true]);
        DB::table('form_subject')->insert(['form_id' => $this->class->form_id, 'subject_id' => $maths->id, 'coefficient' => 1, 'type' => 'core']);
        $sequence = Sequence::create(['branch_id' => $this->branch->id, 'name' => 'First Sequence', 'sequence_number' => 1, 'weight' => 1]);
        DB::table('form_sequence')->insert(['form_id' => $this->class->form_id, 'term_id' => $this->term->id, 'sequence_id' => $sequence->id]);
        DB::table('teacher_subject_assignments')->insert(['branch_id' => $this->branch->id, 'user_id' => $this->teacher->id, 'class_section_id' => $this->class->id, 'subject_id' => $maths->id, 'academic_session_id' => $this->year->id, 'created_at' => now(), 'updated_at' => now()]);
        MarksEntryDeadline::create(['branch_id' => $this->branch->id, 'academic_session_id' => $this->year->id, 'sequence_id' => $sequence->id, 'closes_on' => '2026-10-23', 'set_by' => $this->admin->id]);
        $this->teacher->update(['phone' => '677000555']);
        $so = fn () => WhatsAppMessage::where('kind', 'deadline')->count();

        $this->travelTo(Carbon::parse('2026-10-20 09:00'));
        $this->day();
        $this->assertSame(0, $so()); // has not agreed

        $this->yes($this->teacher);
        foreach (['2026-10-19' => 0, '2026-10-20' => 1, '2026-10-21' => 1, '2026-10-22' => 2, '2026-10-23' => 2] as $day => $times) {
            $this->travelTo(Carbon::parse($day.' 09:00'));
            $this->day();
            $this->assertSame($times, $so(), $day);
        }
        $m = WhatsAppMessage::first();
        $this->assertStringContainsString('1 sheet (Form 1A Maths)', $m->body);
        $this->assertStringContainsString('23/10/2026', $m->body);

        // Sent in before the message left.
        MarksSubmission::create(['branch_id' => $this->branch->id, 'class_section_id' => $this->class->id, 'academic_session_id' => $this->year->id, 'subject_id' => $maths->id, 'sequence_id' => $sequence->id, 'teacher_id' => $this->teacher->id, 'status' => 'submitted', 'marks_entered' => 2]);
        app()->forgetScopedInstances();
        $this->run_();
        $this->assertSame([], $this->messages());
    }

    /* --------------------------------------------------- when Meta says no */

    public function test_what_a_refusal_means_for_the_others(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $a = $this->late($this->bih, $this->grace);
        $b = $this->late($this->tom, $this->paul);

        // No bank card: all stop after the first try, and both stay in the line.
        $this->meta = [400, ['code' => 131042, 'message' => 'Payment issue']];
        $this->assertStringContainsString('bank card', (string) $this->run_()['why']);
        $this->run_();
        $this->assertCount(1, $this->messages());
        $this->assertSame(['waiting', 'waiting', 0], [$a->fresh()->status, $b->fresh()->status, $a->fresh()->tries]);
        $this->actingAs($this->admin)->get(route('admin.whatsapp.index'))->assertOk()->assertSee('Sending has stopped.');

        // Put right and checked: both go.
        $this->meta = null;
        $this->allApproved();
        $this->assertTrue((new Meta)->check()['ok']);
        $this->assertSame(2, $this->run_()['sent']);
        $this->assertNull($a->fresh()->error);
    }

    public function test_busy_unreachable_and_silent(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $m = $this->late($this->bih, $this->grace);

        $this->meta = [429, ['code' => 130429, 'message' => 'Rate limit']];
        $this->run_();
        $this->assertSame(['waiting', 1], [$m->fresh()->status, $m->fresh()->tries]);
        $this->meta = new ConnectionException('cURL error 7: Failed to connect');
        $this->assertCount(1, $this->messages());
        $this->run_();
        $this->assertCount(1, $this->messages()); // not before five minutes are over
        $this->travel(6)->minutes();
        $this->run_();
        $this->assertSame(['waiting', 2], [$m->fresh()->status, $m->fresh()->tries]);

        // No answer came: it may have gone, so it never goes again by itself.
        $this->meta = new ConnectionException('cURL error 28: Operation timed out after 25000 milliseconds with 0 bytes received');
        $this->travel(21)->minutes();
        $this->run_();
        $this->assertSame('unsure', $m->fresh()->status);
        $this->meta = null;
        $this->travel(2)->hours();
        $this->assertSame(0, $this->run_()['sent']);

        // The power went while one was being sent.
        $m->fresh()->update(['status' => 'sending']);
        $this->travel(11)->minutes();
        $this->run_();
        $this->assertSame('unsure', $m->fresh()->status);
    }

    public function test_one_who_cannot_be_reached_and_a_text_that_was_paused(): void
    {
        $this->connect(['fee_late' => 'auto', 'paid' => 'auto']);
        $a = $this->late($this->bih, $this->grace);
        $b = $this->late($this->tom, $this->paul);
        $this->meta = [400, ['code' => 131026, 'message' => 'Undeliverable']];
        $this->assertSame(2, $this->run_()['failed']);
        $this->assertStringContainsString('does not have WhatsApp', $a->fresh()->error);
        $this->assertNull(WhatsAppAccount::current()->problem_code);

        $b->fresh()->update(['status' => 'waiting', 'tries' => 0]);
        $this->meta = [400, ['code' => 132015, 'message' => 'Paused']];
        $this->run_();
        $account = WhatsAppAccount::current();
        $this->assertFalse($account->approved('fee_late', 'en'));
        $this->assertTrue($account->uses('paid'));
        $this->assertSame(['stop', 'person'], [Meta::what('100', 33), Meta::what('100')]);
    }

    public function test_waiting_too_long_or_over_the_daily_limit(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $a = $this->late($this->bih, $this->grace);
        $b = $this->late($this->tom, $this->paul);
        WhatsAppAccount::current()->forceFill(['limit_tier' => 'TIER_1'])->save();
        $r = $this->run_();
        $this->assertSame([1, 1], [$r['sent'], $r['left']]);
        $this->assertStringContainsString('tomorrow', $r['why']);

        $this->travel(4)->days();
        $this->run_();
        $this->assertSame('skipped', $b->fresh()->status);
        foreach (['TIER_2K' => 2000, 'TIER_10K' => 10000, 'TIER_UNLIMITED' => PHP_INT_MAX, null => 250] as $tier => $limit) {
            $this->assertSame($limit, (new WhatsAppAccount(['limit_tier' => $tier]))->dailyLimit());
        }
    }

    /* -------------------------------------------------- what comes back in */

    public function test_meta_must_show_who_it_is(): void
    {
        $account = $this->connect();
        $this->hook(['messages' => [['id' => 'w1', 'from' => '237677000111', 'type' => 'text', 'text' => ['body' => 'STOP']]]], 'messages', 'wrong')->assertForbidden();
        $this->post(route('whatsapp.webhook.receive'), [])->assertForbidden();
        $this->assertSame(0, WhatsAppMessage::count());

        $word = $account->fresh()->verify_token;
        $this->get(route('whatsapp.webhook').'?hub.mode=subscribe&hub.verify_token='.$word.'&hub.challenge=12345')->assertOk()->assertSee('12345');
        $this->get(route('whatsapp.webhook').'?hub.mode=subscribe&hub.verify_token=guess&hub.challenge=12345')->assertForbidden();
        $this->get(route('whatsapp.webhook').'?hub.mode=subscribe&hub.verify_token=&hub.challenge=12345')->assertForbidden();
    }

    public function test_stop_counts_at_once_and_start_brings_them_back(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $m = $this->late($this->bih, $this->grace);
        $this->writes('237677000111', ' stop. ', 'w1');
        $answer = WhatsAppConsent::of($this->grace);
        $this->assertSame([false, 'reply'], [$answer->agreed, $answer->how]);
        $this->assertSame('skipped', $m->fresh()->status);
        $this->assertNotNull(WhatsAppMessage::where('kind', 'stop')->sole()->seen_at);
        $this->assertSame('text', $this->messages()[0]->data()['type']);

        // The same news twice changes nothing.
        $this->writes('237677000111', 'STOP', 'w1');
        $this->assertCount(1, $this->messages());

        $this->writes('237677000111', 'start', 'w2');
        $this->assertTrue(WhatsAppConsent::of($this->grace)->agreed);

        // START opens nothing for somebody who said no on the page.
        WhatsAppConsent::answer($this->paul, false, 'portal');
        $this->writes('237677000222', 'YES', 'w3');
        $this->assertFalse(WhatsAppConsent::of($this->paul)->agreed);
    }

    public function test_a_real_answer_waits_for_the_office_and_is_answered_once(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $this->late($this->bih, $this->grace);
        $this->run_();
        $this->writes('237677000111', 'I already paid at the bank', 'w1');
        $this->writes('237699888777', 'Who is this?', 'w2');
        $this->hook(['messages' => [['id' => 'w3', 'from' => '237677000111', 'type' => 'reaction']]])->assertOk();
        [$theirs, $stranger] = WhatsAppMessage::where('direction', 'in')->orderBy('id')->get()->all();
        $this->assertSame(['Mami Grace', ''], [$theirs->personName(), $stranger->personName()]);

        $items = collect(app(StaffActivity::class)->items($this->admin))->pluck('key')->implode(' ');
        $this->assertStringContainsString('whatsapp', $items);

        $this->actingAs($this->admin)->get(route('admin.whatsapp.index'))->assertOk()->assertSee('I already paid at the bank')->assertSee('Mami Grace');
        $before = count($this->messages());
        $this->post(route('admin.whatsapp.reply', $theirs), ['text' => 'Please bring the slip.'])->assertSessionHas('success');
        $this->post(route('admin.whatsapp.reply', $theirs), ['text' => 'Again'])->assertSessionHas('error');
        $this->assertCount($before + 1, $this->messages());
        $last = $this->messages()[$before]->data();
        $this->assertSame(['237677000111', 'Please bring the slip.'], [$last['to'], $last['text']['body']]);

        $this->travel(25)->hours();
        $this->post(route('admin.whatsapp.reply', $stranger), ['text' => 'Late'])->assertSessionHas('error');
        $this->assertNull($stranger->fresh()->seen_at);
        $this->post(route('admin.whatsapp.seen', $stranger))->assertRedirect();
        $this->assertNotNull($stranger->fresh()->seen_at);
    }

    public function test_what_became_of_a_message_goes_forward_only(): void
    {
        $this->connect(['fee_late' => 'auto']);
        $m = $this->late($this->bih, $this->grace);
        $this->run_();
        $say = fn (string $status, array $more = []) => $this->hook(['statuses' => [$more + ['id' => $m->fresh()->wamid, 'status' => $status, 'timestamp' => (string) now()->timestamp]]])->assertOk();
        $say('read');
        $say('delivered');
        $say('failed', ['errors' => [['code' => 131026]]]);
        $this->assertSame('read', $m->fresh()->status);
        $this->assertNotNull($m->fresh()->delivered_at);

        $other = $this->late($this->tom, $this->paul);
        $this->run_();
        $this->hook(['statuses' => [['id' => $other->fresh()->wamid, 'status' => 'failed', 'errors' => [['code' => 131026]]]]])->assertOk();
        $this->assertSame('failed', $other->fresh()->status);

        $this->hook(['message_template_name' => Texts::name('results'), 'message_template_language' => 'en', 'event' => 'REJECTED', 'reason' => 'INVALID_FORMAT'], 'message_template_status_update')->assertOk();
        $this->assertFalse(WhatsAppAccount::current()->approved('results', 'en'));
        $this->assertSame('INVALID_FORMAT', WhatsAppAccount::current()->template('results', 'en')['reason']);
        $this->assertSame('fr', WhatsAppAccount::current()->languageFor('results', 'en'));
    }

    /* --------------------------------------------------- asking the people */

    public function test_parents_are_asked_on_their_page_and_may_change_their_mind(): void
    {
        $this->actingAs($this->grace, 'guardians');
        $this->get(route('parent.dashboard'))->assertOk()->assertDontSee('write to you on WhatsApp');
        $this->post(route('parent.whatsapp'), ['wa_answer' => 'yes', 'wa_number' => '677000111'])->assertNotFound();

        WhatsAppAccount::current()->update(['settings' => ['ask' => true]]);
        $this->get(route('parent.dashboard'))->assertOk()->assertSee('May Hilltop School write to you on WhatsApp?')->assertSee(WhatsAppNumber::show('237677000111'));
        $this->post(route('parent.whatsapp'), ['wa_answer' => 'yes', 'wa_number' => '233 1 2', 'wa_language' => 'fr'])->assertSessionHasErrors('wa_number');
        $this->post(route('parent.whatsapp'), ['wa_answer' => 'yes', 'wa_number' => '699 12 34 56', 'wa_language' => 'fr'])->assertSessionHas('success');
        $answer = WhatsAppConsent::of($this->grace);
        $this->assertSame([true, '237699123456', 'fr', 'portal'], [$answer->agreed, $answer->number, $answer->language, $answer->how]);
        $this->get(route('parent.dashboard'))->assertDontSee('May Hilltop School write to you');
        $this->get(route('parent.password'))->assertOk()->assertSee('Stop the messages');
        $this->post(route('parent.whatsapp'), ['wa_answer' => 'no'])->assertSessionHas('success');
        $this->assertFalse(WhatsAppConsent::of($this->grace)->agreed);
    }

    public function test_applicants_and_staff_are_asked_too(): void
    {
        WhatsAppAccount::current()->update(['settings' => ['ask' => true]]);
        $applicant = Applicant::create(['first_name' => 'Ann', 'last_name' => 'Applicant', 'email' => 'ann@example.test', 'password' => 'password', 'phone' => '677000444']);
        // Nothing to write about yet: not asked.
        $this->actingAs($applicant, 'applicant')->get(route('apply.dashboard'))->assertOk()->assertDontSee('write to you on WhatsApp?');
        $this->applies($applicant);
        $this->get(route('apply.dashboard'))->assertOk()->assertSee('write to you on WhatsApp?');
        $this->post(route('apply.whatsapp'), ['wa_answer' => 'yes', 'wa_number' => '677000444'])->assertSessionHas('success');
        $this->assertTrue(WhatsAppConsent::of($applicant)->agreed);

        $this->actingAs($this->teacher, 'web')->get(route('account.show'))->assertOk()->assertSee('marks deadline is near');
        $this->post(route('account.whatsapp'), ['wa_answer' => 'yes', 'wa_number' => '677000555'])->assertSessionHas('success');
        $this->assertTrue(WhatsAppConsent::of($this->teacher)->agreed);
        $this->assertNull(WhatsAppConsent::of($this->admin));
    }

    public function test_the_desk_writes_down_what_parents_said(): void
    {
        WhatsAppAccount::current()->update(['settings' => ['ask' => true]]);
        $bad = $this->parentOf($this->pupil('Eve', 'MAIN0003'), 'Mami Eve', '233 40 50 60');
        $this->actingAs($this->admin)->get(route('admin.whatsapp.families'))->assertOk()->assertSee('Mami Grace')->assertSee('Papa Paul');
        $this->get(route('admin.parent-portal.show', $this->grace))->assertOk()->assertSee('They said yes');

        $all = ['people' => [$this->grace->id, $this->paul->id, $bad->id], 'answer' => 'yes'];
        $this->post(route('admin.whatsapp.families.record'), $all)->assertSessionHasErrors('heard');
        $this->post(route('admin.whatsapp.families.record'), $all + ['heard' => 1, 'numbers' => [$this->grace->id => '237600000000']])->assertSessionHas('success');
        $answer = WhatsAppConsent::of($this->grace);
        // A number that is not theirs is not taken.
        $this->assertSame([true, '237677000111', 'office', $this->admin->id], [$answer->agreed, $answer->number, $answer->how, $answer->recorded_by]);
        $this->assertNull(WhatsAppConsent::of($bad));
        $this->assertStringContainsString('Mami Eve', session('error'));

        $this->get(route('admin.whatsapp.families', ['show' => 'yes', 'q' => 'grace', 'class' => $this->class->id]))->assertOk()->assertSee('Mami Grace')->assertDontSee('Papa Paul');
        $this->get(route('admin.whatsapp.families', ['show' => 'all', 'q' => 'Bih Pup']))->assertOk()->assertSee('Mami Grace')->assertDontSee('Papa Paul');
        $this->get(route('admin.whatsapp.index', ['q' => 'Grace', 'show' => 'problems']))->assertOk();
    }

    public function test_the_answer_follows_a_corrected_phone_and_a_merged_record(): void
    {
        $this->yes($this->grace);
        $this->grace->update(['guardian_phone' => '699000111', 'emergency_contact_phone' => '699000111']);
        $this->assertSame('237699000111', WhatsAppConsent::of($this->grace)->number);

        // One they typed themselves stays.
        $this->yes($this->paul, '237655444333');
        $this->paul->update(['guardian_phone' => '699000222']);
        $this->assertSame('237655444333', WhatsAppConsent::of($this->paul)->number);

        $this->actingAs($this->admin);
        $twin = $this->parentOf($this->pupil('Sam', 'MAIN0003'), 'Mami Grace', '699000111');
        $this->travel(1)->minutes();
        WhatsAppConsent::answer($twin, false, 'reply', '237699000111');
        app(GuardianMergeService::class)->merge($this->grace->fresh(), [$twin->id]);
        $this->assertFalse(WhatsAppConsent::of($this->grace)->agreed);
        $this->assertSame(0, WhatsAppConsent::where('person_id', $twin->id)->where('person_type', 'guardian')->count());
    }

    /* ---------------------------------------- one press, in one's own phone */

    private function window(string $kind, int $id, string $more = ''): array
    {
        return $this->getJson(route('admin.whatsapp-send.show', [$kind, $id]).$more)->assertOk()->json();
    }

    public function test_a_receipt_with_one_press(): void
    {
        $this->actingAs($this->admin);
        $this->fee($this->bih, 50000, '2026-10-01');
        $payment = $this->pay($this->bih, 20000, ['payer_name' => 'Uncle Ben', 'payer_phone' => '655000111']);
        $this->get(route('admin.payments.show', $payment))->assertOk()->assertSee('data-wa="receipt"', false)->assertSee('id="waBack"', false);
        $this->get(route('admin.collect-fees.receipt', $payment))->assertOk()->assertSee('data-wa="receipt"', false)->assertSee('id="waBack"', false);

        $d = $this->window('receipt', $payment->id);
        $this->assertSame(['237677000111', '237655000111'], collect($d['numbers'])->pluck('value')->sort()->reverse()->values()->all());
        $this->assertSame("*Hilltop School*\n\n", $d['head']);
        $this->assertContains('Hello Uncle Ben', collect($d['numbers'])->pluck('hello')->all());
        foreach (['we have received your payment', format_currency(20000), $payment->receipt_number, 'Left to pay: *'.format_currency(30000), $payment->verifyUrl()] as $said) {
            $this->assertStringContainsString($said, $d['rest']);
        }
        $this->assertStringContainsString('nous avons bien reçu', $this->window('receipt', $payment->id, '?language=fr')['rest']);
        $this->assertNull($d['before']);

        // Kept, so a colleague sees it was done; only for a phone of theirs.
        $this->postJson(route('admin.whatsapp-send.opened', ['receipt', $payment->id]), ['number' => '237600000000', 'text' => 'x'])->assertStatus(422);
        $this->postJson(route('admin.whatsapp-send.opened', ['receipt', $payment->id]), ['number' => '237677000111', 'text' => 'Hello', 'language' => 'en'])->assertOk();
        $m = WhatsAppMessage::sole();
        $this->assertSame(['opened', $this->grace->id, $this->admin->id], [$m->status, $m->person_id, $m->created_by]);
        $this->assertStringContainsString('Ada Staff', $this->window('receipt', $payment->id)['before']);

        app(PaymentReversalService::class)->reverse($payment, 'Typed on the wrong child');
        $this->assertNull($this->window('receipt', $payment->id)['rest']);
        $this->assertSame([], $this->calls);
    }

    public function test_a_reminder_with_one_press_covers_the_family_in_the_parents_language(): void
    {
        $this->actingAs($this->admin);
        $sam = $this->pupil('Sam', 'MAIN0003');
        $this->grace->students()->attach($sam->student_id, ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);
        $this->fee($this->bih, 50000, '2026-10-01');
        $fee = $this->fee($sam, 20000, '2026-12-01');
        $this->get(route('admin.fee-reports.defaulters'))->assertOk()->assertSee('data-wa="reminder"', false);
        $d = $this->window('reminder', $this->bih->student_id);
        foreach (['*Bih Pupil*', '*Sam Pupil*', format_currency(70000), 'was due on 01/10/2026', 'by 01/12/2026'] as $said) {
            $this->assertStringContainsString($said, $d['rest']);
        }
        $this->receiptSent($fee, $this->grace, 20000);
        $this->yes($this->grace, null, 'fr');
        $d = $this->window('reminder', $this->bih->student_id);
        $this->assertSame('fr', $d['language']);
        $this->assertStringStartsWith('Bonjour', $d['hello']);
        $this->assertCount(1, $d['warnings']);
        $this->assertNull($this->window('reminder', $this->tom->student_id)['rest']);
    }

    public function test_an_answer_and_an_invitation_whose_link_is_not_kept(): void
    {
        $this->actingAs($this->admin);
        $row = $this->receiptSent($this->fee($this->bih, 50000, '2026-10-01'), $this->grace, 50000);
        $this->assertNull($this->window('answer', $row->id)['rest']);
        $row->update(['status' => 'rejected', 'review_notes' => 'Wrong amount']);
        $this->assertStringContainsString('Reason: Wrong amount', $this->window('answer', $row->id)['rest']);
        $this->get(route('admin.parent-payments.show', $row))->assertOk()->assertSee('data-wa="answer"', false);

        $this->assertNull($this->window('invite', $this->grace->id)['rest']);
        $this->grace->forceFill(['invite_token' => 'SecretInviteWord123', 'invite_expires_at' => now()->addDays(7)])->save();
        $d = $this->window('invite', $this->grace->id);
        $this->assertStringContainsString('SecretInviteWord123', $d['rest']);
        $this->postJson(route('admin.whatsapp-send.opened', ['invite', $this->grace->id]), ['number' => '237677000111', 'text' => $d['head'].$d['hello'].$d['rest']])->assertOk();
        $this->assertStringNotContainsString('SecretInviteWord123', WhatsAppMessage::sole()->body);
    }

    public function test_who_may_send_what(): void
    {
        $this->fee($this->bih, 50000, '2026-10-01');
        $payment = $this->pay($this->bih, 20000);
        $list = WhatsAppBatch::create(['kind' => 'fee_late', 'about' => 'x', 'title' => 'x', 'status' => 'check']);
        $reply = WhatsAppMessage::create(['direction' => 'in', 'kind' => 'reply', 'number' => '237677000111', 'body' => 'x', 'status' => 'received']);
        foreach ([$this->teacher, $this->staff('Rita', 'staff')] as $user) {
            $this->actingAs($user);
            foreach (['admin.whatsapp.index' => [], 'admin.whatsapp.families' => [], 'admin.whatsapp.batch' => $list, 'admin.whatsapp-settings.show' => []] as $name => $with) {
                $this->get(route($name, $with))->assertForbidden();
            }
            foreach (['admin.whatsapp.let-go' => $list, 'admin.whatsapp.drop' => $list, 'admin.whatsapp.reply' => $reply, 'admin.whatsapp.seen' => $reply, 'admin.whatsapp.families.record' => [],
                'admin.whatsapp-settings.connect' => [], 'admin.whatsapp-settings.check' => [], 'admin.whatsapp-settings.disconnect' => []] as $name => $with) {
                $this->post(route($name, $with), [])->assertForbidden();
            }
            $this->put(route('admin.whatsapp-settings.save'), [])->assertForbidden();
        }
        $this->actingAs($this->teacher)->getJson(route('admin.whatsapp-send.show', ['receipt', $payment->id]))->assertForbidden();
        $this->actingAs($this->teacher)->getJson(route('admin.whatsapp-send.show', ['reminder', $this->bih->student_id]))->assertForbidden();
        $this->actingAs($this->admin)->getJson(route('admin.whatsapp-send.show', ['nonsense', 1]))->assertNotFound();
        $this->actingAs($this->staff('Abi', 'accountant'));
        $this->assertTrue(MessageWriter::allowed(auth()->user(), 'receipt'));
        $this->getJson(route('admin.whatsapp-send.show', ['receipt', $payment->id]))->assertOk();
    }

    /* ----------------------------------------------------------- practice */

    public function test_a_practice_system_does_everything_but_send(): void
    {
        config(['whatsapp.practice' => true]);
        WhatsAppAccount::current()->update(['enabled' => true, 'modes' => ['fee_late' => 'auto']]);
        $m = $this->late($this->bih, $this->grace);
        $this->assertSame(1, $this->run_()['sent']);
        $this->assertStringContainsString('nothing was really sent', $m->fresh()->error);
        $this->assertFalse((new Meta)->sendText('237677000111', 'x')['ok']);
        $this->assertSame([], $this->calls);
        $this->actingAs($this->admin);
        $this->assertTrue($this->window('reminder', $this->bih->student_id)['practice']);
        foreach (['admin.whatsapp.index', 'admin.whatsapp.families', 'admin.whatsapp-settings.show'] as $page) {
            $this->get(route($page))->assertOk();
        }
    }

    /** Every page in French, as the coverage of the word list cannot see a page that breaks. */
    public function test_the_pages_open_in_french(): void
    {
        $this->connect(['fee_late' => 'check'], ['ask' => true]);
        $this->late($this->bih, $this->grace);
        $this->actingAs($this->admin)->withSession(['locale' => 'fr']);
        foreach ([route('admin.whatsapp.index'), route('admin.whatsapp.batch', WhatsAppBatch::sole()), route('admin.whatsapp.families'), route('admin.whatsapp-settings.show'), route('admin.parent-portal.show', $this->grace)] as $page) {
            $this->get($page)->assertOk();
        }
        $this->get(route('admin.whatsapp.index'))->assertSee('Listes à vérifier');
    }

    public function test_a_tick_on_the_registration_form_is_an_answer(): void
    {
        $this->actingAs($this->admin)->get(route('admin.students.create'))->assertOk()->assertDontSee('whatsapp_agreed');
        WhatsAppAccount::current()->update(['settings' => ['ask' => true]]);
        $this->get(route('admin.students.create'))->assertOk()->assertSee('whatsapp_agreed');

        $batch = Batch::create(['branch_id' => $this->branch->id, 'name' => '2026', 'shortcode' => '26', 'is_active' => true]);
        $form = ['batch_id' => $batch->id, 'admission_date' => '2026-10-13', 'form_id' => $this->class->form_id, 'class_section_id' => $this->class->id, 'term_id' => $this->term->id, 'residence_type' => 'day',
            'date_of_birth' => '2013-03-01', 'gender' => 'male', 'emergency_contact_name' => 'Aunt', 'emergency_contact_phone' => '670000000'];
        $this->post(route('admin.students.store'), $form + ['first_name' => 'Eno', 'last_name' => 'TABI', 'mother_name' => 'Mami Tabi', 'mother_phone' => '677 12 34 56', 'whatsapp_agreed' => '1'])->assertSessionHasNoErrors();
        $answer = WhatsAppConsent::sole();
        $this->assertSame([true, '237677123456', 'form', $this->admin->id], [$answer->agreed, $answer->number, $answer->how, $answer->recorded_by]);

        // Not ticked is no answer: they are asked on their page.
        $this->post(route('admin.students.store'), $form + ['first_name' => 'Fon', 'last_name' => 'NGWA', 'mother_name' => 'Mami Ngwa', 'mother_phone' => '677 99 34 56'])->assertSessionHasNoErrors();
        $this->assertSame(1, WhatsAppConsent::count());
    }
}
