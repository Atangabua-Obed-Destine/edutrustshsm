<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\ClassCouncil;
use App\Models\ClassCouncilEntry;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\JournalEntry;
use App\Models\MarksSubmission;
use App\Models\NurseryCompetence;
use App\Models\PaymentAccount;
use App\Models\Stream;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Subject;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Services\SchoolInstaller;
use App\Support\LevelContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A whole school year in each of the three kinds of school: nursery and
 * primary only, secondary and high school only, and one that runs both.
 *
 * From the set-up page to the next year's classes, through the real screens,
 * and every screen is opened once per level and per kind of person, so that
 * nothing breaks, and nobody is called by the wrong word, because of how a
 * school is made up.
 *
 * The usual run takes some classes, one subject and two people. With
 * SCHOOL_MODES_FULL=1: every class, three subjects and every kind of person
 * (about a quarter of an hour). SCHOOL_MODES_DUMP=<folder> keeps the pages.
 */
class SchoolModesTest extends TestCase
{
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    /** @var array<string, list<string>> short names of the classes, in order, by level */
    private array $classes = ['nursery_primary' => ['N3', 'C1', 'C6'], 'secondary' => ['F1', 'F3', 'F4', 'F5', 'LS', 'US']];

    /** @var list<string> */
    private array $taught = ['ENG'];

    /** @var list<string> */
    private array $people = ['head', 'teacher'];

    /** Years old at the start of the year, by class. */
    private const AGES = ['N1' => 3, 'N2' => 4, 'N3' => 5, 'C1' => 6, 'C2' => 7, 'C3' => 8, 'C4' => 9, 'C5' => 10, 'C6' => 11,
        'F1' => 12, 'F2' => 13, 'F3' => 14, 'F4' => 15, 'F5' => 16, 'LS' => 17, 'US' => 18];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Carbon::setTestNow('2026-09-08 09:00:00');
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        if (getenv('SCHOOL_MODES_FULL')) {
            $this->classes = ['nursery_primary' => ['N1', 'N2', 'N3', 'C1', 'C2', 'C3', 'C4', 'C5', 'C6'], 'secondary' => ['F1', 'F2', 'F3', 'F4', 'F5', 'LS', 'US']];
            $this->taught = ['ENG', 'MAT', 'FRE'];
            $this->people = ['head', 'accountant', 'receptionist', 'teacher', 'librarian'];
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function modes(): array
    {
        return [
            'nursery and primary only' => ['nursery_primary', ['nursery_primary']],
            'secondary and high school only' => ['secondary', ['secondary']],
            'both' => ['both', ['nursery_primary', 'secondary']],
        ];
    }

    /** @param  list<string>  $levels */
    #[DataProvider('modes')]
    public function test_a_whole_year(string $mode, array $levels): void
    {
        $this->install($mode);
        $this->openClasses($levels);
        $pupils = $this->registerPupils($levels);
        $this->takeMoney($pupils);

        foreach ([1 => '2026-10-20', 2 => '2027-02-10', 3 => '2027-05-20'] as $number => $day) {
            Carbon::setTestNow($day.' 09:00:00');
            $term = Term::where('term_number', $number)->sole();
            if ($number > 1) {
                $this->moveToTerm($term, $levels);
            }
            $this->keepRegisters($day);
            $this->markTerm($term, $levels);
            $this->reportTerm($term, $levels);
        }

        $this->parentsSee($pupils);
        $this->everyScreen($levels, 'at the end of the year');
        count($levels) > 1 && $this->eachPageInItsLevel($pupils);
        in_array('secondary', $levels, true) && $this->moveUpTheStream($pupils['F1']['weak']);
        $this->endTheYear($levels, $pupils);
        $this->everyScreen($levels, 'in the new year');
        $this->assertSame([], $this->found, "\n- ".implode("\n- ", array_unique($this->found))."\n");
    }

    /** @var list<string> what went wrong, said all at once */
    private array $found = [];

    private function check(bool $ok, string $what): void
    {
        $this->addToAssertionCount(1);
        if (! $ok) {
            $this->found[] = $what;
        }
    }

    // ── setting up ──────────────────────────

    private function install(string $mode): void
    {
        $token = app(SchoolInstaller::class)->issueToken();
        $this->post(route('install.store', $token), [
            'school_name' => 'Trial School', 'school_code' => 'TS', 'school_level_mode' => $mode, 'sections' => 'english',
            'start_with_standard' => '1', 'accounting_year' => 'school', 'first_name' => 'Ada', 'last_name' => 'Head',
            'email' => 'ada@trial.test', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->head = User::sole();
        $this->actingAs($this->head, 'web');

        $first = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->check(! str_contains($first, 'out-of-scope'), 'a new school is told of classes outside its level on its first screen');

        $this->post(route('admin.staff.store'), ['first_name' => 'Tom', 'last_name' => 'Teacher', 'email' => 'tom@trial.test', 'roles' => ['teacher'],
            'salary_type' => 1, 'basic_salary' => 100000, 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])->assertSessionHasNoErrors();
        $this->teacher = User::where('email', 'tom@trial.test')->sole();
        foreach (['accountant', 'receptionist', 'librarian'] as $role) {
            $this->post(route('admin.staff.store'), ['first_name' => ucfirst($role), 'last_name' => 'Staff', 'email' => $role.'@trial.test', 'roles' => [$role],
                'salary_type' => 1, 'basic_salary' => 100000, 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])->assertSessionHasNoErrors();
        }
        // Each has signed in and chosen a password of their own.
        User::query()->update(['must_change_password' => false]);
    }

    private function form(string $short): Form
    {
        return Form::where('short_name', $short)->sole();
    }

    private function section(string $short): ClassSection
    {
        return ClassSection::where('form_id', $this->form($short)->id)->orderBy('id')->firstOrFail();
    }

    /** @param  list<string>  $levels */
    private function openClasses(array $levels): void
    {
        $tuition = FeeCategory::where('code', 'TUI')->sole();
        foreach ($levels as $level) {
            LevelContext::set($level);
            $level === 'nursery_primary' && $this->post(route('admin.nursery.competences.seed'))->assertSessionHas('success');
            foreach ($this->classes[$level] as $short) {
                $form = $this->form($short);
                $science = $form->has_streams ? Stream::where('code', 'SCI')->sole() : null;
                // The Sixth Form class is one stream; Form 4 and 5 are mixed.
                $this->post(route('admin.class-sections.store'), ['form_id' => $form->id, 'section' => 'A', 'name' => $form->name.' A', 'max_students' => 40,
                    'class_teacher_id' => $this->teacher->id, 'stream_id' => $form->level === 'second_cycle' ? $science->id : null])->assertSessionHasNoErrors();

                if ($form->level !== 'nursery') {
                    $this->get(route('admin.subject-enrollments.configure', $form))->assertOk();
                    $taken = Subject::whereIn('code', $this->taught)->pluck('id')
                        ->map(fn ($id) => ['subject_id' => $id, 'coefficient' => $level === 'secondary' ? 2 : 1, 'type' => 'core'])->all();
                    foreach ($form->has_streams ? $form->streams->pluck('id')->all() : [null] as $stream) {
                        $this->postJson(route('admin.subject-enrollments.save', $form), ['stream_id' => $stream, 'subjects' => $taken])->assertOk();
                    }
                    $this->put(route('admin.teaching-assignments.update', $this->section($short)), ['class_teacher_id' => $this->teacher->id,
                        'subjects' => collect($taken)->mapWithKeys(fn ($t) => [$t['subject_id'] => $this->teacher->id])->all()])->assertSessionHasNoErrors();
                }
                $this->post(route('admin.fee-structures.store'), ['form_id' => $form->id, 'fees' => [['category_id' => $tuition->id, 'amount' => 90000]]])->assertSessionHasNoErrors();
            }
        }
    }

    /**
     * Two pupils in every class: Good passes, Weak does not.
     *
     * @param  list<string>  $levels
     * @return array<string, array{good: Student, weak: Student}>
     */
    private function registerPupils(array $levels): array
    {
        $pupils = [];
        $phone = 677000100;
        foreach ($levels as $level) {
            LevelContext::set($level);
            $this->get(route('admin.students.create'))->assertOk()->assertSee($this->form($this->classes[$level][0])->name);
            foreach ($this->classes[$level] as $short) {
                $form = $this->form($short);
                foreach (['Good', 'Weak'] as $first) {
                    $phone++;
                    $this->post(route('admin.students.store'), [
                        'batch_id' => Batch::sole()->id, 'admission_date' => '2026-09-07', 'form_id' => $form->id, 'class_section_id' => $this->section($short)->id,
                        'stream_id' => $form->has_streams ? Stream::where('code', 'SCI')->value('id') : null,
                        'term_id' => Term::where('term_number', 1)->value('id'), 'residence_type' => 'day', 'first_name' => $first, 'last_name' => 'Of'.$short,
                        'date_of_birth' => (2026 - self::AGES[$short]).'-03-10', 'gender' => 'female',
                        'emergency_contact_name' => 'Mami '.$short, 'emergency_contact_phone' => (string) $phone,
                        'mother_name' => 'Mami '.$first.$short, 'mother_phone' => (string) $phone,
                    ])->assertSessionHasNoErrors()->assertRedirect();
                    $pupils[$short][strtolower($first)] = Student::where('first_name', $first)->where('last_name', 'Of'.$short)->sole();
                }
                $place = $pupils[$short]['good']->enrollments()->sole();
                $this->check($place->studentSubjects()->count() === ($form->level === 'nursery' ? 0 : count($this->taught)), "$short: the pupil did not get the class's subjects");
                $this->check((float) $place->fees()->sum('net_amount') === 90000.0, "$short: the pupil was not billed");
            }
        }

        return $pupils;
    }

    private function takeMoney(array $pupils): void
    {
        foreach ($pupils as $short => $pair) {
            $fee = StudentFee::whereHas('enrollment', fn ($q) => $q->where('student_id', $pair['good']->id))->sole();
            $this->post(route('admin.collect-fees.store-payment'), ['student_fee_id' => $fee->id, 'amount' => 40000, 'payment_method' => 'cash',
                'payment_account_id' => PaymentAccount::sole()->id, 'payment_date' => '2026-09-08', 'payer_name' => 'Mami'])->assertSessionHasNoErrors()->assertSessionMissing('error');
            $this->check((float) $fee->fresh()->balance === 50000.0, "$short: the balance did not move");
        }
        $this->check(JournalEntry::where('is_posted', true)->count() === count($pupils), 'a fee did not reach the books');
        $this->assertEquals(40000 * count($pupils), (float) PaymentAccount::sole()->current_balance);
    }

    // ── the year ────────────────────────────

    private function moveToTerm(Term $term, array $levels): void
    {
        $this->patch(route('admin.terms.set-current', $term))->assertSessionMissing('error');
        foreach ($levels as $level) {
            LevelContext::set($level);
            foreach ($this->classes[$level] as $short) {
                $section = $this->section($short);
                $on = StudentEnrollment::where('class_section_id', $section->id)->onRoll()->get();
                $this->post(route('admin.group-enrol.enrol'), ['student_ids' => $on->pluck('student_id')->all(), 'target_session_id' => AcademicSession::current()->id,
                    'target_form_id' => $section->form_id, 'target_stream_id' => $on->first()->stream_id, 'target_section_id' => $section->id, 'target_term_id' => $term->id])
                    ->assertSessionHasNoErrors()->assertSessionHas('success');
            }
        }
    }

    private function keepRegisters(string $day): void
    {
        foreach (ClassSection::all() as $section) {
            $on = StudentEnrollment::where('class_section_id', $section->id)->onRoll()->pluck('id');
            $this->post(route('admin.attendance.store'), ['class_section_id' => $section->id, 'date' => $day,
                'attendance' => $on->mapWithKeys(fn ($id, $i) => [$id => ['status' => $i ? 'absent' : 'present']])->all()])->assertSessionHasNoErrors()->assertSessionMissing('error');
        }
    }

    private function markTerm(Term $term, array $levels): void
    {
        foreach ($levels as $level) {
            LevelContext::set($level);
            foreach ($this->classes[$level] as $short) {
                $form = $this->form($short);
                $section = $this->section($short);
                $on = StudentEnrollment::where('class_section_id', $section->id)->onRoll()->with('student')->get();

                if ($form->level === 'nursery') {
                    $all = NurseryCompetence::where(fn ($q) => $q->whereNull('form_id')->orWhere('form_id', $form->id))->pluck('id');
                    foreach ($on as $place) {
                        $this->get(route('admin.nursery.edit', [$place, $term]))->assertOk();
                        $this->post(route('admin.nursery.update', [$place, $term]), ['ratings' => $all->mapWithKeys(fn ($id) => [$id => 'acquired'])->all(),
                            'class_teacher_remark' => 'Settling in well.', 'then' => 'stay'])->assertSessionHas('success');
                    }

                    continue;
                }

                $sequences = DB::table('form_sequence')->where('form_id', $form->id)->where('term_id', $term->id)->pluck('sequence_id');
                $this->assertCount(2, $sequences, $short);
                foreach (Subject::whereIn('code', $this->taught)->pluck('id') as $subject) {
                    foreach ($sequences as $sequence) {
                        $this->post(route('admin.marks.save'), ['class_section_id' => $section->id, 'subject_id' => $subject, 'sequence_id' => $sequence,
                            'marks' => $on->map(fn ($e) => ['enrollment_id' => $e->id, 'score' => $e->student->first_name === 'Good' ? 15 : 7])->all()])
                            ->assertSessionHasNoErrors()->assertSessionMissing('error');
                        $sheet = MarksSubmission::where(['class_section_id' => $section->id, 'subject_id' => $subject, 'sequence_id' => $sequence, 'academic_session_id' => AcademicSession::current()->id])->sole();
                        $this->post(route('admin.marks.submit', $sheet))->assertSessionMissing('error');
                        $this->post(route('admin.marks.approve', $sheet))->assertSessionMissing('error');
                    }
                }
            }
        }
    }

    private function reportTerm(Term $term, array $levels): void
    {
        foreach ($levels as $level) {
            LevelContext::set($level);
            foreach ($this->classes[$level] as $short) {
                $form = $this->form($short);
                $section = $this->section($short);
                if ($form->level !== 'nursery') {
                    $this->post(route('admin.report-cards.generate'), ['class_section_id' => $section->id, 'term_id' => $term->id, 'form_id' => $form->id,
                        'academic_session_id' => AcademicSession::current()->id])->assertSessionMissing('error');
                }
                $this->post(route('admin.report-cards.publish'), ['class_section_id' => $section->id, 'term_id' => $term->id])->assertSessionHas('success');
                $results = TermResult::where('term_id', $term->id)->whereHas('enrollment', fn ($q) => $q->where('class_section_id', $section->id)->where('academic_session_id', AcademicSession::current()->id))->get();
                $this->check($results->count() === 2 && $results->every->is_published, "$short: a report card of term {$term->term_number} is missing");
                if ($form->level === 'nursery') {
                    $this->check($results->whereNotNull('term_average')->isEmpty(), "$short: a nursery child has an average");
                } else {
                    $this->check($results->pluck('term_average')->map(fn ($v) => (float) $v)->sort()->values()->all() === [7.0, 15.0], "$short: averages of term {$term->term_number}");
                }

                // The class council sits in every class.
                $this->post(route('admin.councils.store'), ['class_section_id' => $section->id, 'term_id' => $term->id])->assertSessionMissing('error');
                $entries = ClassCouncilEntry::whereHas('council', fn ($q) => $q->where('class_section_id', $section->id)->where('term_id', $term->id))->get();
                $this->check($entries->count() === 2, "$short: the council has not both pupils");
                if ($form->level === 'nursery') {
                    $this->check($entries->where('award', ClassCouncilEntry::WORK_WARNING)->isEmpty(), "$short: the council opens with a work warning for a nursery child");
                }
            }
        }
    }

    private function parentsSee(array $pupils): void
    {
        foreach ($pupils as $short => $pair) {
            $child = $pair['good'];
            $guardian = Guardian::findOrFail($child->guardian_id);
            $guardian->update(['portal_access' => true]);
            $this->actingAs($guardian, 'guardians');
            $card = TermResult::whereHas('enrollment', fn ($q) => $q->where('student_id', $child->id))->first();
            foreach ([route('parent.dashboard'), route('parent.student.show', $child), route('parent.report-cards.index', $child), route('parent.report-cards.show', [$child, $card]),
                route('parent.payments.index')] as $url) {
                $response = $this->get($url);
                $this->check($response->getStatusCode() === 200, "$short: the parent gets {$response->getStatusCode()} at $url");
                $this->sayTheRightWord($this->form($short)->school_level, $response->getContent(), "the parent in $short, ".parse_url($url, PHP_URL_PATH));
            }
            foreach (Route::getRoutes() as $route) {
                if (str_starts_with((string) $route->getName(), 'parent.student') && $route->parameterNames() === ['student'] && in_array('GET', $route->methods(), true)) {
                    $response = $this->get(route($route->getName(), $child));
                    $this->check($response->getStatusCode() === 200, "$short: the parent gets {$response->getStatusCode()} at ".$route->getName());
                    $this->sayTheRightWord($this->form($short)->school_level, $response->getContent(), "the parent in $short, ".$route->getName());
                }
            }
        }
        $this->actingAs($this->head, 'web');
    }

    /** @param  list<string>  $levels */
    private function endTheYear(array $levels, array $pupils): void
    {
        Carbon::setTestNow('2027-07-20 09:00:00');
        $this->post(route('admin.sessions.store'), ['name' => '2027/2028', 'start_date' => '2027-09-01', 'end_date' => '2028-07-31'])->assertSessionHasNoErrors();
        $next = AcademicSession::where('name', '2027/2028')->sole();
        $path = array_merge(...array_map(fn ($l) => $this->classes[$l], $levels));

        foreach ($path as $i => $short) {
            $form = $this->form($short);
            LevelContext::set($form->school_level);
            $section = $this->section($short);
            $page = $this->get(route('admin.promotion.index', ['class_section_id' => $section->id]))->assertOk();
            $up = isset($path[$i + 1]) ? $this->section($path[$i + 1]) : null;
            $rows = [];
            foreach ($page->viewData('students') as $e) {
                $good = $e->student->first_name === 'Good';
                if ($form->level === 'nursery') {
                    $this->check($e->is_eligible, "$short: a nursery child cannot be moved up ({$e->ineligible_reason})");
                } else {
                    $this->check($e->recommended_decision === ($good ? 'promote' : 'repeat'), "$short: {$e->student->first_name} is suggested {$e->recommended_decision}");
                }
                $rows[] = ['enrollment_id' => $e->id, 'action' => $good || $form->level === 'nursery' ? ($up ? 'promote' : 'graduate') : 'repeat', 'target_class_id' => $good || $form->level === 'nursery' ? $up?->id : null];
            }
            if ($up?->streamChoices() && ! $form->has_streams) {
                // The streams begin in Form 4: which one has to be said.
                $this->post(route('admin.promotion.process'), ['decisions' => $rows]);
                $this->check(str_contains((string) session('error'), 'no stream was chosen'), "$short: moved up into {$up->name} with no stream");
                session()->forget('error');
                $rows = array_map(fn ($r) => $r + ['stream_id' => Stream::where('code', 'SCI')->value('id')], array_filter($rows, fn ($r) => $r['action'] === 'promote'));
            }
            $response = $this->post(route('admin.promotion.process'), ['decisions' => $rows])->assertSessionHas('success');
            $this->check(! session()->has('error'), "$short: ".session('error'));
            session()->forget('error');

            $good = $pupils[$short]['good']->fresh();
            $place = $good->enrollments()->where('academic_session_id', $next->id)->first();
            if ($up) {
                $this->check($place?->class_section_id === $up->id, "$short: not in the next class");
                $this->check(! $place || $up->form->level === 'nursery' || $place->studentSubjects()->count() === count($this->taught), "$short: moved up with ".($place?->studentSubjects()->count()).' subjects into '.$up->name);
            } else {
                $this->check($good->status === 'graduated', "$short: did not graduate");
            }
        }

        Carbon::setTestNow('2027-09-06 09:00:00');
        $this->patch(route('admin.terms.set-current', Term::where('term_number', 1)->sole()));
        $response = $this->post(route('admin.sessions.activate', $next));
        $this->check(AcademicSession::current()->id === $next->id, 'the new year could not be opened: '.session('error'));
    }

    // ── every screen ────────────────────────

    /** @param  list<string>  $levels */
    private function everyScreen(array $levels, string $when): void
    {
        foreach ($levels as $level) {
            foreach ($this->people as $who) {
                $user = match ($who) {
                    'head' => $this->head,
                    'teacher' => $this->teacher,
                    default => User::where('email', $who.'@trial.test')->sole(),
                };
                foreach ($this->screens($level) as $name => $params) {
                    $this->actingAs($user->fresh(), 'web');
                    $this->withSession([LevelContext::SESSION_KEY => $level]);
                    $response = $this->get(route($name, $params));
                    $status = $response->getStatusCode();
                    $bad = $status >= 500 || ($who === 'head' && $status >= 400) || ($name !== 'admin.dashboard' && $response->isRedirect(route('account.show')));
                    $this->check(! $bad, "$when, $who in $level: $name gives $status".($bad ? ' '.($response->exception?->getMessage() ?? '') : ''));
                    if ($status === 200 && str_contains((string) $response->headers->get('Content-Type'), 'html') && $response->baseResponse instanceof \Illuminate\Http\Response) {
                        $this->sayTheRightWord($level, $response->getContent(), "$who in $level, $name");
                    }
                    if (($dir = getenv('SCHOOL_MODES_DUMP')) && $status === 200 && $response->baseResponse instanceof \Illuminate\Http\Response) {
                        $kind = str_contains((string) $response->headers->get('Content-Type'), 'pdf') ? 'pdf' : 'html';
                        $mode = \App\Models\SchoolSetting::current()->school_level_mode;
                        @mkdir("$dir/$mode/$level/$who", 0777, true);
                        file_put_contents("$dir/$mode/$level/$who/$name.$kind", $response->getContent());
                    }
                }
            }
        }
        $this->actingAs($this->head, 'web');
    }

    /** Pupils, and no streams or GCE, in nursery and primary; students in secondary. */
    private function sayTheRightWord(string $level, string $html, string $where): void
    {
        $text = html_entity_decode(strip_tags(preg_replace(['~<(script|style)\b.*?</\1>~s', '~<!--.*?-->~s', '~\b(?:placeholder|title|aria-label)="([^"]*)"~', '~>~'], ['', '', '>$1<i ', '> '], $html)));
        $wrong = $level === 'nursery_primary' ? '/\b(students?|the principal|vice principal|GCE O Level)\b/i' : '/\b(pupils?|head teacher)\b/i';
        // The roles, the levels to choose from and the posts are one list for the whole
        // school, and so are the books of a school that runs both.
        if (preg_match('/roles\.|settings\.index|designations|staff\.|out-of-scope|audit-log|activity-log/', $where)) {
            return;
        }
        if (count(LevelContext::options()) > 1) {
            // The standard Income & Expenditure sheet, as paxhitestbed names its lines.
            $text = str_replace(['Student Fees Receivable', 'Student Advances / Credits', 'Students / Customers', 'Other Pupil Fees', "Pupils' feeding", "Pupils' welfare"], '', $text);
        }
        preg_match_all('/.{0,60}'.substr($wrong, 1, -2).'.{0,40}/iu', preg_replace('/\s+/', ' ', $text), $found);
        foreach (array_slice(array_unique($found[0]), 0, 3) as $said) {
            $this->found[] = "$where says: ".trim($said);
        }
    }

    /** A student moved by the edit page into a class with streams is asked which, and follows it. */
    private function moveUpTheStream(Student $student): void
    {
        $place = $student->openEnrollment()->sole();
        $from = $place->class_section_id;
        $record = ['first_name' => 'Weak', 'last_name' => 'OfF1', 'date_of_birth' => '2014-03-10', 'gender' => 'female', 'status' => 'active',
            'emergency_contact_name' => 'Mami', 'emergency_contact_phone' => '677000999'];
        $this->put(route('admin.students.update', $student), $record + ['class_section_id' => $this->section('F4')->id])->assertSessionHasErrors('stream_id');
        $arts = Stream::where('code', 'ART')->value('id');
        $this->put(route('admin.students.update', $student), $record + ['class_section_id' => $this->section('F4')->id, 'stream_id' => $arts])->assertSessionHasNoErrors();
        $this->check($place->fresh()->stream_id === $arts && $place->studentSubjects()->count() === count($this->taught), 'the student moved to Form 4 has not the stream chosen');
        $this->put(route('admin.students.update', $student), $record + ['class_section_id' => $from])->assertSessionHasNoErrors();
        $this->check($place->fresh()->stream_id === null, 'the student back in Form 1 kept a stream');
        session()->forget(['errors', 'warning']);
    }

    /**
     * A school that runs both works in one level at a time. A page about one
     * child or class is in that child's level whatever the header says.
     */
    private function eachPageInItsLevel(array $pupils): void
    {
        foreach ([['C1', 'secondary', 'Edit Pupil'], ['F1', 'nursery_primary', 'Edit Student']] as [$short, $header, $title]) {
            $child = $pupils[$short]['good'];
            $place = $child->openEnrollment()->sole();
            $page = $this->withSession([LevelContext::SESSION_KEY => $header])->get(route('admin.students.edit', $child))->assertOk();
            $this->check($page->viewData('classSections')->contains('id', $place->class_section_id), "$short: their own class is not in the list of the edit page");
            $this->check(str_contains($page->getContent(), $title), "$short: the edit page does not say $title");
            $this->check(session(LevelContext::SESSION_KEY) === $header, "$short: opening a page changed the level in the header");
            $marks = $this->get(route('admin.class-list.index', ['class_section_id' => $place->class_section_id]))->assertOk();
            $this->sayTheRightWord($this->form($short)->school_level, $marks->getContent(), "the class list of $short");
        }

        // The nursery's own screens, opened from the menu with the other level in the header.
        $this->withSession([LevelContext::SESSION_KEY => 'secondary'])->get(route('admin.nursery.index'))->assertOk()->assertSee($this->section('N3')->name);
        $this->withSession([LevelContext::SESSION_KEY => 'nursery_primary'])->get(route('admin.streams.index'))->assertOk();

        // Another level chosen on a page about one class: the choice holds.
        $this->from(route('admin.class-list.index', ['class_section_id' => $this->section('C1')->id]))
            ->post(route('admin.level-context.switch'), ['school_level' => 'secondary'])->assertRedirect(route('admin.class-list.index'));
        $this->from(route('admin.students.edit', $pupils['C1']['good']))
            ->post(route('admin.level-context.switch'), ['school_level' => 'secondary'])->assertRedirect(route('admin.dashboard'));

        // A teacher of the primary school only opens on their own classes.
        $only = User::where('email', 'pam@trial.test')->first();
        if (! $only) {
            $this->post(route('admin.staff.store'), ['first_name' => 'Pam', 'last_name' => 'Primary', 'email' => 'pam@trial.test', 'roles' => ['teacher'],
                'salary_type' => 1, 'basic_salary' => 100000, 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])->assertSessionHasNoErrors();
            $only = User::where('email', 'pam@trial.test')->sole();
            $only->forceFill(['must_change_password' => false])->save();
        }
        foreach (['C1' => 'nursery_primary', 'F1' => 'secondary'] as $short => $level) {
            ClassSection::where('class_teacher_id', $only->id)->update(['class_teacher_id' => $this->teacher->id]);
            $this->section($short)->update(['class_teacher_id' => $only->id]);
            app()->forgetScopedInstances(); // as a new request does
            $this->actingAs($only->fresh(), 'web')->withSession([LevelContext::SESSION_KEY => null]);
            $page = $this->get(route('admin.attendance.index'))->assertOk();
            $this->check(str_contains($page->getContent(), $this->section($short)->name), "a teacher of $short only does not find the class");
            $this->check(! str_contains($page->getContent(), 'level-context'), "a teacher of $short only is asked for the level");
        }
        $this->section('F1')->update(['class_teacher_id' => $this->teacher->id]);
        $this->actingAs($this->head, 'web');
    }

    /** @return array<string, array<string, mixed>> every screen of the staff side, with a record of this level where it needs one */
    private function screens(string $level): array
    {
        $form = $this->form($level === 'secondary' ? 'F1' : 'C1');
        $section = $this->section($form->short_name);
        $place = StudentEnrollment::where('class_section_id', $section->id)->latest('id')->first();
        $result = TermResult::whereHas('enrollment', fn ($q) => $q->where('class_section_id', $section->id))->value('id');
        $ids = [
            'form' => $form->id, 'class_section' => $section->id, 'student' => $place?->student_id, 'enrollment' => $place?->id, 'termResult' => $result,
            'guardian' => $place?->student->guardian_id, 'council' => ClassCouncil::where('class_section_id', $section->id)->value('id'), 'term' => Term::value('id'),
            'studentFee' => StudentFee::where('student_enrollment_id', $place?->id)->value('id'), 'payment' => DB::table('payments')->whereIn('student_enrollment_id', StudentEnrollment::where('class_section_id', $section->id)->select('id'))->value('id'),
            'fee_structure' => DB::table('fee_structures')->where('form_id', $form->id)->value('id'), 'fee_category' => FeeCategory::value('id'),
            'subject' => Subject::where('school_level', $form->school_level)->value('id'), 'stream' => Stream::value('id'), 'sequence' => DB::table('sequences')->value('id'), 'batch' => Batch::value('id'), 'list' => \App\Models\WhatsAppBatch::value('id'),
            'staff' => $this->teacher->id, 'user' => $this->teacher->id, 'journal_entry' => JournalEntry::value('id'), 'payment_account' => PaymentAccount::value('id'),
            'fiscalYear' => DB::table('fiscal_years')->value('id'), 'role' => DB::table('roles')->value('id'), 'chart_of_account' => DB::table('chart_of_accounts')->value('id'),
            'auditLog' => DB::table('audit_logs')->value('id'),
        ];
        // Not screens, or refused here for a reason of their own.
        $leave = ['admin.keep-alive', 'admin.my-payslips.index', 'admin.collect-fees.receipts', 'admin.hourly-attendance.details', 'admin.my-payslips.pdf', 'admin.students.leaving-certificate', 'admin.documents.leaving-certificate', 'admin.students.returning',
            'admin.nursery.edit', 'admin.payroll.payslip', 'admin.supplier-payments.show', 'admin.supplier-payments.preview-void', 'admin.pta.payments.receipt', 'admin.bill-review.edit'];
        if (LevelContext::runsSecondary() && LevelContext::runsNurseryPrimary()) {
            $leave[] = 'admin.students.out-of-scope'; // no level is outside this school
        }
        if (! \App\Support\GceCentre::readable()) {
            // Outside GCE candidates: only at an approved centre, which this school is not.
            array_push($leave, 'admin.gce.external.index', 'admin.gce.external.create', 'admin.gce.external.show', 'admin.gce.external.edit');
        }
        if ($level !== 'secondary') {
            array_push($leave, 'admin.streams.index', 'admin.streams.create', 'admin.streams.edit', 'admin.subject-add-drop.index', 'admin.subject-add-drop.load');
        }

        $screens = [];
        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (! str_starts_with($name, 'admin.') || ! in_array('GET', $route->methods(), true) || in_array($name, $leave, true)
                || ($level !== 'secondary' && str_starts_with($name, 'admin.gce.')) || ($level === 'secondary' && str_starts_with($name, 'admin.nursery.'))) {
                continue;
            }
            $params = array_intersect_key($ids, array_flip($route->parameterNames()));
            if (count(array_filter($params)) === count($route->parameterNames())) {
                $screens[$name] = $params + match ($name) {
                    'admin.report-cards.index', 'admin.report-cards.remarks', 'admin.marks.index', 'admin.documents.marksheet', 'admin.documents.marksheet.pdf', 'admin.documents.marksheet.csv', 'admin.group-enrol.index', 'admin.attendance.index', 'admin.class-list.index', 'admin.class-list.csv', 'admin.timetable.class-schedule' => [
                        'academic_session_id' => AcademicSession::current()->id, 'form_id' => $form->id, 'class_section_id' => $section->id, 'term_id' => Term::value('id'), 'year_id' => AcademicSession::current()->id],
                    default => [],
                };
            }
        }

        return $screens;
    }
}
