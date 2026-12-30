<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\DefaultAccountMapping;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\FeeStructure;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\GradeScale;
use App\Models\IncomeCategory;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\Room;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Support\LevelContext;
use Illuminate\Support\Facades\DB;

/**
 * Answers the most useful question an incomplete system can be asked: what have
 * you not configured yet, and where do I go to fix it.
 *
 * Every check reports one of three verdicts. An ERROR means something is
 * actively broken — marks will not save, report cards will come out empty,
 * payments will not reach the ledger. A WARNING means the school can work but
 * something downstream will misbehave. Everything else is reported as healthy,
 * so the screen is also a statement of what IS set up.
 */
class ConfigurationHealthService
{
    private array $errors = [];
    private array $warnings = [];
    private array $healthy = [];

    /**
     * @return array{
     *     errors: array<int, array<string, mixed>>,
     *     warnings: array<int, array<string, mixed>>,
     *     healthy: array<int, array<string, mixed>>,
     *     summary: array<string, int>
     * }
     */
    public function report(): array
    {
        $this->errors = $this->warnings = $this->healthy = [];

        $this->checkBackup();
        $this->checkSession();
        $this->checkTerms();
        $this->checkSequences();
        $this->checkCurriculum();
        $this->checkGrading();
        $this->checkAdmissions();
        $this->checkEnrollments();
        $this->checkFees();
        $this->checkLedger();
        $this->checkInfrastructure();
        $this->checkComputer();

        return [
            'errors' => $this->errors,
            'warnings' => $this->warnings,
            'healthy' => $this->healthy,
            'summary' => [
                'errors' => count($this->errors),
                'warnings' => count($this->warnings),
                'healthy' => count($this->healthy),
            ],
        ];
    }

    // ---------------------------------------------------------------- checks

    /** Round 4 review, P1: a school learns that it has no backup before it needs one. */
    private function checkBackup(): void
    {
        $verdict = app(\App\Services\Backup\SchoolBackup::class)->verdict();
        if ($verdict['level'] === 'ok') {
            $this->ok('Backups', $verdict['title'], $verdict['message']);

            return;
        }
        // Only the super admin can open the screen.
        $super = (bool) auth()->user()?->isSuperAdmin();
        $this->{$verdict['level']}('Backups', $verdict['title'],
            $super ? $verdict['message'] : $verdict['message'].' '.__('Tell the super admin.'),
            $super ? 'admin.backups.index' : null, __('Open Backups'));
    }

    private function checkSession(): void
    {
        $current = AcademicSession::where('is_current', true)->get();

        if ($current->isEmpty()) {
            $this->error('Academic Year', __('No current academic year'), __('Nothing can be enrolled, marked or billed until one academic year is marked as current.'), 'admin.sessions.index', __('Manage Academic Years'));

            return;
        }

        if ($current->count() > 1) {
            $this->error('Academic Year', __('More than one current academic year'), __(':count academic years are marked as current, so which one a new record belongs to is undefined.', ['count' => $current->count()]), 'admin.sessions.index', __('Fix Academic Years'));

            return;
        }

        $this->ok('Academic Year', __('Current academic year set'), __(':name is the current academic year.', ['name' => $current->first()->name]));
    }

    private function checkTerms(): void
    {
        $terms = Term::count();

        if ($terms === 0) {
            $this->error('Terms', __('No terms configured'), __('Students are enrolled per term, so with no terms nobody can be enrolled at all.'), 'admin.terms.index', __('Set Up Terms'));

            return;
        }

        $this->ok('Terms', __('Terms configured'), __(':count term(s) configured.', ['count' => $terms]));

        if (Term::where('is_current', true)->count() !== 1) {
            $this->warn('Terms', __('No single current term'), __('Marks entry, bulk upload and enrollment all default to the current term. Exactly one term should be marked current.'), 'admin.terms.index', __('Fix Terms'));
        }
    }

    private function checkSequences(): void
    {
        $sequences = Sequence::count();

        if ($sequences === 0) {
            $this->error('Sequences', __('No sequences configured'), __('Marks are entered against a sequence. Without any, no marks can be recorded.'), 'admin.sequences.index', __('Set Up Sequences'));

            return;
        }

        // form_sequence is what actually decides which sequences count toward a
        // form's term average. Sequences that exist but are mapped to no form
        // are invisible to the calculation.
        $mapped = DB::table('form_sequence')->count();

        if ($mapped === 0) {
            $this->error('Sequences', __('No sequences assigned to any class'), __('Sequences exist but none is mapped to a form and term, so every term average is computed over nothing.'), 'admin.sequence-enrollments.index', __('Assign Sequences'));
        } else {
            $this->ok('Sequences', __('Sequences assigned'), __(':count sequence assignment(s) across forms and terms.', ['count' => $mapped]));
        }

        // The usual way in Cameroon, said so that a school that meant
        // otherwise sees it. It was a warning no school could be rid of.
        if ($sequences > 1 && Sequence::distinct()->pluck('weight')->count() === 1) {
            $this->ok('Sequences', __('Every sequence counts the same'), __('The term average is the plain average of its sequences. To make one count for more, change its weight under Exam Sequences.'));
        }
    }

    private function checkCurriculum(): void
    {
        // A primary school is not told its secondary classes lack subjects:
        // classes at a level the school does not run are someone else's
        // problem (the out-of-scope screen's), not a configuration gap.
        $forms = Form::where('is_active', true)->whereIn('school_level', LevelContext::options())->get();

        if ($forms->isEmpty()) {
            $this->error('Curriculum', __('No active classes'), __('No form or class level is active, so students have nowhere to be placed.'), 'admin.forms.index', __('Manage Classes'));

            return;
        }

        $withSubjects = DB::table('form_subject')->distinct()->pluck('form_id')->all();
        // The nursery is rated by competence and has no subjects to lack.
        $nursery = $forms->filter(fn (Form $form) => NurseryAssessmentService::isNursery($form));
        $missing = $forms->whereNotIn('id', $withSubjects)->whereNotIn('id', $nursery->pluck('id'));

        if ($nursery->isNotEmpty() && ! \App\Models\NurseryCompetence::exists()) {
            $this->warn('Curriculum', __('The nursery has no competences to rate'), __(':names are rated by competence. Load the standard list, then change it to match what the school teaches.', ['names' => $nursery->pluck('name')->join(', ')]), 'admin.nursery.competences.index', __('Open Nursery Competences'));
        }

        if ($missing->isNotEmpty()) {
            // The subject list drives registration, marks entry and the report
            // card's subject universe all at once.
            $this->error('Curriculum', __(':count class(es) have no subjects', ['count' => $missing->count()]), __('No subjects are assigned to :names. Students there cannot be given marks and their report cards will be empty.', ['names' => $missing->pluck('name')->join(', ')]), 'admin.subjects.index', __('Assign Subjects'));
        } else {
            $this->ok('Curriculum', __('Every class has subjects'), __('All :count active class(es) have a subject list.', ['count' => $forms->count()]));
        }

        $withSections = ClassSection::where('is_active', true)->distinct()->pluck('form_id')->all();
        $noSections = $forms->whereNotIn('id', $withSections);

        if ($noSections->isNotEmpty()) {
            $this->warn('Curriculum', __(':count class(es) have no sections', ['count' => $noSections->count()]), __(':names have no active section, so no student can be enrolled into them.', ['names' => $noSections->pluck('name')->join(', ')]), 'admin.class-sections.index', __('Manage Sections'));
        }
    }

    private function checkGrading(): void
    {
        if (! SchoolSetting::current()) {
            $this->error('Grading', __('No school settings'), __('Pass mark, promotion threshold and maximum mark all come from school settings. Nothing that grades a student can work without them.'), 'admin.settings.index', __('Open Settings'));

            return;
        }

        $scale = GradeScale::orderBy('min_mark')->get();

        if ($scale->isEmpty()) {
            $this->error('Grading', __('No grade scale'), __('Marks cannot be converted into grades, so report cards will show scores with no letter grade.'), 'admin.settings.index', __('Set Up Grade Scale'));

            return;
        }

        $max = (float) (SchoolSetting::current()->max_mark ?? 20);
        $covered = $scale->contains(fn ($band) => (float) $band->min_mark <= 0)
            && $scale->contains(fn ($band) => (float) $band->max_mark >= $max);

        if (! $covered) {
            $this->warn('Grading', __('Grade scale does not cover every mark'), __('The scale does not span 0 to :max, so some scores will fall outside every band and get no grade.', ['max' => $max]), 'admin.settings.index', __('Fix Grade Scale'));
        } else {
            $this->ok('Grading', __('Grade scale configured'), __(':count grade band(s) covering 0 to :max.', ['count' => $scale->count(), 'max' => $max]));
        }
    }

    private function checkAdmissions(): void
    {
        // Every matricule is drawn from an intake batch, so the registration
        // form, the spreadsheet import and admissions all need one.
        if (\App\Models\Batch::where('is_active', true)->doesntExist()) {
            $this->error('Students', __('No intake batch'), __('No pupil can be registered, imported or admitted until an intake batch exists, such as the class of 2026.'), 'admin.batches.index', __('Add a Batch'));
        }
    }

    private function checkEnrollments(): void
    {
        // Pupils of the school who sit in no class: on no register, no bill.
        $unplaced = AcademicSession::current() ? Student::withoutPlace()->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'other_names']) : collect();
        if ($unplaced->isNotEmpty()) {
            $names = $unplaced->take(10)->map(fn ($s) => $s->full_name)->implode(', ').($unplaced->count() > 10 ? ', …' : '');
            $this->warn('Students', __(':count active pupil(s) are in no class', ['count' => $unplaced->count()]),
                __('On no register and not billed: :names. Put each one in a class, or record that they have left.', ['names' => $names]),
                'admin.students.index', __('Find Them'), ['class_section_id' => 'none']);
        }

        $active = StudentEnrollment::where('status', 'active')
            ->whereHas('classSection.form', fn ($q) => $q->whereIn('school_level', LevelContext::options()));

        if ((clone $active)->count() === 0) {
            return;
        }

        // Both of these make a student invisible to the screens that are
        // supposed to serve them, while everything still looks fine on the
        // student list.
        $noTerm = (clone $active)->whereNull('term_id')->count();

        if ($noTerm > 0) {
            $this->error('Students', __(':count enrollment(s) have no term', ['count' => $noTerm]), __('These students will not appear in marks entry or on any report card, because both look up students by term.'), 'admin.students.index', __('Review Students'));
        }

        // The nursery is rated on learning areas, not registered for subjects.
        $noSubjects = (clone $active)->whereDoesntHave('studentSubjects')
            ->whereHas('classSection.form', fn ($q) => $q->where('level', '!=', 'nursery'))->count();

        if ($noSubjects > 0) {
            $this->error('Students', __(':count student(s) are registered for no subjects', ['count' => $noSubjects]), __('Report cards take the registered subject list as the subject universe, so these students will receive an empty report card.'), 'admin.subject-enrollments.index', __('Register Subjects'));
        }

        if ($noTerm === 0 && $noSubjects === 0) {
            $this->ok('Students', __('Enrollments are complete'), __('Every active enrollment has a term and a registered subject list.'));
        }
    }

    private function checkFees(): void
    {
        if (FeeCategory::count() === 0) {
            $this->warn('Fees', __('No fee categories'), __('Nothing can be billed until at least one fee category exists.'), 'admin.fee-categories.index', __('Add Fee Categories'));

            return;
        }

        $session = AcademicSession::current();

        if ($session && FeeStructure::where('academic_session_id', $session->id)->count() === 0) {
            $this->warn('Fees', __('No fee structure for the current year'), __('Fee categories exist but none is priced for :name, so no student can be billed.', ['name' => $session->name]), 'admin.fee-structures.index', __('Set Fee Amounts'));
        } elseif ($session) {
            $this->ok('Fees', __('Fee structure configured'), __('Fee categories are priced for :name.', ['name' => $session->name]));
        }

        // Pupils of this year enrolled and never billed: a failed billing or
        // a class priced after they joined (paxhitestbed round 4, point 3).
        if ($session) {
            $unbilled = StudentEnrollment::with('student')->onRoll($session->id)->where('status', '!=', 'completed')
                ->whereHas('classSection.form', fn ($q) => $q->whereIn('school_level', LevelContext::options()))
                ->whereDoesntHave('fees')->get();
            if ($unbilled->isNotEmpty()) {
                $names = $unbilled->take(10)->map(fn ($e) => $e->student?->full_name)->filter()->implode(', ').($unbilled->count() > 10 ? ', …' : '');
                $this->warn('Fees', __(':count pupil(s) this year have no fee at all', ['count' => $unbilled->count()]),
                    __('Enrolled for :year but never billed: :names. Price their class in Fee Structures; saving the structure bills the pupils already in it.', ['year' => $session->name, 'names' => $names]),
                    'admin.fee-structures.index', __('Set Fee Amounts'));
            }
        }

        // Changed class or residence, and nobody has said what the bill
        // becomes (paxhitestbed round 4, M2).
        $moved = StudentEnrollment::with('student')->billToReview()
            ->whereHas('classSection.form', fn ($q) => $q->whereIn('school_level', LevelContext::options()))->get();
        if ($moved->isNotEmpty()) {
            $names = $moved->take(10)->map(fn ($e) => $e->student?->full_name)->filter()->implode(', ').($moved->count() > 10 ? ', …' : '');
            $this->warn('Fees', __(':count bill(s) to review after a change of class or residence', ['count' => $moved->count()]),
                __('The class or residence changed and the bill did not: :names. Open each one and decide what the bill becomes.', ['names' => $names]),
                'admin.assignment-history.index', __('Review the Bills'));
        }

        if (PaymentAccount::active()->count() === 0) {
            $this->warn('Fees', __('No payment accounts'), __('Payments cannot be tied to a cash or bank account, so treasury balances will not move when money is received.'), 'admin.payment-account.index', __('Add Payment Accounts'));
        }
    }

    private function checkLedger(): void
    {
        if (ChartOfAccount::count() === 0) {
            $this->warn('Accounting', __('No chart of accounts'), __('Nothing can be posted to the general ledger until the chart of accounts is set up.'), 'admin.chart-of-accounts.index', __('Set Up Chart of Accounts'));

            return;
        }

        // By its dates, not "one is open": on 2 January last year is still
        // open and nothing recorded today is in any year's accounts.
        $today = FiscalYear::forDate(today()->toDateString());
        if (! $today) {
            $this->warn('Accounting', __('No fiscal year for today'), __('What is recorded today is in no year\'s accounts, statements or closing until its fiscal year exists.'), 'admin.fiscal-years.index', __('Manage Fiscal Years'));
        } elseif ($today->is_closed) {
            $this->warn('Accounting', __('The fiscal year of today is closed'), __(':year is closed, so nothing recorded today can be posted.', ['year' => $today->name]), 'admin.fiscal-years.index', __('Manage Fiscal Years'));
        }

        foreach ([[IncomeCategory::class, __('No kinds of income')], [ExpenseCategory::class, __('No kinds of expense')]] as [$model, $title]) {
            if (! $model::where('status', true)->exists()) {
                $this->warn('Accounting', $title, __('None can be recorded until there is at least one.'), 'admin.school-standard.index', __('Add the usual ones'));
            }
        }

        // Mappings are what turn a payment into a journal entry. Without them the
        // auto-posting service quietly gives up and the ledger stays empty while
        // the cashier keeps taking money.
        if (DefaultAccountMapping::count() === 0) {
            $verdict = Payment::count() > 0 ? 'error' : 'warn';
            $this->{$verdict}('Accounting', __('No account mappings'), __('Payments and expenses cannot be posted to the ledger without a mapping, so they are recorded but never reach the accounts.'), 'admin.account-mappings.index', __('Configure Mappings'));
        } else {
            $mapped = DefaultAccountMapping::where('mapping_type', 'fee_payment')->where('status', 'active')->whereNotNull('debit_account_id')->whereNotNull('credit_account_id')->pluck('category_id');
            $blank = FeeCategory::where('is_active', true)->whereNotIn('id', $mapped)->orderBy('name')->pluck('name');
            $blank->isEmpty()
                ? $this->ok('Accounting', __('Account mappings configured'), __(':count mapping(s) defined.', ['count' => DefaultAccountMapping::count()]))
                : $this->warn('Accounting', __('Some fees do not reach the accounts'), __('Money received for :names is recorded and waits on the Unmapped screen, because these fees have no ledger account.', ['names' => $blank->join(', ')]), 'admin.account-mappings.index', __('Configure Mappings'));
        }

        // A bank account posting to cash, or the other way round: the ledger's
        // till and bank are then both wrong, and nothing else says so.
        $wrong = PaymentAccount::active()->with(['accountType', 'ledgerAccount'])->get()
            ->filter(fn ($a) => \App\Support\MoneyPlace::wrongLedger($a->accountType, $a->ledgerAccount));
        if ($wrong->isNotEmpty()) {
            $this->warn('Accounting', __('An account is linked to the wrong ledger account'), __('Look at: :names. A bank account belongs to a bank account of the ledger (52), a cash box to a cash account (57).', [
                'names' => $wrong->map(fn ($a) => $a->title.' ('.$a->ledgerAccount->account_code.')')->implode(', '),
            ]), 'admin.payment-account.index', __('Open the Accounts'));
        }

        // Salaries with no tax at all are nearly always a set-up not finished.
        // Staff paid by the hour may have no rate of their own (the rate card
        // gives it); they count unless the school leaves them untaxed.
        $taxHourly = (bool) setting('payroll.tax_hourly_staff', true);
        if (\App\Models\User::where('is_active', true)->where(fn ($q) => $taxHourly
            ? $q->where('basic_salary', '>', 0)->orWhere('salary_type', 2)
            : $q->where('basic_salary', '>', 0)->where(fn ($s) => $s->whereNull('salary_type')->orWhere('salary_type', '!=', 2)))->exists()
            && ! \App\Models\TaxSetting::where('status', true)->exists()) {
            $this->warn('Accounting', __('No taxes on salaries'), __('Staff have a salary and no tax or CNPS contribution is set, so payslips hold nothing back. Enter the rates of this year\'s finance law.'), 'admin.tax-settings.index', __('Set the Taxes'));
        }
    }

    /** The computer the school runs on: the jobs of the day, and room on its disk. */
    private function checkComputer(): void
    {
        if (EdutrustPay\SchedulerPulse::state() === 'running') {
            $this->ok('Infrastructure', __('The jobs of the day run by themselves'), __('Backups, late fines, recurring entries and reminders are made on time.'));
        } else {
            $this->warn('Infrastructure', __('The jobs of the day are not running'), __('The daily backup, late fines, recurring entries and fee reminders wait for the task scheduler of the computer the school runs on. Ask the technician to set it up (README, Scheduler).'));
        }

        $free = @disk_free_space(storage_path());
        if ($free !== false && $free < 5 * 1024 ** 3) {
            $left = number_format($free / 1024 ** 3, 1, ',', ' ');
            $free < 1024 ** 3
                ? $this->error('Infrastructure', __('The disk is almost full'), __('Only :size GB is left where EduTrust runs. When it is full nothing can be saved and no backup made. Free some space today.', ['size' => $left]))
                : $this->warn('Infrastructure', __('The disk is filling up'), __(':size GB is left where EduTrust runs. Free some space before it is full: then nothing can be saved and no backup made.', ['size' => $left]));
        }
    }

    private function checkInfrastructure(): void
    {
        $this->checkSecretsNotServed();

        if ($why = \App\Support\SchoolMail::problem()) {
            $this->warn('E-mail', __('E-mail is not set up'), $why.' '.__('Until it is, links for parents are given by hand, and fee reminders and payslips by e-mail do not go out.'));
        } else {
            $this->ok('E-mail', __('E-mail is set up'), __('Invitations, fee reminders and payslips can be sent.'));
        }

        if (Room::where('is_active', true)->count() === 0) {
            $this->warn('Infrastructure', __('No rooms'), __('Timetables and exam schedules can still be built, but nothing can be assigned a room.'), 'admin.rooms.index', __('Add Rooms'));
        }
    }

    // ----------------------------------------------------------- collectors

    /**
     * The project's own files (.env, .git, the logs) must not answer over the
     * network. Asked the way anyone on the network could ask. Not under the
     * PHP built-in server, which serves public/ only and handles one request
     * at a time.
     */
    private function checkSecretsNotServed(): void
    {
        // Tests switch it on themselves, with the network faked.
        if (PHP_SAPI === 'cli-server' || ! config('edutrust.check_secret_exposure', ! app()->runningUnitTests())) {
            return;
        }
        $result = \App\Support\SecretExposure::check(request()->getSchemeAndHttpHost().request()->getBaseUrl());
        if ($result['exposed'] !== []) {
            $this->error('Security', __('Private files can be downloaded over the network'),
                __('Anyone on the network can download :files, which hold the database password and the application key. Put the .htaccess file that comes with EduTrust in the project folder, or point the web server at the public folder only (README, step 5), then change the database password.', ['files' => implode(', ', $result['exposed'])]));
        } elseif ($result['checked']) {
            $this->ok('Security', __('Private files are not served'), __('.env, .git and the logs do not answer over the network.'));
        }
    }

    private function error(string $category, string $title, string $message, ?string $route = null, ?string $action = null): void
    {
        $this->errors[] = $this->item($category, $title, $message, $route, $action);
    }

    private function warn(string $category, string $title, string $message, ?string $route = null, ?string $action = null, array $with = []): void
    {
        $this->warnings[] = $this->item($category, $title, $message, $route, $action, $with);
    }

    private function ok(string $category, string $title, string $message): void
    {
        $this->healthy[] = $this->item($category, $title, $message);
    }

    /** @return array<string, mixed> */
    private function item(string $category, string $title, string $message, ?string $route = null, ?string $action = null, array $with = []): array
    {
        return [
            'category' => __($category),
            'title' => $title,
            'message' => $message,
            // Routes are resolved here so a check naming one that has been
            // renamed shows a plain card instead of crashing the whole screen.
            'link' => $route && \Illuminate\Support\Facades\Route::has($route) ? route($route, $with) : null,
            'action' => $action,
        ];
    }
}
