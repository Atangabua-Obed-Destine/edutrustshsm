<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\AcademicSessionController;
use App\Http\Controllers\Admin\TermController;
use App\Http\Controllers\Admin\SchoolStandardController;
use App\Http\Controllers\Admin\SequenceController;
use App\Http\Controllers\Admin\FormController;
use App\Http\Controllers\Admin\StreamController;
use App\Http\Controllers\Admin\SubjectController;
use App\Http\Controllers\Admin\SubjectEnrollmentController;
use App\Http\Controllers\Admin\SequenceEnrollmentController;
use App\Http\Controllers\Admin\ClassCouncilController;
use App\Http\Controllers\Admin\ClassSectionController;
use App\Http\Controllers\Admin\StudentController;
use App\Http\Controllers\Admin\FeeStructureController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\RecurringEntryController;
use App\Http\Controllers\Admin\MarksController;
use App\Http\Controllers\Admin\NurseryAssessmentController;
use App\Http\Controllers\Admin\NurseryCompetenceController;
use App\Http\Controllers\Admin\ExamScheduleController;
use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\TimetableController;
use App\Http\Controllers\Admin\ReportCardController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\ConfigurationHealthController;
use App\Http\Controllers\Admin\GceCandidateController;
use App\Http\Controllers\Admin\GceCentreController;
use App\Http\Controllers\Admin\GceExternalCandidateController;
use App\Http\Controllers\Admin\GceMoneyController;
use App\Http\Controllers\Admin\GceSessionController;
use App\Http\Controllers\Admin\GceSubjectController;
use App\Http\Controllers\Admin\PrivateFileController;
use App\Http\Controllers\Admin\SchoolReportController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\StudentDocumentController;
use App\Http\Controllers\Admin\OutOfScopeController;
use App\Http\Controllers\Admin\StudentExitController;
use App\Http\Controllers\Admin\FeeCategoryController;
use App\Http\Controllers\Admin\FeeDiscountController;
use App\Http\Controllers\Admin\FeeReportController;
use App\Http\Controllers\Admin\FeeCollectionController;
use App\Http\Controllers\Admin\FeeQuickAssignController;
use App\Http\Controllers\Admin\FeeAssignmentHistoryController;
use App\Http\Controllers\Admin\BatchController;
use App\Http\Controllers\Admin\RoomController;
use App\Http\Controllers\Admin\BulkUploadController;
use App\Http\Controllers\Admin\PromotionController;
use App\Http\Controllers\Admin\ReportsController;
use App\Http\Controllers\Admin\SubjectAddDropController;
use App\Http\Controllers\Admin\ExamPublishingController;
use App\Http\Controllers\Admin\ExamReadinessController;
use App\Http\Controllers\Admin\GroupEnrolController;
use App\Http\Controllers\Admin\AdmissionController;
use App\Http\Controllers\Admin\IdCardController;
use App\Http\Controllers\Admin\PaymentPlanController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\LevelContextController;
use App\Http\Controllers\Admin\IncomeController;
use App\Http\Controllers\Admin\IncomeCategoryController;
use App\Http\Controllers\Admin\ExpenseController;
use App\Http\Controllers\Admin\ExpenseCategoryController;
use App\Http\Controllers\Admin\OutcomeController;
use App\Http\Controllers\Admin\PaymentAccountController;
use App\Http\Controllers\Admin\PaymentAccountTransferController;
use App\Http\Controllers\Admin\PaymentAccountReportController;
use App\Http\Controllers\Admin\BudgetController;
use App\Http\Controllers\Admin\DaybookController;
use App\Http\Controllers\Admin\BudgetAllocationController;
use App\Http\Controllers\Admin\BudgetDashboardController;
use App\Http\Controllers\Admin\BudgetLineController;
use App\Http\Controllers\Admin\BudgetSheetController;
use App\Http\Controllers\Admin\BudgetReportController;
use App\Http\Controllers\Admin\ChartOfAccountController;
use App\Http\Controllers\Admin\FiscalYearController;
use App\Http\Controllers\Admin\JournalEntryController;
use App\Http\Controllers\Admin\AccountMappingController;
use App\Http\Controllers\Admin\AccountingReportsController;
use App\Http\Controllers\Admin\FeeFineController;
use App\Http\Controllers\Admin\FixedAssetController;
use App\Http\Controllers\Admin\LeaveController;
use App\Http\Controllers\Admin\LeaveTypeController;
use App\Http\Controllers\Admin\StaffAttendanceController;
use App\Http\Controllers\Admin\StudentCreditController;
use App\Http\Controllers\Admin\StaffIdCardController;
use App\Http\Controllers\Admin\StaffNoteController;
use App\Http\Controllers\Admin\TaxRemittanceController;
use App\Http\Controllers\Admin\GeneralLedgerController;
use App\Http\Controllers\Admin\StaffController;
use App\Http\Controllers\Admin\DesignationController;
use App\Http\Controllers\Admin\WorkShiftTypeController;
use App\Http\Controllers\Admin\AllowanceTypeController;
use App\Http\Controllers\Admin\DeductionTypeController;
use App\Http\Controllers\Admin\TaxGroupController;
use App\Http\Controllers\Admin\EdutrustPayController;
use App\Http\Controllers\Admin\TaxSettingController;
use App\Http\Controllers\Admin\StaffTaxReportController;
use App\Http\Controllers\Admin\PayrollController;
use App\Http\Controllers\Apply\ApplicantAuthController;
use App\Http\Controllers\Apply\ApplicationController;
use App\Http\Controllers\ParentPortal\ParentAuthController;
use App\Http\Controllers\ParentPortal\ParentDashboardController;
use App\Http\Controllers\ParentPortal\ParentStudentController;
use App\Http\Controllers\ParentPortal\ParentFeesController;
use App\Http\Controllers\ParentPortal\ParentReportCardController;
use App\Http\Controllers\ParentPortal\ParentSubjectController;
use App\Http\Controllers\ParentPortal\ParentTimetableController;
use App\Http\Controllers\ParentPortal\ParentAttendanceController;
use App\Http\Controllers\ParentPortal\ParentPaymentController;
use App\Http\Controllers\ParentPortal\ParentFileController;
use App\Http\Controllers\ParentPortal\ParentNoticeController;
use App\Http\Controllers\ParentPortal\ParentPtaController;
use App\Http\Controllers\Admin\ParentPortalController;
use App\Http\Controllers\Admin\ParentPaymentVerificationController;
use App\Http\Controllers\Admin\AcademicAnalyticsController;
use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\PtaController;
use App\Http\Controllers\Admin\PtaLevyController;
use App\Http\Controllers\Admin\AuditLogController;
use Illuminate\Support\Facades\Route;

// Redirect root to login or dashboard
Route::get('/', fn () => auth()->check()
    ? redirect()->route(auth()->user()->homeRoute() ?? 'login')
    : redirect()->route('login'));

// First run: the school's details and its first account
Route::get('/install/{token?}', [\App\Http\Controllers\InstallController::class, 'show'])->name('install.show');
Route::post('/install/{token}', [\App\Http\Controllers\InstallController::class, 'store'])->name('install.store');

// Language switcher
Route::get('/lang/{locale}', function (string $locale) {
    if (in_array($locale, ['en', 'fr'])) {
        session()->put('locale', $locale);
    }
    // Kept on this computer too: signing out forgot it, and an error page has no session to ask.
    return redirect()->back()->withCookie(cookie()->forever(\App\Http\Middleware\SetLocale::COOKIE, in_array($locale, ['en', 'fr']) ? $locale : app()->getLocale()));
})->name('lang.switch');

// ═══════════════════════════════════════════════════════════════
// Applicant Portal (public-facing admission application)
// ═══════════════════════════════════════════════════════════════
Route::prefix('apply')->name('apply.')->group(function () {
    // Auth (guest only)
    Route::middleware('guest:applicant')->group(function () {
        Route::get('/register', [ApplicantAuthController::class, 'showRegister'])->name('register');
        Route::post('/register', [ApplicantAuthController::class, 'register'])->middleware('throttle:login')->name('register.submit');
        Route::get('/login', [ApplicantAuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [ApplicantAuthController::class, 'login'])->middleware('throttle:login')->name('login.submit');
    });
    Route::post('/logout', [ApplicantAuthController::class, 'logout'])->name('logout');

    // Protected (applicant must be logged in)
    Route::middleware('auth:applicant')->group(function () {
        Route::get('/', [ApplicationController::class, 'dashboard'])->name('dashboard');
        Route::get('/new', [ApplicationController::class, 'create'])->name('create');
        Route::post('/new', [ApplicationController::class, 'store'])->name('store');
        Route::get('/application/{application}', [ApplicationController::class, 'show'])->name('show');
        Route::get('/password', [\App\Http\Controllers\AccountController::class, 'show'])->name('password');
        Route::put('/password', [\App\Http\Controllers\AccountController::class, 'update'])->middleware('throttle:10,1')->name('password.update');
        Route::get('/form-streams/{form}', [ApplicationController::class, 'getFormStreams'])->name('form-streams');
        Route::post('/whatsapp', [\App\Http\Controllers\WhatsAppConsentController::class, 'applicant'])->middleware('throttle:20,1')->name('whatsapp');
        // The activity bubble (App\Services\Activity)
        Route::get('/activity', [\App\Http\Controllers\ActivityController::class, 'index'])->defaults('portal', 'applicant')->middleware(\App\Http\Middleware\LeavesSessionAlone::class)->name('activity');
        Route::post('/activity/ask', [\App\Http\Controllers\ActivityController::class, 'ask'])->defaults('portal', 'applicant')->middleware('throttle:20,1,ask')->name('activity.ask');
    });
});

// ═══════════════════════════════════════════════════════════════
// Parent / Guardian Portal
// ═══════════════════════════════════════════════════════════════
Route::prefix('parent')->name('parent.')->group(function () {
    // The parent portal as an installable app (PortalAppController). Open to
    // everyone: the sign-in page is where it is installed from.
    Route::get('/manifest.webmanifest', [\App\Http\Controllers\PortalAppController::class, 'parentManifest'])->name('app.manifest');
    Route::get('/sw.js', [\App\Http\Controllers\PortalAppController::class, 'parentWorker'])->name('app.sw');
    Route::get('/offline', [\App\Http\Controllers\PortalAppController::class, 'parentOffline'])->name('app.offline');

    // Auth (guest only)
    Route::middleware('guest:guardians')->group(function () {
        Route::get('/login', [ParentAuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [ParentAuthController::class, 'login'])->middleware('throttle:login')->name('login.submit');
        Route::get('/claim', [ParentAuthController::class, 'showClaim'])->name('claim');
        Route::post('/claim', [ParentAuthController::class, 'claim'])->middleware('throttle:login')->name('claim.submit');
    });
    Route::post('/logout', [ParentAuthController::class, 'logout'])->name('logout');
    // Outside the parent's own middleware: staff must always be able to leave (StaffAsParent).
    Route::get('/leave-impersonation', [\App\Http\Controllers\ParentPortal\StaffAsParentController::class, 'leave'])->name('leave-impersonation');

    // Protected (guardian must be logged in)
    Route::middleware(['auth:guardians', \App\Http\Middleware\PortalAccess::class])->group(function () {
        Route::get('/', [ParentDashboardController::class, 'index'])->name('dashboard');
        Route::get('/password', [\App\Http\Controllers\AccountController::class, 'show'])->name('password');
        Route::put('/password', [\App\Http\Controllers\AccountController::class, 'update'])->middleware('throttle:10,1')->name('password.update');
        Route::post('/whatsapp', [\App\Http\Controllers\WhatsAppConsentController::class, 'parent'])->middleware('throttle:20,1')->name('whatsapp');
        Route::get('/student/{student}', [ParentStudentController::class, 'show'])->name('student.show');

        // Per-child read-only records
        Route::get('/student/{student}/fees', [ParentFeesController::class, 'index'])->name('fees.index');
        Route::get('/student/{student}/report-cards', [ParentReportCardController::class, 'index'])->name('report-cards.index');
        Route::get('/student/{student}/report-cards/{termResult}', [ParentReportCardController::class, 'show'])->name('report-cards.show');
        Route::get('/student/{student}/subjects', [ParentSubjectController::class, 'index'])->name('subjects.index');
        Route::get('/student/{student}/timetable', [ParentTimetableController::class, 'index'])->name('timetable.index');
        Route::get('/student/{student}/attendance', [ParentAttendanceController::class, 'index'])->name('attendance.index');

        // Payment receipt submission
        Route::get('/payments', [ParentPaymentController::class, 'index'])->name('payments.index');
        Route::get('/payments/submit', [ParentPaymentController::class, 'create'])->name('payments.create');
        Route::post('/payments/submit', [ParentPaymentController::class, 'store'])->name('payments.store');
        Route::get('/payments/{submission}', [ParentPaymentController::class, 'show'])->name('payments.show');

        // The activity bubble (App\Services\Activity), and its quick task
        Route::get('/activity', [\App\Http\Controllers\ActivityController::class, 'index'])->defaults('portal', 'parent')->middleware(\App\Http\Middleware\LeavesSessionAlone::class)->name('activity');
        Route::post('/activity/ask', [\App\Http\Controllers\ActivityController::class, 'ask'])->defaults('portal', 'parent')->middleware('throttle:20,1,ask')->name('activity.ask');
        Route::get('/activity/receipt', [\App\Http\Controllers\ActivityTaskController::class, 'parentReceipt'])->name('activity.receipt');
        Route::post('/activity/receipt', [\App\Http\Controllers\ActivityTaskController::class, 'parentReceiptSend'])->middleware('throttle:20,1,receipt')->name('activity.receipt.send');

        // Notices and the school calendar
        Route::get('/notices', [ParentNoticeController::class, 'index'])->name('notices.index');
        Route::get('/notices/events', [ParentNoticeController::class, 'events'])->name('notices.events');
        Route::get('/notices/{notice}', [ParentNoticeController::class, 'show'])->name('notices.show');

        // Attachments a guardian may read. The admin file route checks a staff
        // permission, so it can never serve them.
        Route::get('/files/notice/{notice}', [ParentFileController::class, 'notice'])->name('files.notice');
        Route::get('/files/pta-minutes/{meeting}', [ParentFileController::class, 'ptaMinutes'])->name('files.pta-minutes');

        // PTA
        Route::get('/pta', [ParentPtaController::class, 'index'])->name('pta.index');
        Route::get('/pta/announcements', [ParentPtaController::class, 'announcements'])->name('pta.announcements');
        Route::get('/pta/meetings', [ParentPtaController::class, 'meetings'])->name('pta.meetings');
        Route::get('/pta/levies', [ParentPtaController::class, 'levies'])->name('pta.levies');
    });
});

// The desktop shell: what a browser needs to open EduTrust in its own
// window from a desktop or taskbar icon. Fetched without the session.
Route::get('/manifest.webmanifest', [\App\Http\Controllers\AppShellController::class, 'manifest'])->name('app.manifest');
Route::get('/app-icon-{size}.png', [\App\Http\Controllers\AppShellController::class, 'icon'])->whereNumber('size')->name('app.icon');
// The staff portal as an installable app: its worker and its page for no connection.
Route::get('/sw.js', [\App\Http\Controllers\PortalAppController::class, 'staffWorker'])->name('app.sw');
Route::get('/offline', [\App\Http\Controllers\PortalAppController::class, 'staffOffline'])->name('app.offline');

// Who is signed in now, and the form token that goes with it: asked by the
// page that keeps a form whose sign-in had run out (App\Support\LostSession).
Route::get('/session/standing', fn (\Illuminate\Http\Request $request) => response()->json(\App\Support\LostSession::standing($request))->header('Cache-Control', 'no-store'))
    ->middleware('throttle:120,1')->name('session.standing');

// Auth Routes
Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
// Public check that a staff ID card is genuine. The token is random, so the
// staff list cannot be walked; throttled all the same.
Route::get('/verify/staff/{token}', [StaffIdCardController::class, 'verify'])
    ->middleware('throttle:30,1')->name('staff-card.verify');
// Public check that a fee receipt is genuine and still stands: the code
// printed on it, typed in or followed as a link.
Route::get('/verify/receipt/{code?}', [\App\Http\Controllers\ReceiptVerificationController::class, 'show'])
    ->middleware('throttle:30,1')->name('receipt.verify');
// Public check that a certificate or record was issued by the school.
Route::get('/verify/document/{code?}', [\App\Http\Controllers\DocumentVerificationController::class, 'show'])
    ->middleware('throttle:30,1')->name('document.verify');
// Where Meta says what became of the school's WhatsApp messages. No session
// and no form token: every call is signed with the school's own app secret.
Route::withoutMiddleware('web')->controller(\App\Http\Controllers\WhatsAppWebhookController::class)->group(function () {
    Route::get('/whatsapp/webhook', 'verify')->middleware('throttle:30,1')->name('whatsapp.webhook');
    Route::post('/whatsapp/webhook', 'receive')->name('whatsapp.webhook.receive');
});

Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

// Protected Routes
Route::middleware('auth')->group(function () {

    // Any signed-in member of staff: the shell keeps their session alive.
    Route::get('/admin/keep-alive', [\App\Http\Controllers\AppShellController::class, 'keepAlive'])->name('admin.keep-alive');
    Route::get('/admin/palette/pupils', [\App\Http\Controllers\AppShellController::class, 'pupils'])
        ->middleware('throttle:120,1')->name('admin.palette.pupils');

    // Any member of staff: their activity bubble (App\Services\Activity).
    Route::get('/admin/activity', [\App\Http\Controllers\ActivityController::class, 'index'])->defaults('portal', 'staff')->middleware(\App\Http\Middleware\LeavesSessionAlone::class)->name('admin.activity');
    Route::post('/admin/activity/ask', [\App\Http\Controllers\ActivityController::class, 'ask'])->defaults('portal', 'staff')->middleware('throttle:20,1,ask')->name('admin.activity.ask');

    // Any member of staff: who they are signed in as, and their own password.
    Route::get('/account', [\App\Http\Controllers\AccountController::class, 'show'])->name('account.show');
    Route::put('/account/password', [\App\Http\Controllers\AccountController::class, 'update'])->middleware('throttle:10,1')->name('account.password');
    Route::post('/account/whatsapp', [\App\Http\Controllers\WhatsAppConsentController::class, 'staff'])->middleware('throttle:20,1')->name('account.whatsapp');

    // Any member of staff: their own paid payslips, when the school allows it.
    Route::get('/admin/my-payslips', [\App\Http\Controllers\Admin\MyPayslipController::class, 'index'])->name('admin.my-payslips.index');
    Route::get('/admin/my-payslips/{payroll}/pdf', [\App\Http\Controllers\Admin\MyPayslipController::class, 'pdf'])->name('admin.my-payslips.pdf');

    // Admin routes (super_admin and admin only)
    // ── Teaching ──────────────────────────────────────────────────────────
    // The screens a teacher works in. Admins reach them too; a teacher sees
    // only their own classes and subjects inside them (TeachingScope).
    // Approving, publishing and generating stay in the admin group below.
    // Each section admits the roles whose work is in it; what a person may do
    // inside is the screen's own permission check, over every role they hold.
    Route::middleware('role:super_admin,admin,teacher,accountant,receptionist')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::post('/level-context', [LevelContextController::class, 'switch'])->name('level-context.switch');

        Route::get('marks', [MarksController::class, 'index'])->name('marks.index');
        Route::get('marks/sections-by-form/{form}', [MarksController::class, 'sectionsByForm'])->name('marks.sectionsByForm');
        Route::get('marks/subjects-by-form/{form}', [MarksController::class, 'subjectsByForm'])->name('marks.subjectsByForm');
        Route::get('marks/terms-by-form/{form}', [MarksController::class, 'termsByForm'])->name('marks.termsByForm');
        Route::get('marks/sequences-by-form-term/{form}/{term}', [MarksController::class, 'sequencesByFormTerm'])->name('marks.sequencesByFormTerm');
        Route::post('marks/save', [MarksController::class, 'save'])->name('marks.save');
        Route::post('marks/{submission}/submit', [MarksController::class, 'submit'])->name('marks.submit');
        Route::put('marks/{submission}/competence', [MarksController::class, 'competence'])->name('marks.competence');

        Route::middleware('school-level:nursery_primary')->group(function () {
            Route::get('nursery-assessment', [NurseryAssessmentController::class, 'index'])->name('nursery.index');
            Route::get('nursery-assessment/{enrollment}/{term}', [NurseryAssessmentController::class, 'edit'])->name('nursery.edit');
            Route::post('nursery-assessment/{enrollment}/{term}', [NurseryAssessmentController::class, 'update'])->name('nursery.update');
        });

        Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');
        Route::post('attendance', [AttendanceController::class, 'store'])->name('attendance.store');

        Route::get('class-list', [\App\Http\Controllers\Admin\ClassListController::class, 'index'])->name('class-list.index');
        Route::get('class-list/export', [\App\Http\Controllers\Admin\ClassListController::class, 'csv'])->name('class-list.csv');

        Route::get('timetable/class-schedule', [TimetableController::class, 'classSchedule'])->name('timetable.class-schedule');
        Route::get('timetable/teacher-schedule', [TimetableController::class, 'teacherSchedule'])->name('timetable.teacher-schedule');

        Route::get('report-cards', [ReportCardController::class, 'index'])->name('report-cards.index');
        Route::get('report-cards/sections-by-form/{form}', [ReportCardController::class, 'sectionsByForm'])->name('report-cards.sections-by-form');
        Route::get('report-cards/remarks', [ReportCardController::class, 'remarks'])->name('report-cards.remarks');
        Route::post('report-cards/remarks', [ReportCardController::class, 'saveRemarks'])->name('report-cards.remarks.save');
        Route::get('report-cards/{termResult}', [ReportCardController::class, 'show'])->name('report-cards.show')->whereNumber('termResult');

        // Boarding: here so that a teacher who is a house master can be given it.
        Route::controller(\App\Http\Controllers\Admin\BoardingController::class)->prefix('boarding')->name('boarding.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('houses', 'storeHouse')->name('houses.store');
            Route::get('houses/{house}', 'show')->name('show');
            Route::get('houses/{house}/print', 'print')->name('print');
            Route::put('houses/{house}', 'updateHouse')->name('houses.update');
            Route::delete('houses/{house}', 'destroyHouse')->name('houses.destroy');
            Route::post('houses/{house}/rooms', 'storeRoom')->name('rooms.store');
            Route::put('rooms/{room}', 'updateRoom')->name('rooms.update');
            Route::delete('rooms/{room}', 'destroyRoom')->name('rooms.destroy');
            Route::post('allocations', 'allocate')->name('allocate');
            Route::post('allocations/{allocation}/check-out', 'checkOut')->name('check-out');
        });
    });

    Route::middleware('role:super_admin,admin,accountant,receptionist')->prefix('admin')->name('admin.')->group(function () {

        // Dashboard

        // School-level working context switcher (Nursery/Primary vs Secondary)

        // Branch (campus) working context switcher
        Route::post('/branch-context', [\App\Http\Controllers\Admin\BranchContextController::class, 'switch'])->name('branch-context.switch');

        // Audit trail (read-only)
        Route::get('audit-log', [AuditLogController::class, 'index'])->name('audit-log.index');
        Route::get('audit-log/export', [AuditLogController::class, 'export'])->name('audit-log.export');
        Route::get('audit-log/{auditLog}', [AuditLogController::class, 'show'])->name('audit-log.show');

        // Branch management (owner / super_admin only)
        Route::middleware('role:super_admin')->group(function () {
            // A backup holds everything about everybody.
            Route::controller(\App\Http\Controllers\Admin\BackupController::class)->prefix('backups')->name('backups.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::put('/', 'update')->name('update');
                Route::post('cloud/send', 'cloudSend')->name('cloud-send');
                Route::post('cloud/check', 'cloudCheck')->name('cloud-check');
                Route::post('{name}/test', 'test')->name('test');
                Route::post('{name}/set-aside', 'setAside')->name('set-aside');
                Route::get('{name}/download', 'download')->name('download');
            });
            Route::get('branches', [\App\Http\Controllers\Admin\BranchController::class, 'index'])->name('branches.index');
            Route::post('branches', [\App\Http\Controllers\Admin\BranchController::class, 'store'])->name('branches.store');
            Route::put('branches/{branch}', [\App\Http\Controllers\Admin\BranchController::class, 'update'])->name('branches.update');
            Route::post('branches/{branch}/users', [\App\Http\Controllers\Admin\BranchController::class, 'assignUsers'])->name('branches.users');
        });

        // Admissions
        Route::prefix('admissions')->name('admissions.')->group(function () {
            Route::get('applications', [AdmissionController::class, 'index'])->name('applications.index');
            Route::get('applications/{application}', [AdmissionController::class, 'show'])->name('applications.show');
            Route::patch('applications/{application}/status', [AdmissionController::class, 'updateStatus'])->name('applications.update-status');
            Route::post('applications/{application}/steps', [AdmissionController::class, 'step'])->name('applications.step');
            Route::post('applications/{application}/accept', [AdmissionController::class, 'accept'])->name('applications.accept');
            Route::post('applications/{application}/reject', [AdmissionController::class, 'reject'])->name('applications.reject');
            Route::post('applications/{application}/enrol', [AdmissionController::class, 'enrol'])->name('applications.enrol');
            Route::get('sections-by-form/{form}', [AdmissionController::class, 'sectionsByForm'])->name('sections-by-form');
            Route::get('streams-by-form/{form}', [AdmissionController::class, 'streamsByForm'])->name('streams-by-form');

            // ID Cards
            Route::get('id-cards', [IdCardController::class, 'index'])->name('id-cards.index');
            Route::get('id-cards/sections-by-form/{form}', [IdCardController::class, 'sectionsByForm'])->name('id-cards.sections-by-form');
            Route::post('id-cards/print', [IdCardController::class, 'print'])->name('id-cards.print');
            Route::post('id-cards/update-photo/{student}', [IdCardController::class, 'updatePhoto'])->name('id-cards.update-photo');
        });

        // Academic Sessions
        Route::resource('sessions', AcademicSessionController::class)->except(['show']);
        Route::post('sessions/{session}/activate', [AcademicSessionController::class, 'activate'])->name('sessions.activate');

        // Terms
        Route::resource('terms', TermController::class)->except(['show']);
        Route::patch('terms/{term}/set-current', [TermController::class, 'setCurrent'])->name('terms.set-current');
        Route::get('term-change', [\App\Http\Controllers\Admin\TermChangeController::class, 'index'])->name('term-change.index');
        Route::post('term-change/switch', [\App\Http\Controllers\Admin\TermChangeController::class, 'switchTerm'])->name('term-change.switch');
        Route::post('term-change/move', [\App\Http\Controllers\Admin\TermChangeController::class, 'moveStudents'])->name('term-change.move');

        // Exam Sequences
        Route::resource('sequences', SequenceController::class)->except(['show']);
        Route::post('sequences/{sequence}/deadline', [SequenceController::class, 'deadline'])->name('sequences.deadline');

        // Forms
        Route::resource('forms', FormController::class)->except(['show']);

        // Streams
        // Streams are Science, Arts and the like — a secondary division.
        Route::resource('streams', StreamController::class)->except(['show'])
            ->middleware('school-level:secondary');

        // Subjects
        Route::resource('subjects', SubjectController::class)->except(['show']);

        // Subject Enrollment (assign subjects to forms/streams)
        Route::get('subject-enrollments', [SubjectEnrollmentController::class, 'index'])->name('subject-enrollments.index');
        Route::get('subject-enrollments/{form}', [SubjectEnrollmentController::class, 'configure'])->name('subject-enrollments.configure');
        Route::post('subject-enrollments/{form}', [SubjectEnrollmentController::class, 'save'])->name('subject-enrollments.save');
        Route::post('subject-enrollments/{form}/copy', [SubjectEnrollmentController::class, 'copy'])->name('subject-enrollments.copy');
        Route::post('subject-enrollments/{form}/apply', [SubjectEnrollmentController::class, 'apply'])->name('subject-enrollments.apply');

        // Sequence Enrollment (assign sequences to forms/streams/terms)
        Route::get('sequence-enrollments', [SequenceEnrollmentController::class, 'index'])->name('sequence-enrollments.index');
        Route::get('sequence-enrollments/{form}', [SequenceEnrollmentController::class, 'configure'])->name('sequence-enrollments.configure');
        Route::post('sequence-enrollments/{form}/copy', [SequenceEnrollmentController::class, 'copy'])->name('sequence-enrollments.copy');
        Route::post('sequence-enrollments/{form}', [SequenceEnrollmentController::class, 'save'])->name('sequence-enrollments.save');

        // Class Sections
        Route::resource('class-sections', ClassSectionController::class)->except(['show']);
        Route::get('teaching-assignments', [\App\Http\Controllers\Admin\TeachingAssignmentController::class, 'index'])->name('teaching-assignments.index');
        Route::post('teaching-assignments/fill-from-timetable', [\App\Http\Controllers\Admin\TeachingAssignmentController::class, 'fillFromTimetable'])->name('teaching-assignments.fill-from-timetable');
        Route::put('teaching-assignments/{classSection}',[\App\Http\Controllers\Admin\TeachingAssignmentController::class, 'update'])->name('teaching-assignments.update');
        // Who types the marks of classes they do not teach (the office, from the paper sheets).
        Route::get('staff-duties', [\App\Http\Controllers\Admin\StaffDutyController::class, 'index'])->name('staff-duties.index');
        Route::post('staff-duties', [\App\Http\Controllers\Admin\StaffDutyController::class, 'store'])->name('staff-duties.store');
        Route::delete('staff-duties/{staffDuty}', [\App\Http\Controllers\Admin\StaffDutyController::class, 'destroy'])->name('staff-duties.destroy');

        // Batches
        Route::resource('batches', BatchController::class)->except(['show']);

        // Classrooms
        Route::resource('rooms', RoomController::class)->only(['index', 'store', 'update', 'destroy']);

        // Fee Structures
        Route::resource('fee-structures', FeeStructureController::class)->except(['show']);
        Route::get('fee-structures/streams-by-form/{form}', [FeeStructureController::class, 'getStreamsByForm'])->name('fee-structures.streams-by-form');
        Route::get('fee-structures/load-categories', [FeeStructureController::class, 'loadCategories'])->name('fee-structures.load-categories');
        Route::get('fee-structures/load-existing', [FeeStructureController::class, 'loadExisting'])->name('fee-structures.load-existing');
        Route::get('fee-structures/who-is-billed', [FeeStructureController::class, 'whoIsBilled'])->name('fee-structures.who-is-billed');

        // Payments
        Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
        Route::get('payments/create', [PaymentController::class, 'create'])->name('payments.create');
        Route::post('payments', [PaymentController::class, 'store'])->name('payments.store');
        Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');
        Route::post('payments/{payment}/reverse', [PaymentController::class, 'reverse'])->name('payments.reverse');
        Route::get('students/{student}/fees', [PaymentController::class, 'studentFees'])->name('student-fees');

        // Exam Schedule
        Route::get('exam-schedules', [ExamScheduleController::class, 'index'])->name('exam-schedules.index');
        Route::get('exam-schedules/sections-by-form/{form}', [ExamScheduleController::class, 'sectionsByForm'])->name('exam-schedules.sections-by-form');
        Route::get('exam-schedules/subjects-by-form/{form}', [ExamScheduleController::class, 'subjectsByForm'])->name('exam-schedules.subjects-by-form');
        Route::post('exam-schedules/save', [ExamScheduleController::class, 'save'])->name('exam-schedules.save');
        Route::delete('exam-schedules/{examSchedule}', [ExamScheduleController::class, 'destroy'])->name('exam-schedules.destroy');

        // Marks / Exam Management
        Route::post('marks/{submission}/approve', [MarksController::class, 'approve'])->name('marks.approve');
        Route::post('marks/{submission}/return', [MarksController::class, 'returnMarks'])->name('marks.return');
        Route::post('marks/{submission}/correct', [MarksController::class, 'correct'])->name('marks.correct');

        // Nursery classes are assessed by competence, not marked. Only a
        // school that runs nursery/primary has these screens at all.
        Route::middleware('school-level:nursery_primary')->group(function () {

            Route::get('nursery-competences', [NurseryCompetenceController::class, 'index'])->name('nursery.competences.index');
            Route::post('nursery-competences/seed', [NurseryCompetenceController::class, 'seed'])->name('nursery.competences.seed');
            Route::post('nursery-competences/areas', [NurseryCompetenceController::class, 'storeArea'])->name('nursery.competences.areas.store');
            Route::put('nursery-competences/areas/{area}', [NurseryCompetenceController::class, 'updateArea'])->name('nursery.competences.areas.update');
            Route::delete('nursery-competences/areas/{area}', [NurseryCompetenceController::class, 'destroyArea'])->name('nursery.competences.areas.destroy');
            Route::post('nursery-competences/areas/{area}/competences', [NurseryCompetenceController::class, 'storeCompetence'])->name('nursery.competences.store');
            Route::put('nursery-competences/{competence}', [NurseryCompetenceController::class, 'updateCompetence'])->name('nursery.competences.update');
            Route::delete('nursery-competences/{competence}', [NurseryCompetenceController::class, 'destroyCompetence'])->name('nursery.competences.destroy');
        });

        // Exam Publishing
        Route::get('exam-publishing', [ExamPublishingController::class, 'index'])->name('exam-publishing.index');
        Route::post('exam-publishing/publish-subject', [ExamPublishingController::class, 'publishSubject'])->name('exam-publishing.publish-subject');
        Route::post('exam-publishing/unpublish-subject', [ExamPublishingController::class, 'unpublishSubject'])->name('exam-publishing.unpublish-subject');
        Route::post('exam-publishing/bulk-transition', [ExamPublishingController::class, 'bulkTransition'])->name('exam-publishing.bulk-transition');
        Route::get('exam-publishing/sections-by-form/{form}', [ExamPublishingController::class, 'sectionsByForm'])->name('exam-publishing.sectionsByForm');
        Route::get('exam-publishing/terms-by-form/{form}', [ExamPublishingController::class, 'termsByForm'])->name('exam-publishing.termsByForm');
        Route::get('exam-publishing/sequences-by-form-term/{form}/{term}', [ExamPublishingController::class, 'sequencesByFormTerm'])->name('exam-publishing.sequencesByFormTerm');

        // Attendance
        Route::get('attendance/report', [AttendanceController::class, 'report'])->name('attendance.report');

        // Timetable / Routines
        Route::get('timetable/slots', [TimetableController::class, 'slots'])->name('timetable.slots');
        Route::post('timetable/slots', [TimetableController::class, 'storeSlot'])->name('timetable.slots.store');
        Route::put('timetable/slots/{slot}', [TimetableController::class, 'updateSlot'])->name('timetable.slots.update');
        Route::delete('timetable/slots/{slot}', [TimetableController::class, 'destroySlot'])->name('timetable.slots.destroy');
        Route::get('timetable/sections-by-form/{form}', [TimetableController::class, 'getSectionsByForm'])->name('timetable.sections-by-form');
        Route::post('timetable/save-day-schedule', [TimetableController::class, 'saveDaySchedule'])->name('timetable.save-day-schedule');
        Route::delete('timetable/entries/{entry}', [TimetableController::class, 'destroyEntry'])->name('timetable.entries.destroy');

        // Report Cards
        // What the term's results say about the school.
        Route::get('analytics', [AcademicAnalyticsController::class, 'index'])->name('analytics.index');
        Route::get('analytics/subjects.csv', [AcademicAnalyticsController::class, 'export'])->name('analytics.export');
        Route::get('analytics/readiness', [ExamReadinessController::class, 'index'])->name('analytics.readiness');

        // Performance: how the marks come out, what needs looking at, and what is done about it.
        Route::get('analytics/performance', [\App\Http\Controllers\Admin\PerformanceController::class, 'index'])->name('analytics.performance');
        Route::get('analytics/performance.pdf', [\App\Http\Controllers\Admin\PerformanceController::class, 'pdf'])->name('analytics.performance.pdf');
        Route::get('analytics/performance.csv', [\App\Http\Controllers\Admin\PerformanceController::class, 'csv'])->name('analytics.performance.csv');
        Route::post('analytics/performance/follow-ups', [\App\Http\Controllers\Admin\PerformanceController::class, 'storeFollowUp'])->name('analytics.performance.follow-ups.store');
        Route::post('analytics/performance/follow-ups/{followUp}/close', [\App\Http\Controllers\Admin\PerformanceController::class, 'closeFollowUp'])->name('analytics.performance.follow-ups.close');

        // The school's own report card, once a term.
        Route::get('analytics/state-of-the-school', [SchoolReportController::class, 'index'])->name('analytics.school-report');
        Route::get('analytics/state-of-the-school.pdf', [SchoolReportController::class, 'download'])->name('analytics.school-report.pdf');

        // The class council — the meeting that turns marks into decisions.
        Route::get('councils', [ClassCouncilController::class, 'index'])->name('councils.index');
        Route::post('councils', [ClassCouncilController::class, 'store'])->name('councils.store');
        Route::get('councils/{council}', [ClassCouncilController::class, 'show'])->name('councils.show');
        Route::put('councils/{council}', [ClassCouncilController::class, 'update'])->name('councils.update');
        Route::post('councils/{council}/decisions', [ClassCouncilController::class, 'decisions'])->name('councils.decisions');
        Route::post('councils/{council}/signatures', [ClassCouncilController::class, 'addSignature'])->name('councils.signatures.store');
        Route::delete('councils/{council}/signatures/{signature}', [ClassCouncilController::class, 'removeSignature'])->name('councils.signatures.destroy');
        Route::post('councils/{council}/conclude', [ClassCouncilController::class, 'conclude'])->name('councils.conclude');
        Route::post('councils/{council}/reopen', [ClassCouncilController::class, 'reopen'])->name('councils.reopen');
        Route::get('councils/{council}/minutes', [ClassCouncilController::class, 'minutes'])->name('councils.minutes');
        Route::delete('councils/{council}', [ClassCouncilController::class, 'destroy'])->name('councils.destroy');

        Route::post('report-cards/generate', [ReportCardController::class, 'generate'])->name('report-cards.generate');
        Route::post('report-cards/bulk-download', [ReportCardController::class, 'bulkDownload'])->name('report-cards.bulk-download');
        Route::post('report-cards/publish', [ReportCardController::class, 'publish'])->name('report-cards.publish');
        Route::post('report-cards/unpublish', [ReportCardController::class, 'unpublish'])->name('report-cards.unpublish');
        Route::post('report-cards/withhold', [ReportCardController::class, 'withhold'])->name('report-cards.withhold');
        Route::post('report-cards/holds/{hold}/release', [ReportCardController::class, 'release'])->name('report-cards.release');

        // Staff / User Management
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::get('users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::patch('users/{user}/toggle-active', [UserController::class, 'toggleActive'])->name('users.toggle-active');

        // Parent / Guardian Portal Management
        Route::get('parent-portal', [ParentPortalController::class, 'index'])->name('parent-portal.index');
        Route::get('parent-portal/{guardian}', [ParentPortalController::class, 'show'])->name('parent-portal.show');
        Route::put('parent-portal/{guardian}', [ParentPortalController::class, 'update'])->name('parent-portal.update');
        Route::post('parent-portal/{guardian}/invite', [ParentPortalController::class, 'invite'])->name('parent-portal.invite');
        Route::post('parent-portal/{guardian}/set-password', [ParentPortalController::class, 'setPassword'])->name('parent-portal.set-password');
        Route::post('parent-portal/{guardian}/disable', [ParentPortalController::class, 'disable'])->name('parent-portal.disable');
        Route::post('parent-portal/{guardian}/reset-password', [ParentPortalController::class, 'resetPassword'])->name('parent-portal.reset-password');
        Route::post('parent-portal/{guardian}/impersonate', [\App\Http\Controllers\ParentPortal\StaffAsParentController::class, 'enter'])->middleware('permission:parent-portal.impersonate')->name('parent-portal.impersonate');

        // Who belongs to whom.
        Route::post('parent-portal/{guardian}/students', [ParentPortalController::class, 'attachStudent'])->name('parent-portal.students.attach');
        Route::delete('parent-portal/{guardian}/students/{student}', [ParentPortalController::class, 'detachStudent'])->name('parent-portal.students.detach');
        // The same action from the family check, sent as POST so the confirm says Yes, not Delete: nothing is deleted (round 4, R6).
        Route::post('parent-portal/{guardian}/students/{student}/not-this-family', [ParentPortalController::class, 'detachStudent'])->name('parent-portal.students.not-this-family');
        Route::post('parent-portal/{guardian}/students/{student}/primary', [ParentPortalController::class, 'makePrimary'])->name('parent-portal.students.primary');
        Route::put('parent-portal/{guardian}/students/{student}', [ParentPortalController::class, 'updateLink'])->name('parent-portal.students.update');

        // Parents the system recorded more than once.
        Route::get('parent-portal-duplicates', [ParentPortalController::class, 'duplicates'])->name('parent-portal.duplicates');
        Route::post('parent-portal-duplicates/merge', [ParentPortalController::class, 'merge'])->name('parent-portal.merge');

        // Parent Payment Receipt Verification
        Route::get('parent-payments', [ParentPaymentVerificationController::class, 'index'])->name('parent-payments.index');
        Route::get('parent-payments/{submission}', [ParentPaymentVerificationController::class, 'show'])->name('parent-payments.show');
        Route::post('parent-payments/{submission}/approve', [ParentPaymentVerificationController::class, 'approve'])->name('parent-payments.approve');
        Route::post('parent-payments/{submission}/reject', [ParentPaymentVerificationController::class, 'reject'])->name('parent-payments.reject');

        // WhatsApp: the message a member of staff sends from their own phone
        // (who may is asked in the controller, by the kind of message), and the
        // ones the school's number sends by itself.
        Route::controller(\App\Http\Controllers\Admin\WhatsAppSendController::class)->whereNumber('id')->group(function () {
            Route::get('whatsapp/send/{kind}/{id}', 'show')->name('whatsapp-send.show');
            Route::post('whatsapp/send/{kind}/{id}', 'opened')->middleware('throttle:60,1')->name('whatsapp-send.opened');
        });
        Route::controller(\App\Http\Controllers\Admin\WhatsAppOfficeController::class)->prefix('whatsapp')->name('whatsapp.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('families', 'families')->name('families');
            Route::post('families', 'record')->name('families.record');
            Route::get('lists/{list}', 'batch')->name('batch');
            Route::post('lists/{list}/send', 'letGo')->name('let-go');
            Route::post('lists/{list}/drop', 'drop')->name('drop');
            Route::post('replies/{message}', 'reply')->middleware('throttle:30,1')->name('reply');
            Route::post('replies/{message}/seen', 'seen')->name('seen');
        });

        // Notice board — the school's own announcements, of which PTA is one
        // category. Publishing is gated separately from writing.
        Route::get('announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
        Route::get('announcements/create', [AnnouncementController::class, 'create'])->name('announcements.create');
        Route::post('announcements', [AnnouncementController::class, 'store'])->name('announcements.store');
        Route::get('announcements/{announcement}/edit', [AnnouncementController::class, 'edit'])->name('announcements.edit');
        Route::put('announcements/{announcement}', [AnnouncementController::class, 'update'])->name('announcements.update');
        Route::post('announcements/{announcement}/toggle', [AnnouncementController::class, 'togglePublish'])->name('announcements.toggle');
        Route::delete('announcements/{announcement}', [AnnouncementController::class, 'destroy'])->name('announcements.destroy');

        // School calendar
        Route::get('events', [EventController::class, 'index'])->name('events.index');
        Route::get('events/create', [EventController::class, 'create'])->name('events.create');
        Route::post('events', [EventController::class, 'store'])->name('events.store');
        Route::get('events/{event}/edit', [EventController::class, 'edit'])->name('events.edit');
        Route::put('events/{event}', [EventController::class, 'update'])->name('events.update');
        Route::post('events/{event}/toggle', [EventController::class, 'togglePublish'])->name('events.toggle');
        Route::delete('events/{event}', [EventController::class, 'destroy'])->name('events.destroy');

        // PTA Management
        Route::get('pta', [PtaController::class, 'index'])->name('pta.index');
        Route::post('pta/levies', [PtaController::class, 'storeLevy'])->name('pta.levies.store');
        Route::delete('pta/levies/{levy}', [PtaController::class, 'destroyLevy'])->name('pta.levies.destroy');
        Route::get('pta/levies/{levy}', [PtaLevyController::class, 'show'])->name('pta.levies.show');
        Route::put('pta/levies/{levy}', [PtaLevyController::class, 'update'])->name('pta.levies.update');
        Route::get('pta/levies/{levy}/pay/{student}', [PtaLevyController::class, 'createPayment'])->name('pta.levies.payments.create');
        Route::post('pta/levies/{levy}/pay/{student}', [PtaLevyController::class, 'storePayment'])->name('pta.levies.payments.store');
        Route::get('pta/payments/{payment}/receipt', [PtaLevyController::class, 'receipt'])->whereNumber('payment')->name('pta.payments.receipt');
        Route::delete('pta/payments/{payment}', [PtaLevyController::class, 'destroyPayment'])->name('pta.payments.destroy');
        Route::post('pta/announcements', [PtaController::class, 'storeAnnouncement'])->name('pta.announcements.store');
        Route::post('pta/announcements/{announcement}/toggle', [PtaController::class, 'togglePublishAnnouncement'])->name('pta.announcements.toggle');
        Route::delete('pta/announcements/{announcement}', [PtaController::class, 'destroyAnnouncement'])->name('pta.announcements.destroy');
        Route::post('pta/meetings', [PtaController::class, 'storeMeeting'])->name('pta.meetings.store');
        Route::post('pta/meetings/{meeting}/minutes', [PtaController::class, 'uploadMinutes'])->name('pta.meetings.minutes');
        Route::post('pta/meetings/{meeting}/status', [PtaController::class, 'updateMeetingStatus'])->name('pta.meetings.status');
        Route::delete('pta/meetings/{meeting}', [PtaController::class, 'destroyMeeting'])->name('pta.meetings.destroy');

        // Settings
        // Private uploads. Permission is checked per source inside the
        // controller, since each file hangs off a different record.
        Route::get('files/{source}/{id}/{field}', [PrivateFileController::class, 'show'])->name('files.show');

        // GCE Ordinary / Advanced Level registration. A secondary
        // qualification, so a nursery or primary school has no use for it —
        // and hiding the menu entry alone would leave the address working.
        Route::middleware('school-level:secondary')->group(function () {
        Route::get('gce/subjects', [GceSubjectController::class, 'index'])->name('gce.subjects.index');
        Route::post('gce/subjects', [GceSubjectController::class, 'store'])->name('gce.subjects.store');
        Route::put('gce/subjects/{gceSubject}', [GceSubjectController::class, 'update'])->name('gce.subjects.update');
        Route::delete('gce/subjects/{gceSubject}', [GceSubjectController::class, 'destroy'])->name('gce.subjects.destroy');

        Route::get('gce/sessions', [GceSessionController::class, 'index'])->name('gce.sessions.index');
        Route::get('gce/sessions/create', [GceSessionController::class, 'create'])->name('gce.sessions.create');
        Route::post('gce/sessions', [GceSessionController::class, 'store'])->name('gce.sessions.store');
        Route::get('gce/sessions/{session}/edit', [GceSessionController::class, 'edit'])->name('gce.sessions.edit');
        Route::put('gce/sessions/{session}', [GceSessionController::class, 'update'])->name('gce.sessions.update');
        Route::delete('gce/sessions/{session}', [GceSessionController::class, 'destroy'])->name('gce.sessions.destroy');
        Route::post('gce/sessions/{session}/status', [GceSessionController::class, 'setStatus'])->name('gce.sessions.status');

        Route::get('gce/sessions/{session}/candidates', [GceCandidateController::class, 'index'])->name('gce.candidates.index');
        Route::get('gce/sessions/{session}/candidates/create', [GceCandidateController::class, 'create'])->name('gce.candidates.create');
        Route::post('gce/sessions/{session}/candidates', [GceCandidateController::class, 'store'])->name('gce.candidates.store');
        Route::get('gce/sessions/{session}/export', [GceCandidateController::class, 'exportCsv'])->name('gce.candidates.export');
        Route::get('gce/sessions/{session}/entry-list', [GceCandidateController::class, 'entryList'])->name('gce.candidates.entry-list');
        Route::get('gce/candidates/{candidate}/edit', [GceCandidateController::class, 'edit'])->name('gce.candidates.edit');
        Route::put('gce/candidates/{candidate}', [GceCandidateController::class, 'update'])->name('gce.candidates.update');
        Route::post('gce/candidates/{candidate}/status', [GceCandidateController::class, 'setStatus'])->name('gce.candidates.status');
        Route::put('gce/candidates/{candidate}/collection', [GceCandidateController::class, 'collection'])->name('gce.candidates.collection');
        Route::delete('gce/candidates/{candidate}', [GceCandidateController::class, 'destroy'])->name('gce.candidates.destroy');
        Route::get('gce/candidates/{candidate}/slip', [GceCandidateController::class, 'entrySlip'])->name('gce.candidates.slip');
        Route::get('gce/follow-up', [GceCandidateController::class, 'followUp'])->name('gce.follow-up');
        Route::get('gce/students/{student}/results', [GceCandidateController::class, 'priorResults'])->name('gce.prior-results.index');
        Route::post('gce/students/{student}/results', [GceCandidateController::class, 'addPriorResult'])->name('gce.prior-results.store');
        Route::delete('gce/students/{student}/results/{result}', [GceCandidateController::class, 'removePriorResult'])->name('gce.prior-results.destroy');

        // Whether the school is an approved centre, and the accounts GCE money is kept on.
        Route::get('gce/settings', [GceCentreController::class, 'edit'])->name('gce.settings');
        Route::put('gce/settings', [GceCentreController::class, 'update'])->name('gce.settings.update');

        // GCE money: each payment with its receipt, refunds, reversals, and
        // the Board's money paid over. Reviewed before posting (config/review.php).
        Route::post('gce/candidates/{candidate}/payments', [GceMoneyController::class, 'store'])->name('gce.payments.store');
        Route::post('gce/candidates/{candidate}/refund', [GceMoneyController::class, 'refund'])->name('gce.payments.refund');
        Route::post('gce/candidates/{candidate}/move-to-service', [GceMoneyController::class, 'moveToService'])->name('gce.payments.move');
        Route::post('gce/payments/{gcePayment}/reverse', [GceMoneyController::class, 'reverse'])->name('gce.payments.reverse');
        Route::post('gce/payments/{gcePayment}/settle', [GceMoneyController::class, 'settle'])->name('gce.payments.settle');
        Route::get('gce/payments/{gcePayment}/receipt', [GceMoneyController::class, 'receipt'])->name('gce.payments.receipt');
        Route::get('gce/carried-over', [GceMoneyController::class, 'carriedOver'])->name('gce.payments.carried-over');
        Route::get('gce/sessions/{session}/board', [GceMoneyController::class, 'board'])->name('gce.board.index');
        Route::post('gce/sessions/{session}/board', [GceMoneyController::class, 'payBoard'])->name('gce.board.store');
        Route::post('gce/board-payments/{boardPayment}/reverse', [GceMoneyController::class, 'reverseBoard'])->name('gce.board.reverse');

        // Outside candidates, at a school that is an approved centre. Their
        // records stay readable after the switch is turned off.
        Route::middleware('gce-centre:read')->group(function () {
            Route::get('gce/external', [GceExternalCandidateController::class, 'index'])->name('gce.external.index');
            Route::get('gce/external/{external}', [GceExternalCandidateController::class, 'show'])->whereNumber('external')->name('gce.external.show');
        });
        Route::middleware('gce-centre:enter')->group(function () {
            Route::get('gce/external/create', [GceExternalCandidateController::class, 'create'])->name('gce.external.create');
            Route::post('gce/external', [GceExternalCandidateController::class, 'store'])->name('gce.external.store');
            Route::get('gce/external/{external}/edit', [GceExternalCandidateController::class, 'edit'])->name('gce.external.edit');
            Route::put('gce/external/{external}', [GceExternalCandidateController::class, 'update'])->name('gce.external.update');
            Route::delete('gce/external/{external}', [GceExternalCandidateController::class, 'destroy'])->name('gce.external.destroy');
            Route::post('gce/external/{external}/results', [GceExternalCandidateController::class, 'addResult'])->name('gce.external.results.store');
            Route::delete('gce/external/{external}/results/{result}', [GceExternalCandidateController::class, 'removeResult'])->name('gce.external.results.destroy');
            Route::post('gce/sessions/{session}/external-entry', [GceExternalCandidateController::class, 'enter'])->name('gce.external.enter');
        });
        });

        // Printed paperwork: acceptance letters, leaving certificates,
        // cumulative records and the class marksheet.
        Route::get('documents/acceptance-letter/{application}', [StudentDocumentController::class, 'acceptanceLetter'])->name('documents.acceptance-letter');
        Route::get('documents/leaving-certificate/{student}', [StudentDocumentController::class, 'leavingCertificate'])->name('documents.leaving-certificate');
        Route::get('documents/cumulative-record/{student}', [StudentDocumentController::class, 'cumulativeRecord'])->name('documents.cumulative-record');
        Route::get('documents/marksheet', [StudentDocumentController::class, 'marksheet'])->name('documents.marksheet');
        Route::get('documents/marksheet/pdf', [StudentDocumentController::class, 'marksheetPdf'])->name('documents.marksheet.pdf');
        Route::get('documents/marksheet/csv', [StudentDocumentController::class, 'marksheetCsv'])->name('documents.marksheet.csv');
        Route::get('configuration-health', [ConfigurationHealthController::class, 'index'])->name('configuration-health.index');
        // Bringing in a school that is already running, in any term.
        Route::controller(\App\Http\Controllers\Admin\DataMigrationController::class)->prefix('data-migration')->name('data-migration.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('guide', 'guide')->name('guide');
            Route::get('pack', 'pack')->name('pack');
            Route::get('marks', 'marks')->name('marks');
            Route::get('marks/{class}/{sequence}/template', 'marksTemplate')->name('marks.template');
            Route::post('marks/{class}/{sequence}', 'marksUpload')->name('marks.upload');
            Route::get('ratings/{class}/{term}/template', 'ratingsTemplate')->name('ratings.template');
            Route::post('ratings/{class}/{term}', 'ratingsUpload')->name('ratings.upload');
            Route::post('results/{term}', 'results')->name('results');
            Route::get('places/template', 'placesTemplate')->name('places.template');
            Route::post('places', 'placesUpload')->name('places.upload');
            Route::get('staff', 'staff')->name('staff');
            Route::get('staff/template', 'staffTemplate')->name('staff.template');
            Route::post('staff', 'staffUpload')->name('staff.upload');
            Route::get('parents', 'parents')->name('parents');
            Route::post('parents/slips', 'slips')->name('slips');
            Route::post('sign-off', 'signOff')->name('sign-off');
        });
        Route::get('school-standard', [SchoolStandardController::class, 'index'])->name('school-standard.index');
        Route::post('school-standard', [SchoolStandardController::class, 'store'])->name('school-standard.store');
        Route::get('settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::put('settings/grade-scale', [SettingsController::class, 'updateGradeScale'])->name('settings.grade-scale');
        Route::put('settings/competence-scale', [SettingsController::class, 'updateCompetenceScale'])->name('settings.competence-scale');
        Route::post('settings/level-mode', [SettingsController::class, 'setLevelMode'])->name('settings.level-mode');
        Route::put('settings/group/{group}', [SettingsController::class, 'updateGroup'])->name('settings.group.update');
        // What is on a report card and where, as the school arranges it.
        Route::get('settings/report-card-layout', [\App\Http\Controllers\Admin\ReportCardLayoutController::class, 'edit'])->name('report-card-layout.edit');
        Route::post('settings/report-card-layout/sample', [\App\Http\Controllers\Admin\ReportCardLayoutController::class, 'sample'])->name('report-card-layout.sample');
        Route::put('settings/report-card-layout', [\App\Http\Controllers\Admin\ReportCardLayoutController::class, 'update'])->name('report-card-layout.update');
        // Transcripts: set up per cycle as the school names them, printed for one student or a class.
        Route::get('settings/transcripts', [\App\Http\Controllers\Admin\TranscriptController::class, 'index'])->name('transcripts.index');
        Route::post('settings/transcripts', [\App\Http\Controllers\Admin\TranscriptController::class, 'store'])->name('transcripts.store');
        Route::put('settings/transcripts/{transcript}', [\App\Http\Controllers\Admin\TranscriptController::class, 'update'])->name('transcripts.update');
        Route::delete('settings/transcripts/{transcript}', [\App\Http\Controllers\Admin\TranscriptController::class, 'destroy'])->name('transcripts.destroy');
        Route::get('settings/transcripts/{transcript}/layout', [\App\Http\Controllers\Admin\TranscriptController::class, 'layout'])->name('transcripts.layout');
        Route::post('settings/transcripts/{transcript}/layout/sample', [\App\Http\Controllers\Admin\TranscriptController::class, 'layoutSample'])->name('transcripts.layout.sample');
        Route::put('settings/transcripts/{transcript}/layout', [\App\Http\Controllers\Admin\TranscriptController::class, 'layoutUpdate'])->name('transcripts.layout.update');
        Route::get('transcripts/print', [\App\Http\Controllers\Admin\TranscriptController::class, 'print'])->name('transcripts.print');
        Route::get('transcripts/class', [\App\Http\Controllers\Admin\TranscriptController::class, 'classPrint'])->name('transcripts.class');
        Route::get('students/{student}/transcript/{transcript}', [\App\Http\Controllers\Admin\TranscriptController::class, 'student'])->name('transcripts.student');
        Route::get('settings/activity-bubble', [\App\Http\Controllers\Admin\ActivitySettingController::class, 'index'])->name('activity-settings.index');
        Route::put('settings/activity-bubble', [\App\Http\Controllers\Admin\ActivitySettingController::class, 'update'])->name('activity-settings.update');
        // The school's licence. Always open: config('licence.open').
        Route::controller(\App\Http\Controllers\Admin\LicenceController::class)->prefix('licence')->name('licence.')->group(function () {
            Route::get('/', 'show')->name('show');
            Route::post('code', 'enter')->middleware('throttle:20,1')->name('enter');
            Route::post('list', 'load')->middleware('throttle:20,1')->name('load');
        });
        Route::controller(\App\Http\Controllers\Admin\WhatsAppSettingsController::class)->prefix('settings/whatsapp')->name('whatsapp-settings.')->group(function () {
            Route::get('/', 'show')->name('show');
            Route::put('/', 'save')->name('save');
            Route::post('connect', 'connect')->name('connect');
            Route::post('check', 'check')->name('check');
            Route::post('register', 'register')->middleware('throttle:10,1')->name('register');
            Route::post('texts', 'askApproval')->name('texts');
            Route::post('test', 'test')->middleware('throttle:10,1')->name('test');
            Route::post('disconnect', 'disconnect')->name('disconnect');
        });

        /*
         * EdutrustPay connection settings.
         *
         * Fine-grained permissions are applied in the controller's constructor:
         * viewing, changing and testing the credentials are separate, because a
         * wrong value here stops reporting with no visible error at this end —
         * from the body's console the school simply goes quiet.
         */
        Route::get('edutrustpay', [EdutrustPayController::class, 'index'])->middleware('permission:edutrustpay-reporting.view')->name('edutrustpay.index');
        Route::put('edutrustpay/{branch}', [EdutrustPayController::class, 'update'])->name('edutrustpay.update');
        Route::post('edutrustpay/{branch}/test', [EdutrustPayController::class, 'test'])->name('edutrustpay.test');
        Route::post('edutrustpay/send-now', [EdutrustPayController::class, 'sendNow'])->name('edutrustpay.send-now');

        // Roles & Permissions
        Route::resource('roles', RoleController::class);

        // Fee Categories
        Route::resource('fee-categories', FeeCategoryController::class)->except(['show']);

        // Fee Discounts
        Route::get('fee-discounts', [FeeDiscountController::class, 'index'])->name('fee-discounts.index');
        Route::get('fee-discounts/create', [FeeDiscountController::class, 'create'])->name('fee-discounts.create');
        Route::post('fee-discounts', [FeeDiscountController::class, 'store'])->name('fee-discounts.store');
        Route::delete('fee-discounts/{feeDiscount}', [FeeDiscountController::class, 'destroy'])->name('fee-discounts.destroy');
        Route::post('fee-discount-requests/{discountRequest}/approve', [FeeDiscountController::class, 'approve'])->name('fee-discounts.requests.approve');
        Route::post('fee-discount-requests/{discountRequest}/reject', [FeeDiscountController::class, 'reject'])->name('fee-discounts.requests.reject');
        Route::delete('fee-discount-requests/{discountRequest}', [FeeDiscountController::class, 'withdraw'])->name('fee-discounts.requests.withdraw');

        // Collect Fees
        Route::get('collect-fees', [FeeCollectionController::class, 'index'])->name('collect-fees.index');
        Route::post('collect-fees/store-payment', [FeeCollectionController::class, 'storePayment'])->name('collect-fees.store-payment');
        Route::get('collect-fees/receipt/{payment}', [FeeCollectionController::class, 'receipt'])->name('collect-fees.receipt');
        Route::get('collect-fees/receipts', [FeeCollectionController::class, 'receipts'])->name('collect-fees.receipts');
        Route::get('collect-fees/split-preview', [FeeCollectionController::class, 'splitPreview'])->name('collect-fees.split-preview');

        // The activity bubble's quick tasks: each carries the right of the
        // screen it saves through.
        Route::controller(\App\Http\Controllers\ActivityTaskController::class)->prefix('activity/task')->name('activity.task.')->group(function () {
            Route::middleware('permission:fee-collection.collect')->group(function () {
                Route::get('payment/students', 'paymentStudents')->name('payment.students');
                Route::get('payment/student/{student}', 'paymentStudent')->name('payment.student');
                Route::get('payment/spread', 'paymentSpread')->name('payment.spread');
                Route::post('payment', 'paymentSave')->middleware('throttle:30,1,pay')->name('payment.save');
            });
            Route::middleware('permission:parent-payment.view')->group(function () {
                Route::get('receipts', 'receipts')->middleware('permission:parent-payment.approve')->name('receipts');
                Route::get('receipts/{submission}', 'receipt')->middleware('permission:parent-payment.approve')->name('receipt');
                Route::post('receipts/{submission}/approve', 'receiptApprove')->middleware('permission:parent-payment.approve')->name('receipt.approve');
                Route::post('receipts/{submission}/reject', 'receiptReject')->middleware('permission:parent-payment.reject')->name('receipt.reject');
            });
        });
        Route::get('prior-payments', [\App\Http\Controllers\Admin\PriorPaymentImportController::class, 'index'])->name('prior-payments.index');
        Route::get('prior-payments/template', [\App\Http\Controllers\Admin\PriorPaymentImportController::class, 'template'])->name('prior-payments.template');
        Route::post('prior-payments', [\App\Http\Controllers\Admin\PriorPaymentImportController::class, 'upload'])->name('prior-payments.upload');

        // A school year from before the system: where pupils were, their
        // results as proclaimed, and what was left unpaid.
        Route::controller(\App\Http\Controllers\Admin\PastYearController::class)->prefix('past-years')->name('past-years.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('{year}', 'show')->name('show');
            Route::get('{year}/placement/{section}', 'placement')->name('placement');
            Route::post('{year}/placement/{section}', 'place')->name('place');
            Route::get('{year}/sheets/{section}/{term}', 'sheet')->name('sheet');
            Route::get('{year}/sheets/{section}/{term}/template', 'template')->name('template');
            Route::post('{year}/sheets/{section}/{term}', 'upload')->name('upload');
            Route::post('{year}/sheets/{section}/{term}/evidence', 'attachEvidence')->name('evidence.store');
            Route::get('{year}/sheets/{section}/{term}/evidence', 'evidence')->name('evidence');
            Route::post('{year}/sheets/{section}/{term}/verify', 'verify')->name('verify');
            Route::post('{year}/sheets/{section}/{term}/reopen', 'reopen')->name('reopen');
            Route::get('{year}/unpaid/template', 'arrearsTemplate')->name('arrears.template');
            Route::post('{year}/unpaid', 'arrears')->name('arrears');
            Route::get('{year}/pupils/{student}', 'record')->name('record');
        });
        Route::get('collect-fees/streams-by-form/{form}', [FeeCollectionController::class, 'streamsByForm'])->name('collect-fees.streams-by-form');
        Route::get('collect-fees/sections-by-form/{form}', [FeeCollectionController::class, 'sectionsByForm'])->name('collect-fees.sections-by-form');

        // Quick Assign Fee
        Route::get('quick-assign', [FeeQuickAssignController::class, 'create'])->name('quick-assign.create');
        Route::post('quick-assign', [FeeQuickAssignController::class, 'store'])->name('quick-assign.store');
        Route::get('quick-assign/search-students', [FeeQuickAssignController::class, 'searchStudents'])->name('quick-assign.search-students');
        Route::get('quick-assign/check-fee', [FeeQuickAssignController::class, 'checkFee'])->name('quick-assign.check-fee');

        // A pupil changed class or residence: what becomes of the bill
        Route::get('bill-review/{enrollment}', [\App\Http\Controllers\Admin\BillReviewController::class, 'edit'])->name('bill-review.edit');
        Route::put('bill-review/{enrollment}', [\App\Http\Controllers\Admin\BillReviewController::class, 'update'])->name('bill-review.update');

        // Assignment History
        Route::get('assignment-history', [FeeAssignmentHistoryController::class, 'index'])->name('assignment-history.index');
        Route::get('assignment-history/streams-by-form/{form}', [FeeAssignmentHistoryController::class, 'streamsByForm'])->name('assignment-history.streams-by-form');
        Route::get('assignment-history/{studentFee}', [FeeAssignmentHistoryController::class, 'show'])->name('assignment-history.show');
        Route::put('assignment-history/{studentFee}/amount', [FeeAssignmentHistoryController::class, 'updateAmount'])->name('assignment-history.amount');
        Route::put('assignment-history/{studentFee}/due-date', [FeeAssignmentHistoryController::class, 'updateDueDate'])->name('assignment-history.due-date');
        Route::post('assignment-history/{studentFee}/transfer', [FeeAssignmentHistoryController::class, 'transfer'])->name('assignment-history.transfer');
        Route::delete('assignment-history/{studentFee}', [FeeAssignmentHistoryController::class, 'destroy'])->name('assignment-history.destroy');

        // Fee Reports
        Route::get('fee-reports', [FeeReportController::class, 'index'])->name('fee-reports.index');
        Route::get('fee-reports/partial-payments', [FeeReportController::class, 'partial'])->name('fee-reports.partial');
        Route::get('fee-reports/defaulters', [FeeReportController::class, 'defaulters'])->name('fee-reports.defaulters');
        Route::get('fee-reports/defaulters/export', [FeeReportController::class, 'defaultersCsv'])->name('fee-reports.defaulters.csv');
        Route::get('fee-reports/partial-payments/export', [FeeReportController::class, 'partialCsv'])->name('fee-reports.partial.csv');

        // Payment Plans
        Route::get('payment-plans', [PaymentPlanController::class, 'index'])->name('payment-plans.index');
        Route::get('payment-plans/create', [PaymentPlanController::class, 'create'])->name('payment-plans.create');
        Route::get('payment-plans/search-students', [PaymentPlanController::class, 'searchStudents'])->name('payment-plans.search-students');
        Route::get('payment-plans/student-fees/{student}', [PaymentPlanController::class, 'studentFees'])->name('payment-plans.student-fees');
        Route::post('payment-plans', [PaymentPlanController::class, 'store'])->name('payment-plans.store');
        Route::get('payment-plans/{paymentPlan}', [PaymentPlanController::class, 'show'])->name('payment-plans.show');
        Route::patch('payment-plans/{paymentPlan}/cancel', [PaymentPlanController::class, 'cancel'])->name('payment-plans.cancel');

        // Bulk Student Upload
        Route::get('bulk-upload', [BulkUploadController::class, 'index'])->name('bulk-upload.index');
        Route::get('bulk-upload/template', [BulkUploadController::class, 'template'])->name('bulk-upload.template');
        Route::post('bulk-upload', [BulkUploadController::class, 'upload'])->name('bulk-upload.upload');

        // Promotion
        Route::get('promotion', [PromotionController::class, 'index'])->name('promotion.index');
        Route::post('promotion/process', [PromotionController::class, 'process'])->name('promotion.process');
        Route::post('promotion/{enrollment}/undo', [PromotionController::class, 'undo'])->name('promotion.undo');

        // Reports & Analytics
        Route::get('reports', [ReportsController::class, 'index'])->name('reports.index');

    });

    // ═══════════════════════════════════════════════════════════════
    // Student Management — admin AND staff.
    // A SIBLING of the admin-only group above, not a child: nesting it inside
    // `role:super_admin,admin` meant the outer middleware rejected `staff`
    // before this one was ever consulted, so the carve-out never applied.
    // ═══════════════════════════════════════════════════════════════
    Route::middleware('role:super_admin,admin,staff,accountant,receptionist')->prefix('admin')->name('admin.')->group(function () {
            // Leaving, and the roll of those who have left.
        Route::get('students/archive', [StudentExitController::class, 'index'])->name('students.archive');
        Route::get('certificates-issued', [\App\Http\Controllers\Admin\IssuedDocumentController::class, 'index'])->name('issued-documents.index');
        // Pupils and classes at a level the school no longer runs.
        Route::get('students/out-of-scope', [OutOfScopeController::class, 'index'])->name('students.out-of-scope');
        Route::post('students/out-of-scope/exit', [OutOfScopeController::class, 'exitClass'])->name('students.out-of-scope.exit');
        Route::post('students/out-of-scope/retire', [OutOfScopeController::class, 'retireClasses'])->name('students.out-of-scope.retire');
        Route::get('students/{student}/exit', [StudentExitController::class, 'create'])->name('students.exit');
        Route::post('students/{student}/exit', [StudentExitController::class, 'store'])->name('students.exit.store');
        Route::get('students/{student}/readmit', [StudentExitController::class, 'returning'])->name('students.returning');
        Route::post('students/{student}/readmit', [StudentExitController::class, 'readmit'])->name('students.readmit');
        Route::get('students/{student}/leaving-certificate', [StudentExitController::class, 'certificate'])->name('students.leaving-certificate');

        // One pupil across every term they have been here.
        Route::get('students/{student}/history', [StudentController::class, 'history'])->name('students.history');
        Route::get('students/{student}/history.pdf', [StudentController::class, 'historyPdf'])->name('students.history.pdf');
        Route::get('students/form-streams/{form}', [StudentController::class, 'getFormStreams'])->name('students.form-streams');
            Route::get('students/form-sections/{form}', [StudentController::class, 'getFormSections'])->name('students.form-sections');
            Route::resource('students', StudentController::class)->except(['destroy']);

            // Group Enrol
            Route::get('group-enrol', [GroupEnrolController::class, 'index'])->name('group-enrol.index');
            Route::post('group-enrol/enrol', [GroupEnrolController::class, 'enrol'])->name('group-enrol.enrol');
            Route::get('group-enrol/streams/{form}', [GroupEnrolController::class, 'streams'])->name('group-enrol.streams');
            Route::get('group-enrol/sections/{form}', [GroupEnrolController::class, 'sections'])->name('group-enrol.sections');
            Route::get('group-enrol/preview-subjects', [GroupEnrolController::class, 'previewSubjects'])->name('group-enrol.preview-subjects');

            // Subject Add/Drop
            // Adding and dropping subjects is about electives, which a
            // nursery or primary pupil does not have — every subject is core.
            Route::get('subject-add-drop', [SubjectAddDropController::class, 'index'])
                ->middleware('school-level:secondary')->name('subject-add-drop.index');
            Route::get('subject-add-drop/load/{student}', [SubjectAddDropController::class, 'loadStudent'])->name('subject-add-drop.load');
            Route::post('subject-add-drop/add', [SubjectAddDropController::class, 'addSubject'])->name('subject-add-drop.add');
            Route::post('subject-add-drop/drop', [SubjectAddDropController::class, 'dropSubject'])->name('subject-add-drop.drop');
    });
});

// ═══════════════════════════════════════════════════════════════
// Finance: Accounts (Income/Expense) + Payment Accounts
// Accessible to super_admin, admin and accountant.
// ═══════════════════════════════════════════════════════════════
Route::middleware(['auth', 'role:super_admin,admin,accountant'])->prefix('admin')->name('admin.')->group(function () {

    // Income & Expense
    Route::get('account/entry-check', [\App\Http\Controllers\Admin\EntryCheckController::class, 'show'])->name('account.entry-check');
    Route::get('account/income/report', [IncomeController::class, 'report'])->name('account.income.report');
    Route::get('account/expense/report', [ExpenseController::class, 'report'])->name('account.expense.report');
    Route::resource('account/income', IncomeController::class)->except(['show'])->names('account.income');
    Route::resource('account/income-category', IncomeCategoryController::class)->only(['index', 'store', 'update', 'destroy'])->names('account.income-category');
    Route::resource('account/expense', ExpenseController::class)->except(['show'])->names('account.expense');
    Route::resource('account/expense-category', ExpenseCategoryController::class)->only(['index', 'store', 'update', 'destroy'])->names('account.expense-category');
    Route::get('account/outcome', [OutcomeController::class, 'index'])->name('account.outcome.index');

    // Payment Accounts
    Route::resource('payment-account', PaymentAccountController::class)->except(['show']);
    Route::get('payment-account/{payment_account}/account-book', [PaymentAccountController::class, 'accountBook'])->name('payment-account.account-book');
    Route::get('payment-account/{payment_account}/deposit', [PaymentAccountController::class, 'depositForm'])->name('payment-account.deposit-form');
    Route::post('payment-account/{payment_account}/deposit', [PaymentAccountController::class, 'deposit'])->name('payment-account.deposit');
    Route::get('payment-account/{payment_account}/withdraw', [PaymentAccountController::class, 'withdrawForm'])->name('payment-account.withdraw-form');
    Route::post('payment-account/{payment_account}/withdraw', [PaymentAccountController::class, 'withdraw'])->name('payment-account.withdraw');
    Route::post('payment-account/{payment_account}/recompute', [PaymentAccountController::class, 'recompute'])->name('payment-account.recompute');
    Route::post('payment-account/{payment_account}/prepare-opening', [PaymentAccountController::class, 'prepareOpening'])->name('payment-account.prepare-opening');
    Route::delete('payment-account/transaction/{transaction}', [PaymentAccountController::class, 'destroyTransaction'])->name('payment-account.transaction.destroy');

    // Transfers
    Route::resource('payment-account-transfer', PaymentAccountTransferController::class)->only(['index', 'create', 'store', 'destroy']);

    // Reports + deferred linking
    Route::get('payment-account-report/cashflow', [PaymentAccountReportController::class, 'cashflow'])->name('payment-account-report.cashflow');
    Route::get('payment-account-report/summary', [PaymentAccountReportController::class, 'summary'])->name('payment-account-report.summary');
    Route::get('payment-account-report/unlinked', [PaymentAccountReportController::class, 'unlinked'])->name('payment-account-report.unlinked');
    Route::post('payment-account-report/link', [PaymentAccountReportController::class, 'link'])->name('payment-account-report.link');
    Route::get('payment-account-report/statement/{payment_account}', [PaymentAccountReportController::class, 'statement'])->name('payment-account-report.statement');

    // ── Cash Book ──
    Route::get('daybook', [DaybookController::class, 'index'])->name('daybook.index');
    Route::get('daybook/year', [DaybookController::class, 'year'])->name('daybook.year');
    Route::get('daybook/analysis', [DaybookController::class, 'analysis'])->name('daybook.analysis');
    Route::post('daybook/analysis/pdf', [DaybookController::class, 'analysisPdf'])->name('daybook.analysis.pdf');
    Route::get('daybook/excel', [DaybookController::class, 'excel'])->name('daybook.excel');
    Route::get('daybook/summary', [DaybookController::class, 'summary'])->name('daybook.summary');
    Route::get('daybook/pdf', [DaybookController::class, 'pdf'])->name('daybook.pdf');
    Route::get('daybook/csv', [DaybookController::class, 'csv'])->name('daybook.csv');

    // ── Budgets ──
    // The rows of the Income & Expenditure sheet, and the sheet itself.
    Route::get('budget-line', [BudgetLineController::class, 'index'])->name('budget-line.index');
    Route::post('budget-line/template', [BudgetLineController::class, 'loadTemplate'])->name('budget-line.template');
    Route::post('budget-line', [BudgetLineController::class, 'store'])->name('budget-line.store');
    Route::post('budget-line/reorder', [BudgetLineController::class, 'reorder'])->name('budget-line.reorder');
    Route::post('budget-line/auto-sort', [BudgetLineController::class, 'autoSort'])->name('budget-line.auto-sort');
    Route::put('budget-line/{line}', [BudgetLineController::class, 'update'])->name('budget-line.update');
    Route::post('budget-line/{line}/toggle', [BudgetLineController::class, 'toggle'])->name('budget-line.toggle');
    Route::delete('budget-line/{line}', [BudgetLineController::class, 'destroy'])->name('budget-line.destroy');
    Route::post('budget-line/{line}/category', [BudgetLineController::class, 'storeCategory'])->name('budget-line.category');
    Route::post('budget-line/{line}/link', [BudgetLineController::class, 'linkCategory'])->name('budget-line.link');

    Route::get('budget-sheet', [BudgetSheetController::class, 'index'])->name('budget-sheet.index');
    Route::post('budget-sheet', [BudgetSheetController::class, 'store'])->name('budget-sheet.store');
    Route::get('budget-sheet/{budget}', [BudgetSheetController::class, 'show'])->name('budget-sheet.show');
    Route::get('budget-sheet/{budget}/pdf', [BudgetSheetController::class, 'pdf'])->name('budget-sheet.pdf');
    Route::get('budget-sheet/{budget}/csv', [BudgetSheetController::class, 'csv'])->name('budget-sheet.csv');
    Route::post('budget-sheet/{budget}/figures', [BudgetSheetController::class, 'saveFigures'])->name('budget-sheet.figures');
    Route::post('budget-sheet/{budget}/forecast', [BudgetSheetController::class, 'forecast'])->name('budget-sheet.forecast');
    Route::post('budget-sheet/{budget}/period', [BudgetSheetController::class, 'updatePeriod'])->name('budget-sheet.period');
    Route::delete('budget-sheet/{budget}', [BudgetSheetController::class, 'destroy'])->name('budget-sheet.destroy');

    Route::get('budget-dashboard', [BudgetDashboardController::class, 'index'])->name('budget-dashboard');
    Route::get('budget/{budget}/summary-json', [BudgetDashboardController::class, 'summary'])->name('budget.summary-json');
    Route::get('budget/{budget}/monthly', [BudgetController::class, 'monthly'])->name('budget.monthly');

    // Budget reports
    Route::get('budget-report/performance', [BudgetReportController::class, 'performance'])->name('budget-report.performance');
    Route::get('budget-report/variance', [BudgetReportController::class, 'variance'])->name('budget-report.variance');
    Route::get('budget-report/department', [BudgetReportController::class, 'department'])->name('budget-report.department');
    Route::get('budget-report/cashflow', [BudgetReportController::class, 'cashflow'])->name('budget-report.cashflow');

    // Budget lifecycle + revise
    Route::post('budget/{budget}/submit', [BudgetController::class, 'submitForApproval'])->name('budget.submit');
    Route::post('budget/{budget}/approve', [BudgetController::class, 'approve'])->name('budget.approve');
    Route::post('budget/{budget}/activate', [BudgetController::class, 'activate'])->name('budget.activate');
    Route::post('budget/{budget}/close', [BudgetController::class, 'close'])->name('budget.close');
    Route::post('budget/{budget}/cancel', [BudgetController::class, 'cancel'])->name('budget.cancel');
    Route::post('budget/{budget}/revise', [BudgetController::class, 'revise'])->name('budget.revise');

    // Budget allocations (nested under a budget for store; shallow for update/destroy)
    Route::post('budget/{budget}/allocations', [BudgetAllocationController::class, 'store'])->name('budget.allocations.store');
    Route::get('budget/{budget}/allocations-json', [BudgetAllocationController::class, 'byBudget'])->name('budget.allocations.json');
    Route::put('budget-allocations/{allocation}', [BudgetAllocationController::class, 'update'])->name('budget.allocations.update');
    Route::delete('budget-allocations/{allocation}', [BudgetAllocationController::class, 'destroy'])->name('budget.allocations.destroy');

    // Budget CRUD (after the specific routes above so they take precedence)
    Route::resource('budget', BudgetController::class)->except(['show']);
    Route::get('budget/{budget}', [BudgetController::class, 'show'])->name('budget.show');

    // ═══════════════════════════════════════════════════════════════
    // OHADA Accounting (General Ledger)
    // ═══════════════════════════════════════════════════════════════

    // Chart of Accounts
    Route::get('chart-of-accounts/by-class', [ChartOfAccountController::class, 'getByClass'])->name('chart-of-accounts.by-class');
    Route::post('chart-of-accounts/{chart_of_account}/toggle-status', [ChartOfAccountController::class, 'toggleStatus'])->name('chart-of-accounts.toggle-status');
    Route::resource('chart-of-accounts', ChartOfAccountController::class)->except(['show']);

    // Fiscal Years & Periods
    Route::post('fiscal-years/{fiscalYear}/set-active', [FiscalYearController::class, 'setActive'])->name('fiscal-years.set-active');
    Route::post('fiscal-years/{fiscalYear}/close', [FiscalYearController::class, 'close'])->name('fiscal-years.close');
    Route::get('fiscal-years/{fiscalYear}/closing', [FiscalYearController::class, 'previewClosing'])->name('fiscal-years.closing');
    Route::post('fiscal-years/{fiscalYear}/closing/confirm', [FiscalYearController::class, 'confirmChecklist'])->name('fiscal-years.closing.confirm');
    Route::post('fiscal-years/{fiscalYear}/reopen', [FiscalYearController::class, 'reopen'])->name('fiscal-years.reopen');
    Route::post('fiscal-years/{fiscalYear}/allocate-result', [FiscalYearController::class, 'allocateResult'])->name('fiscal-years.allocate-result');
    Route::post('fiscal-years/{fiscalYear}/allocate-result/undo', [FiscalYearController::class, 'undoAllocation'])->name('fiscal-years.allocate-result.undo');
    Route::resource('fiscal-years', FiscalYearController::class)->only(['index', 'store', 'destroy']);

    // Journal Entries
        // Recurring journal entry templates.
        Route::get('recurring-entries', [RecurringEntryController::class, 'index'])->name('recurring-entries.index');
        Route::get('recurring-entries/create', [RecurringEntryController::class, 'create'])->name('recurring-entries.create');
        Route::post('recurring-entries', [RecurringEntryController::class, 'store'])->name('recurring-entries.store');
        Route::post('recurring-entries/process-all', [RecurringEntryController::class, 'processAll'])->name('recurring-entries.process-all');
        Route::get('recurring-entries/{recurringEntry}', [RecurringEntryController::class, 'show'])->name('recurring-entries.show');
        Route::get('recurring-entries/{recurringEntry}/edit', [RecurringEntryController::class, 'edit'])->name('recurring-entries.edit');
        Route::put('recurring-entries/{recurringEntry}', [RecurringEntryController::class, 'update'])->name('recurring-entries.update');
        Route::delete('recurring-entries/{recurringEntry}', [RecurringEntryController::class, 'destroy'])->name('recurring-entries.destroy');
        Route::post('recurring-entries/{recurringEntry}/pause', [RecurringEntryController::class, 'pause'])->name('recurring-entries.pause');
        Route::post('recurring-entries/{recurringEntry}/resume', [RecurringEntryController::class, 'resume'])->name('recurring-entries.resume');
        Route::post('recurring-entries/{recurringEntry}/skip-next', [RecurringEntryController::class, 'skipNext'])->name('recurring-entries.skip-next');
        Route::post('recurring-entries/{recurringEntry}/process', [RecurringEntryController::class, 'process'])->name('recurring-entries.process');
        Route::post('recurring-entries/{recurringEntry}/duplicate', [RecurringEntryController::class, 'duplicate'])->name('recurring-entries.duplicate');

    Route::post('journal-entries/{journal_entry}/post', [JournalEntryController::class, 'post'])->name('journal-entries.post');
    Route::post('journal-entries/{journal_entry}/unpost', [JournalEntryController::class, 'unpost'])->name('journal-entries.unpost');
    Route::resource('journal-entries', JournalEntryController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update', 'destroy']);

    // Month controls, supplier bills, bank reconciliation, financial health
    // (paxhitestbed parity, 2026-11-24). One file each.
    foreach (['periods', 'payables', 'bank', 'health', 'review', 'accrual'] as $accountingRoutes) {
        require __DIR__.'/accounting/'.$accountingRoutes.'.php';
    }

    // Transaction Mappings (auto-posting config)
    // Staff attendance (daily register + monthly summary)
    Route::get('staff-attendance', [StaffAttendanceController::class, 'index'])->name('staff-attendance.index');
    Route::post('staff-attendance', [StaffAttendanceController::class, 'store'])->name('staff-attendance.store');
    Route::get('staff-attendance/report', [StaffAttendanceController::class, 'report'])->name('staff-attendance.report');

    // Lessons given by staff paid by the hour (fills in the hours of their payslip)
    Route::controller(\App\Http\Controllers\Admin\StaffHourlyAttendanceController::class)->prefix('hourly-attendance')->name('hourly-attendance.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('report', 'report')->name('report');
        Route::get('report/{staff}', 'details')->name('details');
    });

    // Staff leave
    Route::get('leaves', [LeaveController::class, 'index'])->name('leaves.index');
    Route::post('leaves', [LeaveController::class, 'store'])->name('leaves.store');
    Route::get('leaves/remaining', [LeaveController::class, 'remaining'])->name('leaves.remaining');
    Route::post('leaves/{leave}/approve', [LeaveController::class, 'approve'])->name('leaves.approve');
    Route::post('leaves/{leave}/reject', [LeaveController::class, 'reject'])->name('leaves.reject');
    Route::delete('leaves/{leave}', [LeaveController::class, 'destroy'])->name('leaves.destroy');

    Route::get('leave-types', [LeaveTypeController::class, 'index'])->name('leave-types.index');
    Route::post('leave-types', [LeaveTypeController::class, 'store'])->name('leave-types.store');
    Route::put('leave-types/{leaveType}', [LeaveTypeController::class, 'update'])->name('leave-types.update');
    Route::delete('leave-types/{leaveType}', [LeaveTypeController::class, 'destroy'])->name('leave-types.destroy');

    // Student credits (over-payments held on account)
    Route::get('student-credits', [StudentCreditController::class, 'index'])->name('student-credits.index');
    Route::post('student-credits/apply', [StudentCreditController::class, 'apply'])->name('student-credits.apply');
    Route::get('student-credits/{credit}', [StudentCreditController::class, 'show'])->name('student-credits.show');
    Route::post('student-credits/{credit}/refunds', [StudentCreditController::class, 'requestRefund'])->name('student-credits.refunds.request');
    Route::post('student-credit-refunds/{refund}/approve', [StudentCreditController::class, 'approveRefund'])->name('student-credits.refunds.approve');
    Route::post('student-credit-refunds/{refund}/reject', [StudentCreditController::class, 'rejectRefund'])->name('student-credits.refunds.reject');
    Route::post('student-credit-refunds/{refund}/process', [StudentCreditController::class, 'processRefund'])->name('student-credits.refunds.process');

    // Late-payment penalties
    Route::get('fee-fines', [FeeFineController::class, 'index'])->name('fee-fines.index');
    Route::post('fee-fines', [FeeFineController::class, 'store'])->name('fee-fines.store');
    Route::put('fee-fines/{feeFine}', [FeeFineController::class, 'update'])->name('fee-fines.update');
    Route::delete('fee-fines/{feeFine}', [FeeFineController::class, 'destroy'])->name('fee-fines.destroy');
    Route::post('fee-fines/accrue', [FeeFineController::class, 'accrue'])->name('fee-fines.accrue');

    // Fixed assets and depreciation
    Route::get('fixed-assets', [FixedAssetController::class, 'index'])->name('fixed-assets.index');
    Route::post('fixed-assets', [FixedAssetController::class, 'store'])->name('fixed-assets.store');
    Route::get('fixed-assets/categories', [FixedAssetController::class, 'categories'])->name('fixed-assets.categories');
    Route::post('fixed-assets/categories', [FixedAssetController::class, 'storeCategory'])->name('fixed-assets.categories.store');
    Route::post('fixed-assets/post-due', [FixedAssetController::class, 'postDue'])->name('fixed-assets.post-due');
    Route::get('fixed-assets/register', [FixedAssetController::class, 'register'])->name('fixed-assets.register');
    Route::get('fixed-assets/depreciation-report', [FixedAssetController::class, 'depreciationReport'])->name('fixed-assets.depreciation-report');
    Route::get('fixed-assets/{fixedAsset}/edit', [FixedAssetController::class, 'edit'])->name('fixed-assets.edit');
    Route::put('fixed-assets/{fixedAsset}', [FixedAssetController::class, 'update'])->name('fixed-assets.update');
    Route::delete('fixed-assets/{fixedAsset}', [FixedAssetController::class, 'destroy'])->name('fixed-assets.destroy');
    Route::get('fixed-assets/{fixedAsset}/schedule', [FixedAssetController::class, 'schedule'])->name('fixed-assets.schedule');
    Route::post('fixed-assets/{fixedAsset}/generate', [FixedAssetController::class, 'generate'])->name('fixed-assets.generate');
    Route::post('fixed-assets/{fixedAsset}/dispose', [FixedAssetController::class, 'dispose'])->name('fixed-assets.dispose');
    Route::post('fixed-assets/{fixedAsset}/reverse-all', [FixedAssetController::class, 'reverseAll'])->name('fixed-assets.reverse-all');
    Route::post('fixed-assets/{fixedAsset}/prepare-entry', [FixedAssetController::class, 'prepareEntry'])->name('fixed-assets.prepare-entry');
    Route::post('depreciation/{schedule}/post', [FixedAssetController::class, 'postPeriod'])->name('depreciation.post');
    Route::post('depreciation/{schedule}/reverse', [FixedAssetController::class, 'reversePeriod'])->name('depreciation.reverse');

    // Accounting reports (read-only analysis)
    Route::prefix('accounting-reports')->name('accounting-reports.')->group(function () {
        Route::get('/', [AccountingReportsController::class, 'index'])->name('index');
        Route::get('receivables-aging', [AccountingReportsController::class, 'receivablesAging'])->name('receivables-aging');
        Route::get('payables-aging', [AccountingReportsController::class, 'payablesAging'])->name('payables-aging');
        Route::get('student-fee-aging', [AccountingReportsController::class, 'studentFeeAging'])->name('student-fee-aging');
        Route::get('budget-vs-actual', [AccountingReportsController::class, 'budgetVsActual'])->name('budget-vs-actual');
        Route::get('cash-flow-statement', [AccountingReportsController::class, 'cashFlowStatement'])->name('cash-flow-statement');
        Route::get('comparative-cash-flow', [AccountingReportsController::class, 'comparativeCashFlow'])->name('comparative-cash-flow');
        Route::get('cash-flow-statement/export', [AccountingReportsController::class, 'exportCashFlow'])->name('cash-flow-export');
        Route::get('aging/{report}/export', [AccountingReportsController::class, 'exportAging'])->name('aging-export');
    });

    Route::get('account-mappings', [AccountMappingController::class, 'index'])->name('account-mappings.index');
    Route::post('account-mappings/save', [AccountMappingController::class, 'save'])->name('account-mappings.save');
    Route::post('account-mappings/fill-usual', [AccountMappingController::class, 'fillUsual'])->name('account-mappings.fill-usual');
    Route::get('account-mappings/unmapped', [AccountMappingController::class, 'unmapped'])->name('account-mappings.unmapped');
    Route::post('account-mappings/unmapped/post', [AccountMappingController::class, 'postUnmapped'])->name('account-mappings.post-unmapped');

    // Accounting Reports (all summed from posted journal lines)
    Route::get('accounting-reports/general-ledger', [GeneralLedgerController::class, 'index'])->name('accounting-reports.general-ledger');
    Route::get('accounting-reports/account-ledger', [GeneralLedgerController::class, 'account'])->name('accounting-reports.account-ledger');
    Route::get('accounting-reports/account-ledger/export', [GeneralLedgerController::class, 'accountExport'])->name('accounting-reports.account-ledger-export');
    Route::get('accounting-reports/trial-balance', [GeneralLedgerController::class, 'trialBalance'])->name('accounting-reports.trial-balance');
    Route::get('accounting-reports/balance-sheet', [GeneralLedgerController::class, 'balanceSheet'])->name('accounting-reports.balance-sheet');
    Route::get('accounting-reports/income-statement', [GeneralLedgerController::class, 'incomeStatement'])->name('accounting-reports.income-statement');
    Route::get('accounting-reports/ledger-health', [GeneralLedgerController::class, 'health'])->name('accounting-reports.ledger-health');
    Route::get('accounting-reports/statements/{report}/export', [GeneralLedgerController::class, 'export'])
        ->whereIn('report', ['trial-balance', 'balance-sheet', 'income-statement'])->name('accounting-reports.statement-export');
    Route::get('accounting-reports/financial-report', [GeneralLedgerController::class, 'financialReport'])->name('accounting-reports.financial-report');

    // ═══════════════════════════════════════════════════════════════
    // Human Resources (Staff + Payroll + Tax)
    // ═══════════════════════════════════════════════════════════════

    // Staff
    Route::post('staff/id-cards/print', [StaffIdCardController::class, 'print'])->name('staff.id-cards.print');
    Route::post('staff/{staff}/notes', [StaffNoteController::class, 'store'])->name('staff.notes.store');
    Route::delete('staff-notes/{note}', [StaffNoteController::class, 'destroy'])->name('staff.notes.destroy');
    Route::resource('staff', StaffController::class);

    // Org / payroll config (simple lists)
    Route::resource('designations', DesignationController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::resource('work-shifts', WorkShiftTypeController::class)->only(['index', 'store', 'update', 'destroy'])->parameters(['work-shifts' => 'work_shift']);
    Route::resource('allowance-types', AllowanceTypeController::class)->only(['index', 'store', 'update', 'destroy'])->parameters(['allowance-types' => 'allowance_type']);
    Route::resource('deduction-types', DeductionTypeController::class)->only(['index', 'store', 'update', 'destroy'])->parameters(['deduction-types' => 'deduction_type']);

    // Tax engine
    Route::resource('tax-groups', TaxGroupController::class)->except(['show'])->parameters(['tax-groups' => 'tax_group']);
    Route::get('tax-settings', [TaxSettingController::class, 'index'])->name('tax-settings.index');
    Route::post('tax-settings', [TaxSettingController::class, 'store'])->name('tax-settings.store');
    Route::put('tax-settings/{tax_setting}', [TaxSettingController::class, 'update'])->name('tax-settings.update');
    Route::delete('tax-settings/{tax_setting}', [TaxSettingController::class, 'destroy'])->name('tax-settings.destroy');
    Route::get('tax-settings/{tax_setting}/exemptions', [TaxSettingController::class, 'exemptions'])->name('tax-settings.exemptions');
    Route::post('tax-settings/{tax_setting}/exemptions', [TaxSettingController::class, 'storeExemption'])->name('tax-settings.exemptions.store');
    Route::delete('tax-exemptions/{exemption}', [TaxSettingController::class, 'destroyExemption'])->name('tax-exemptions.destroy');
    Route::get('tax-report', [StaffTaxReportController::class, 'index'])->name('tax-report.index');
    Route::get('tax-report/export', [StaffTaxReportController::class, 'export'])->name('tax-report.export');

    Route::get('tax-remittances', [TaxRemittanceController::class, 'index'])->name('tax-remittances.index');
    Route::post('tax-remittances', [TaxRemittanceController::class, 'store'])->name('tax-remittances.store');
    Route::post('tax-remittances/{remittance}/void', [TaxRemittanceController::class, 'void'])->name('tax-remittances.void');
    // Payroll
    Route::get('payroll', [PayrollController::class, 'index'])->name('payroll.index');
    Route::get('payroll/report', [PayrollController::class, 'report'])->name('payroll.report');
    Route::get('payroll/payslips', [PayrollController::class, 'payslips'])->name('payroll.payslips');
    Route::get('payroll/{payroll}/payslip', [PayrollController::class, 'payslip'])->name('payroll.payslip');
    Route::get('payroll/generate/{staff}', [PayrollController::class, 'generate'])->name('payroll.generate');
    Route::post('payroll/generate/{staff}', [PayrollController::class, 'store'])->name('payroll.store');
    Route::post('payroll/preview/{staff}', [PayrollController::class, 'preview'])->name('payroll.preview');
    Route::post('payroll/{payroll}/pay', [PayrollController::class, 'pay'])->name('payroll.pay');
    Route::post('payroll/{payroll}/unpay', [PayrollController::class, 'unpay'])->name('payroll.unpay');
    Route::post('payroll/{payroll}/approve', [PayrollController::class, 'approve'])->name('payroll.approve');
    Route::post('payroll/{payroll}/email', [PayrollController::class, 'email'])->name('payroll.email');
    Route::post('payroll/bulk', [PayrollController::class, 'bulk'])->name('payroll.bulk');
    Route::get('payroll/bank-file', [PayrollController::class, 'bankFile'])->name('payroll.bank-file');
    Route::get('payroll/settings', [\App\Http\Controllers\Admin\PayrollSettingController::class, 'index'])->name('payroll-settings.index');
    Route::put('payroll/settings', [\App\Http\Controllers\Admin\PayrollSettingController::class, 'update'])->name('payroll-settings.update');
    // Staff paid by the hour: the rate card, and the hours paid
    Route::get('payroll/hours', [\App\Http\Controllers\Admin\PayrollHoursReportController::class, 'index'])->name('payroll-hours.index');
    Route::resource('hourly-rates', \App\Http\Controllers\Admin\HourlyRateController::class)->only(['index', 'store', 'update', 'destroy'])->parameters(['hourly-rates' => 'hourly_rate']);
    Route::post('hourly-rates/{hourly_rate}/toggle', [\App\Http\Controllers\Admin\HourlyRateController::class, 'toggle'])->name('hourly-rates.toggle');
    Route::get('staff-loans', [\App\Http\Controllers\Admin\StaffLoanController::class, 'index'])->name('staff-loans.index');
    Route::post('staff-loans', [\App\Http\Controllers\Admin\StaffLoanController::class, 'store'])->name('staff-loans.store');
    Route::post('staff-loans/{staffLoan}/cancel', [\App\Http\Controllers\Admin\StaffLoanController::class, 'cancel'])->name('staff-loans.cancel');
});
