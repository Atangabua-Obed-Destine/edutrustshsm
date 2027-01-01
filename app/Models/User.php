<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use Auditable;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'first_name',
        'last_name',
        'other_names',
        'email',
        'password',
        'role',
        'phone',
        'profile_photo',
        'gender',
        'is_active',
        'last_login_at',
        // HR / staff
        'staff_id', 'father_name', 'mother_name', 'date_of_birth', 'nationality',
        'religion', 'marital_status', 'blood_group', 'national_id', 'passport_no',
        'emergency_phone', 'present_address', 'permanent_address',
        'department_id', 'designation_id', 'work_shift_id', 'contract_type',
        'salary_type', 'basic_salary', 'joining_date', 'ending_date',
        'education_level', 'academy', 'graduation_year', 'graduation_field',
        'experience', 'tin_no', 'signature', 'resume', 'joining_letter',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Signing in updates last_login_at, which would otherwise write an audit
     * row on every login. Authentication events belong in their own log.
     *
     * @return array<int, string>
     */
    protected function auditExcluded(): array
    {
        return array_merge(
            ['password', 'remember_token', 'invite_token', 'updated_at', 'created_at', 'last_login_at'],
            $this->hidden ?? []
        );
    }

    /** @var array<int, string>|null Memoized permission names for this request. */
    protected ?array $permissionNames = null;

    /** @var array<int, string>|null */
    protected ?array $roleNames = null;

    /** @var array<int, string>|null */
    protected ?array $ownRolePermissions = null;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'date_of_birth' => 'date',
            'joining_date' => 'date',
            'ending_date' => 'date',
            'basic_salary' => 'decimal:2',
        ];
    }

    // ── HR / staff relations ──
    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function designation()
    {
        return $this->belongsTo(Designation::class);
    }

    public function workShift()
    {
        return $this->belongsTo(WorkShiftType::class, 'work_shift_id');
    }

    public function staffNotes()
    {
        return $this->hasMany(StaffNote::class)->latest();
    }

    public function bankAccounts()
    {
        return $this->hasMany(StaffBankAccount::class);
    }

    public function staffDocuments()
    {
        return $this->hasMany(StaffDocument::class);
    }

    public function payrolls()
    {
        return $this->hasMany(Payroll::class);
    }

    public function taxExemptions()
    {
        return $this->hasMany(StaffTaxExemption::class);
    }

    /**
     * Staff = users with a non-admin employment role. The account carries only
     * the most senior role (primaryRoleFor), so an administrator who also
     * teaches, or who is paid by the hour, is still one of the staff: left out,
     * their lessons could not be marked and their payslip could not be made.
     */
    public function scopeStaff($query)
    {
        $never = ['super_admin', 'admin', 'parent', 'student'];

        return $query->where(fn ($q) => $q->whereNotIn('role', $never)
            ->orWhere(fn ($also) => $also->whereIn('role', ['super_admin', 'admin'])
                ->where(fn ($employed) => $employed->where('salary_type', 2)
                    ->orWhereHas('roles', fn ($r) => $r->whereNotIn('name', $never)))));
    }

    /**
     * Limit users to the active branch context (or, in All-Branches mode, every
     * accessible branch). Used for branch-aware staff/teacher counts on reports.
     * Users belong to branches via the branch_user pivot.
     */
    /**
     * Put a newly made staff account in the branch it was made in (in a
     * one-branch school, that branch). Accounts made on the staff screens
     * belonged to no branch, so the branch's counts and lists left them out.
     */
    public function joinWorkingBranch(): void
    {
        $branchId = \App\Support\BranchContext::onlyBranch()
            ?? (\App\Support\BranchContext::isActive() && ! \App\Support\BranchContext::isAllBranches() ? \App\Support\BranchContext::current() : null);

        if ($branchId) {
            $this->branches()->syncWithoutDetaching([$branchId => ['is_default' => ! $this->branches()->exists()]]);
        }
    }

    public function scopeInBranchContext($query)
    {
        if (! \App\Support\BranchContext::isActive()) {
            return $query;
        }

        $ids = \App\Support\BranchContext::isAllBranches()
            ? \App\Support\BranchContext::accessibleIds()
            : [\App\Support\BranchContext::current()];

        return $query->whereHas('branches', fn ($q) => $q->whereIn('branches.id', $ids));
    }

    public function getIdCardValidityAttribute(): string
    {
        $start = $this->joining_date?->year ?? now()->year;
        $end = $this->ending_date?->year ?? ($start + 4);
        return "{$start}-{$end}";
    }

    public function getFullNameAttribute(): string
    {
        $names = trim($this->first_name . ' ' . ($this->other_names ?? '') . ' ' . $this->last_name);
        return preg_replace('/\s+/', ' ', $names);
    }

    /**
     * Every role this person holds: those ticked on their account and the one
     * named on it. A teacher who is also the bursar holds both, as in the
     * reference system, and each opens its part of the school.
     *
     * @return array<int, string>
     */
    public function roleNames(): array
    {
        return $this->roleNames ??= collect($this->roles()->pluck('name'))
            ->push($this->role)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The one role written on the account, from the roles held: the most
     * senior. Kept for the reports and lists that count by it; access itself
     * follows every role held.
     *
     * @param  array<int, string>  $names
     */
    public static function primaryRoleFor(array $names): string
    {
        foreach (['super_admin', 'admin', 'accountant', 'teacher'] as $role) {
            if (in_array($role, $names, true)) {
                return $role;
            }
        }

        return 'staff';
    }

    /**
     * People holding any of the given roles, whether it is the one written on
     * the account or one held alongside it: the teacher who keeps the bursary
     * has "accountant" written on the account and is still a teacher.
     */
    public function scopeHoldingRole($query, string ...$names)
    {
        return $query->where(fn ($q) => $q->whereIn('role', $names)
            ->orWhereHas('roles', fn ($r) => $r->whereIn('name', $names)));
    }

    /** Whether this person holds any of the given roles. */
    public function holdsRole(string ...$names): bool
    {
        return array_intersect($names, $this->roleNames()) !== [];
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isAdmin(): bool
    {
        return $this->holdsRole('super_admin', 'admin');
    }

    public function isTeacher(): bool
    {
        return $this->holdsRole('teacher');
    }

    public function isAccountant(): bool
    {
        return in_array($this->role, ['super_admin', 'admin', 'accountant']);
    }

    public function isStaff(): bool
    {
        return in_array($this->role, ['super_admin', 'admin', 'accountant', 'teacher', 'staff']);
    }

    /**
     * The first screen of a role without the dashboard, in this order.
     */
    private const HOME_SCREENS = [
        'admin.dashboard', 'admin.students.index', 'admin.admissions.applications.index', 'admin.collect-fees.index',
        'admin.marks.index', 'admin.attendance.index', 'admin.report-cards.index', 'admin.boarding.index',
        'admin.daybook.index', 'admin.account.income.index', 'admin.account.expense.index', 'admin.payment-account.index',
        'admin.budget.index', 'admin.journal-entries.index', 'admin.payroll.index', 'admin.staff.index',
        'admin.announcements.index', 'admin.events.index', 'admin.parent-portal.index', 'admin.timetable.class-schedule',
        'admin.fee-reports.index', 'admin.reports.index', 'admin.audit-log.index',
        // Then every other screen of the menu, for a role made around one of them.
        'admin.sessions.index', 'admin.terms.index', 'admin.sequences.index', 'admin.forms.index', 'admin.streams.index',
        'admin.subjects.index', 'admin.class-sections.index', 'admin.rooms.index', 'admin.batches.index',
        'admin.subject-enrollments.index', 'admin.sequence-enrollments.index', 'admin.past-years.index', 'admin.data-migration.index',
        'admin.admissions.id-cards.index', 'admin.students.archive', 'admin.group-enrol.index',
        'admin.subject-add-drop.index', 'admin.bulk-upload.index',
        'admin.exam-schedules.index', 'admin.exam-publishing.index', 'admin.analytics.index', 'admin.councils.index',
        'admin.gce.sessions.index', 'admin.attendance.report', 'admin.promotion.index',
        'admin.payments.index', 'admin.payment-plans.index', 'admin.quick-assign.create', 'admin.assignment-history.index',
        'admin.fee-structures.index', 'admin.fee-categories.index', 'admin.fee-discounts.index', 'admin.fee-fines.index',
        'admin.student-credits.index', 'admin.parent-payments.index', 'admin.parent-portal.duplicates', 'admin.pta.index',
        'admin.account.outcome.index', 'admin.account.income-category.index', 'admin.account.expense-category.index',
        'admin.payment-account-transfer.index', 'admin.payment-account-report.summary',
        'admin.budget-sheet.index', 'admin.budget-line.index', 'admin.budget-report.performance',
        'admin.chart-of-accounts.index', 'admin.fiscal-years.index', 'admin.supplier-bills.index', 'admin.suppliers.index',
        'admin.bank-reconciliations.index', 'admin.recurring-entries.index', 'admin.accounting-reports.general-ledger',
        'admin.account-mappings.index', 'admin.accounting-reports.index', 'admin.fixed-assets.index',
        'admin.leaves.index', 'admin.leave-types.index', 'admin.staff-attendance.index', 'admin.hourly-attendance.index', 'admin.payroll.report',
        'admin.staff-loans.index', 'admin.payroll-settings.index', 'admin.work-shifts.index', 'admin.designations.index',
        'admin.allowance-types.index', 'admin.deduction-types.index', 'admin.tax-groups.index', 'admin.tax-settings.index',
        'admin.tax-report.index', 'admin.tax-remittances.index', 'admin.timetable.teacher-schedule',
        'admin.roles.index', 'admin.settings.index', 'admin.edutrustpay.index', 'admin.activity-settings.index',
        'admin.whatsapp.index', 'admin.whatsapp-settings.show', 'admin.licence.show',
    ];

    /**
     * The route this user should land on after logging in: the dashboard for
     * whoever may see it, else the first screen open to them, else their own
     * account page, which says that none is.
     *
     * Null for a parent or pupil account on the staff sign-in: they have their
     * own portal, or none.
     */
    public function homeRoute(): ?string
    {
        if (in_array($this->role, ['super_admin', 'admin', 'teacher'], true)) {
            return 'admin.dashboard';
        }
        if (in_array($this->role, ['parent', 'student'], true)) {
            return null;
        }

        return collect(self::HOME_SCREENS)->first(fn (string $screen) => \App\Support\ScreenAccess::may($this, $screen)) ?? 'account.show';
    }

    public function classSections()
    {
        return $this->hasMany(ClassSection::class, 'class_teacher_id');
    }

    public function teacherSubjectAssignments()
    {
        return $this->hasMany(TeacherSubjectAssignment::class);
    }

    public function roleModel()
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /**
     * All roles assigned to this user (many-to-many).
     */
    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user')->withTimestamps();
    }

    /**
     * Put the person in these roles and no others, and write down which came
     * and went: a change of roles is a change of what they may do.
     *
     * @param  array<int, int|string>  $ids
     */
    public function giveRoles(array $ids): void
    {
        $named = fn () => $this->roles()->orderBy('name')->pluck('display_name')->all();
        $before = $named();
        $this->roles()->sync($ids);
        $this->forgetPermissions();
        if (($after = $named()) !== $before) {
            AuditLog::log('roles_changed', self::class, $this->id,
                ['account' => $this->full_name, 'roles' => implode(', ', $before)],
                ['account' => $this->full_name, 'roles' => implode(', ', $after)]);
        }
    }

    /**
     * Branches (campuses) this user may access and switch between.
     */
    public function branches()
    {
        return $this->belongsToMany(Branch::class, 'branch_user')->withPivot('is_default')->withTimestamps();
    }

    /**
     * Check if the user has a specific permission via any of their assigned roles.
     */
    public function hasPermission(string $permission): bool
    {
        if ($this->role === 'super_admin') {
            return true;
        }

        if ($permission === \App\Services\MarkDuties::ABILITY) {
            // Typing marks for classes one does not teach: given on the Staff Duties screen, not by a role.
            return app(\App\Services\MarkDuties::class)->holds($this);
        }

        return in_array($permission, $this->permissionNames(), true);
    }

    /**
     * Every permission name granted by this user's roles, loaded once per
     * request. Authorization is checked on nearly every nav item and action, so
     * a query per check would add hundreds of round-trips to a single page.
     *
     * @return array<int, string>
     */
    public function permissionNames(): array
    {
        // A staff member created on the HR screen carries the role name but
        // was never attached to the role record, so had no permissions at
        // all. The role named on the account counts as one of its roles.
        return $this->permissionNames ??= $this->roles()
            ->with('permissions:id,name')
            ->get()
            ->pipe(fn ($roles) => $this->role && ! $roles->contains('name', $this->role)
                ? $roles->merge(Role::where('name', $this->role)->whereNotIn('id', $roles->pluck('id'))->with('permissions:id,name')->get())
                : $roles)
            ->pluck('permissions')
            ->flatten()
            ->pluck('name')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * What the roles the school made itself allow (and the librarian's), as
     * against the ones the route groups name. See App\Support\ScreenAccess.
     *
     * @return array<int, string>
     */
    public function ownRolePermissions(): array
    {
        return $this->ownRolePermissions ??= Role::whereIn('name', array_diff($this->roleNames(), \App\Support\ScreenAccess::NAMED))
            ->with('permissions:id,name')->get()
            ->pluck('permissions')->flatten()->pluck('name')->unique()->values()->all();
    }

    /** The roles held, as the Roles screen names them. */
    public function roleLabels(): string
    {
        // "staff" is also written on the account of whoever holds only roles
        // the school made itself: name those instead.
        $names = array_diff($this->roleNames(), ['staff']);
        $shown = Role::whereIn('name', $names)->pluck('display_name', 'name');

        return $names === [] ? __('Support staff')
            : collect($names)->map(fn (string $name) => __($shown[$name] ?? ucfirst(str_replace('_', ' ', $name))))->implode(', ');
    }

    /** Drop the memoized permission set (after a role change). */
    public function forgetPermissions(): void
    {
        $this->permissionNames = null;
        $this->ownRolePermissions = null;
        $this->roleNames = null;
    }

    /**
     * Check if user has any of the given role names.
     */
    public function hasAnyRole(array $roleNames): bool
    {
        return $this->roles()->whereIn('name', $roleNames)->exists();
    }
}
