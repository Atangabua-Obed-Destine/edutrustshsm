<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Concerns\GuardsPrivilege;
use App\Models\Department;
use App\Models\Designation;
use App\Models\SchoolSetting;
use App\Models\StaffBankAccount;
use App\Models\User;
use App\Models\WorkShiftType;
use App\Support\Passwords;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class StaffController extends Controller implements HasMiddleware
{
    use AuthorizesModule;
    use GuardsPrivilege;

    protected static string $access = 'staff';

    public function index(Request $request)
    {
        $query = User::staff()->with(['department', 'designation', 'workShift'])
            ->when($request->department_id, fn ($q, $v) => $q->where('department_id', $v))
            ->when($request->designation_id, fn ($q, $v) => $q->where('designation_id', $v))
            ->when($request->role, fn ($q, $v) => $q->where('role', $v))
            ->when($request->contract_type, fn ($q, $v) => $q->where('contract_type', $v))
            ->when($request->work_shift_id, fn ($q, $v) => $q->where('work_shift_id', $v));

        $departments = Department::orderBy('name')->get();
        $designations = Designation::orderBy('title')->get();
        $workShifts = WorkShiftType::orderBy('title')->get();

        $list = $this->staffList($request)->filters([
            __('Department') => $request->department_id ? $departments->firstWhere('id', (int) $request->department_id)?->name : null,
            __('Designation') => $request->designation_id ? $designations->firstWhere('id', (int) $request->designation_id)?->title : null,
            __('Role') => $request->role ? __(ucfirst((string) $request->role)) : null,
            __('Contract Type') => $request->contract_type,
            __('Work Shift') => $request->work_shift_id ? $workShifts->firstWhere('id', (int) $request->work_shift_id)?->title : null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $staff = $list->paginate($query);

        return view('admin.hr.staff.index', [
            'staff' => $staff,
            'departments' => $departments,
            'designations' => $designations,
            'workShifts' => $workShifts,
            'list' => $list,
        ]);
    }

    /** The staff list's columns: what sorts, and what an export writes. */
    private function staffList(Request $request): \App\Support\Listing
    {
        $department = fn () => DB::table('departments')->select('name')->whereColumn('departments.id', 'users.department_id')->limit(1);
        $designation = fn () => DB::table('designations')->select('title')->whereColumn('designations.id', 'users.designation_id')->limit(1);

        return new \App\Support\Listing($request, 'staff', __('Staff List'), [
            'staff_id' => ['label' => __('Staff ID'), 'sort' => 'users.staff_id', 'value' => fn ($s) => $s->staff_id],
            'name' => ['label' => __('Name'), 'sort' => ['users.last_name', 'users.first_name'], 'value' => fn ($s) => $s->full_name],
            'department' => ['label' => __('Department'), 'sort' => fn ($q, $dir) => $q->orderBy($department(), $dir),
                'value' => fn ($s) => $s->department?->name],
            'designation' => ['label' => __('Designation'), 'sort' => fn ($q, $dir) => $q->orderBy($designation(), $dir),
                'value' => fn ($s) => $s->designation?->title],
            'salary_type' => ['label' => __('Salary Type'), 'sort' => 'users.salary_type',
                'value' => fn ($s) => $s->salary_type == 2 ? __('Hourly') : __('Fixed')],
            'basic_salary' => ['label' => __('Basic Salary'), 'sort' => 'users.basic_salary', 'money' => true, 'value' => fn ($s) => $s->basic_salary],
            'status' => ['label' => __('Status'), 'sort' => 'users.is_active', 'value' => fn ($s) => $s->is_active ? __('Active') : __('Inactive')],
        ], default: 'staff_id');
    }

    public function create()
    {
        return view('admin.hr.staff.create', $this->formData());
    }

    public function store(Request $request)
    {
        $data = $this->validateStaff($request);
        if ($why = $this->rolesRefusal(\App\Models\Role::whereIn('name', $data['roles'])->get())) {
            return back()->withInput()->with('error', $why);
        }

        // The same person entered twice under another e-mail: stop until
        // someone says it is another person (round 4, H5).
        if (! $request->boolean('another_person') && ($same = $this->samePerson($data))) {
            return back()->withInput($request->except(['password', 'profile_photo']))->with('staff_exists', [
                'name' => $same->full_name, 'staff_id' => $same->staff_id, 'url' => route('admin.staff.show', $same),
            ]);
        }

        // Every account left without a password used to open with the word
        // "password". Generate a temporary one instead and show it once.
        $temporary = $request->filled('password') ? null : Passwords::temporary();

        $user = DB::transaction(function () use ($data, $request, $temporary) {
            $roles = $data['roles'];
            unset($data['roles']);
            $user = new User($data + ['role' => User::primaryRoleFor($roles)]);
            $user->staff_id = ($data['staff_id'] ?? null) ?: $this->generateStaffId();
            $user->password = Hash::make($request->input('password') ?: $temporary);
            // Given by the office: they choose their own at the first sign-in.
            $user->must_change_password = true;
            if ($request->hasFile('profile_photo')) {
                $user->profile_photo = $request->file('profile_photo')->store('staff/photos', 'public');
            }
            $user->save();
            $user->joinWorkingBranch();
            $this->syncRoles($user, $roles);
            $this->syncBankAccounts($user, $request);
            return $user;
        });


        // A toast vanished in seconds and the password with it: show it on
        // the new staff member's page until the page is left (round 4, H5).
        return redirect()->route('admin.staff.show', $user)
            ->with('success', __('Staff member created.'))
            ->with('temporary_password', $temporary);
    }

    public function show(User $staff)
    {
        $staff->load(['department', 'designation', 'workShift', 'bankAccounts', 'payrolls', 'staffNotes.createdBy']);
        return view('admin.hr.staff.show', compact('staff'));
    }

    public function edit(User $staff)
    {
        return view('admin.hr.staff.edit', $this->formData() + ['staff' => $staff->load('bankAccounts')]);
    }

    public function update(Request $request, User $staff)
    {
        $data = $this->validateStaff($request, $staff->id, $staff);
        $old = $staff->toArray();

        // Only a super admin touches a super admin (their password is on this
        // form), and nobody gives roles carrying rights they lack (U2).
        if ($why = $this->accountRefusal($staff)) {
            return back()->withInput()->with('error', $why);
        }
        $held = $staff->roles()->pluck('name')->all();
        if ($why = $this->rolesRefusal(\App\Models\Role::whereIn('name', array_diff($data['roles'], $held))->get())) {
            return back()->withInput()->with('error', $why);
        }

        // Nobody changes their own roles or pay, except a super admin
        // (paxhitestbed 09ee472): HR changing their own salary is the case.
        if ($staff->id === auth()->id() && ! auth()->user()->isSuperAdmin()) {
            $ownRoles = $staff->roles()->whereIn('name', self::ROLES)->pluck('name')->sort()->values()->all();
            $wantedRoles = collect($data['roles'])->unique()->sort()->values()->all();
            $payChanged = abs((float) $data['basic_salary'] - (float) $staff->basic_salary) > 0.004
                || (int) $data['salary_type'] !== (int) ($staff->salary_type ?? 1);
            if ($ownRoles !== $wantedRoles || $payChanged) {
                return back()->withInput()->with('error', __('You cannot change your own roles or salary. Another administrator must do it.'));
            }
            // Nor where one's own pay is sent.
            if ($this->bankAccountsChange($staff, $request)) {
                return back()->withInput()->with('error', __('You cannot change your own bank account. Another administrator must do it.'));
            }
        }

        DB::transaction(function () use ($staff, $data, $request) {
            if ($request->hasFile('profile_photo')) {
                $data['profile_photo'] = $request->file('profile_photo')->store('staff/photos', 'public');
            }
            unset($data['staff_id']); // immutable after creation
            $roles = $data['roles'];
            unset($data['roles']);
            $staff->update($data);
            $this->syncRoles($staff, $roles);
            if ($request->filled('password')) {
                Passwords::fromOffice($staff, $request->password);
            }
            $this->syncBankAccounts($staff, $request);
        });


        return redirect()->route('admin.staff.index')->with('success', __('Staff member updated.'));
    }

    public function destroy(User $staff)
    {
        // Deleting a person deletes everything cascading off their row:
        // payslips, leave, attendance, documents, notes. A record with any
        // history is deactivated instead (paxhitestbed round 4, U3).
        if ($staff->id === auth()->id()) {
            return back()->with('error', __('You cannot delete your own account.'));
        }
        if ($why = $this->accountRefusal($staff)) {
            return back()->with('error', $why);
        }
        if ($staff->isSuperAdmin() && User::where('role', 'super_admin')->where('id', '!=', $staff->id)->doesntExist()) {
            return back()->with('error', __('This is the only super admin. Make someone else super admin first.'));
        }

        $db = \Illuminate\Support\Facades\DB::class;
        $history = collect([
            'payslips' => ['payrolls', 'user_id'],
            'staff loans or advances' => ['staff_loans', 'user_id'],
            'leave' => ['leaves', 'user_id'],
            'attendance' => ['staff_attendances', 'user_id'],
            'lessons in the register' => ['staff_hourly_attendances', 'user_id'],
            'an hourly rate' => ['hourly_rates', 'user_id'],
            'documents' => ['staff_documents', 'user_id'],
            'notes' => ['staff_notes', 'user_id'],
            // These cascade too: a teacher deleted in September, before any
            // mark, took their timetable with them (paxhitestbed round 4, R5).
            'timetable periods' => ['timetable_entries', 'teacher_id'],
            'subjects to teach' => ['teacher_subject_assignments', 'user_id'],
            'invigilation duties' => ['exam_schedule_invigilator', 'user_id'],
            'marks entered' => ['marks', 'entered_by'],
            'marks submissions' => ['marks_submissions', 'teacher_id'],
            'fee receipts taken' => ['payments', 'received_by'],
            'ledger entries' => ['journal_entries', 'created_by'],
        ])->filter(fn ($t) => \Illuminate\Support\Facades\Schema::hasTable($t[0])
            && $db::table($t[0])->where($t[1], $staff->id)->exists())->keys();

        if ($history->isNotEmpty()) {
            return back()->with('error', __(':name has :what on record, which deleting would destroy. Deactivate the account instead (untick Active on their staff record): they can no longer sign in, and their history stays.', [
                'name' => $staff->full_name, 'what' => $history->map(fn ($what) => __($what))->implode(', '),
            ]));
        }

        $old = $staff->toArray();
        $staff->delete();
        \App\Models\AuditLog::log('deleted', User::class, $staff->id, $old, null);

        return back()->with('success', __('Staff member deleted.'));
    }

    /** The roles this screen gives; administrators are made on User Accounts. */
    public const ROLES = ['teacher', 'accountant', 'receptionist', 'librarian', 'staff'];

    /**
     * Put the person in the roles ticked, keeping any this screen does not
     * offer (an administrator edited here stays an administrator), and write
     * the most senior one on the account.
     */
    private function syncRoles(User $user, array $ticked): void
    {
        $kept = $user->roles()->whereNotIn('name', self::ROLES)->pluck('roles.id');
        $chosen = \App\Models\Role::whereIn('name', $ticked)->pluck('id');
        $user->giveRoles($kept->merge($chosen)->unique()->all());

        $names = $user->roles()->pluck('name')->all();
        $user->forceFill(['role' => User::primaryRoleFor($names)])->save();
    }

    private function formData(): array
    {
        return [
            'roleChoices' => \App\Models\Role::whereIn('name', self::ROLES)->get()->sortBy(fn ($r) => array_search($r->name, self::ROLES))->values(),
            'departments' => Department::orderBy('name')->get(),
            'designations' => Designation::orderBy('title')->get(),
            'workShifts' => WorkShiftType::orderBy('title')->get(),
        ];
    }

    private function generateStaffId(): string
    {
        $prefix = SchoolSetting::current()?->school_code ?: 'STF';
        $next = \App\Support\NextNumber::take("staff:$prefix", fn () => \App\Support\NextNumber::highest(User::withoutGlobalScopes(), 'staff_id', $prefix));
        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /** The bank accounts the form asks for, in a comparable form. */
    private function wantedBankAccounts(Request $request): array
    {
        $wanted = [];
        foreach ($request->input('bank_accounts', []) as $i => $acc) {
            if (empty($acc['bank_name'])) {
                continue;
            }
            $wanted[] = [trim((string) $acc['bank_name']), trim((string) ($acc['account_name'] ?? '')), trim((string) ($acc['account_number'] ?? '')),
                trim((string) ($acc['bank_branch'] ?? '')), (string) $request->input('default_bank') === (string) $i];
        }

        return $wanted;
    }

    private function bankAccountsChange(User $user, Request $request): bool
    {
        $current = $user->bankAccounts()->orderBy('id')->get()
            ->map(fn ($b) => [trim((string) $b->bank_name), trim((string) $b->account_name), trim((string) $b->account_number), trim((string) $b->bank_branch), (bool) $b->is_default])
            ->all();

        return $current !== $this->wantedBankAccounts($request);
    }

    /**
     * Rewritten only when they change, so the accounts payslips point at
     * stay; every change of anyone's bank account is in the audit log.
     */
    private function syncBankAccounts(User $user, Request $request): void
    {
        if (! $this->bankAccountsChange($user, $request)) {
            return;
        }
        $before = $user->bankAccounts()->orderBy('id')->get(['bank_name', 'account_name', 'account_number', 'bank_branch', 'is_default'])->toArray();
        $accounts = $request->input('bank_accounts', []);
        $user->bankAccounts()->delete();
        foreach ($accounts as $i => $acc) {
            if (empty($acc['bank_name'])) {
                continue;
            }
            StaffBankAccount::create([
                'user_id' => $user->id,
                'bank_name' => $acc['bank_name'],
                'account_name' => $acc['account_name'] ?? null,
                'account_number' => $acc['account_number'] ?? null,
                'bank_branch' => $acc['bank_branch'] ?? null,
                'is_default' => (string) ($request->input('default_bank')) === (string) $i,
            ]);
        }
        \App\Models\AuditLog::log('bank_accounts_changed', User::class, $user->id, ['bank_accounts' => $before],
            ['bank_accounts' => $user->bankAccounts()->orderBy('id')->get(['bank_name', 'account_name', 'account_number', 'bank_branch', 'is_default'])->toArray()]);
    }

    /** Someone already on file with the same name and the same birth date or phone. */
    private function samePerson(array $data): ?User
    {
        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $v)));
        $digits = fn ($v) => substr(preg_replace('/\D+/', '', (string) $v), -9);
        return User::whereRaw('LOWER(first_name) = ?', [$norm($data['first_name'])])
            ->whereRaw('LOWER(last_name) = ?', [$norm($data['last_name'])])
            ->get()
            ->first(fn (User $u) => (! empty($data['date_of_birth']) && $u->date_of_birth && $u->date_of_birth->toDateString() === \Illuminate\Support\Carbon::parse($data['date_of_birth'])->toDateString())
                || (! empty($data['phone']) && $u->phone && $digits($u->phone) === $digits($data['phone'])));
    }

    private function validateStaff(Request $request, ?int $id = null, ?User $onFile = null): array
    {
        $request->validate(['bank_accounts' => ['nullable', 'array'], 'bank_accounts.*' => ['array'], 'bank_accounts.*.*' => ['nullable', 'string', 'max:255']]);
        $data = $request->validate([
            'staff_id' => ['nullable', 'string', 'max:50', 'unique:users,staff_id' . ($id ? ',' . $id : '')],
            'first_name' => ['required', 'string', 'max:191'],
            'last_name' => ['required', 'string', 'max:191'],
            'other_names' => ['nullable', 'string', 'max:191'],
            'father_name' => ['nullable', 'string', 'max:191'],
            'mother_name' => ['nullable', 'string', 'max:191'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email' . ($id ? ',' . $id : '')],
            'phone' => ['nullable', 'string', 'max:50', new \App\Rules\PhoneNumber($onFile?->phone)],
            'emergency_phone' => ['nullable', 'string', 'max:50', new \App\Rules\PhoneNumber($onFile?->emergency_phone)],
            'gender' => ['nullable', 'in:male,female'],
            // Someone of working age, and a year that is not a slip (round 4, H5).
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:'.today()->subYears(16)->toDateString(), 'after_or_equal:'.today()->subYears(90)->toDateString()],
            'national_id' => ['nullable', 'string', 'max:100', 'unique:users,national_id' . ($id ? ',' . $id : '')],
            'marital_status' => ['nullable', 'string', 'max:50'],
            // Several roles, as in the reference system: a teacher may also be
            // the bursar or keep the front desk.
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['in:'.implode(',', self::ROLES)],
            'department_id' => ['nullable', 'exists:departments,id'],
            'designation_id' => ['nullable', 'exists:designations,id'],
            'work_shift_id' => ['nullable', 'exists:work_shift_types,id'],
            'contract_type' => ['nullable', 'string', 'max:50'],
            'salary_type' => ['required', 'in:1,2'],
            'basic_salary' => ['required', 'numeric', 'min:0'],
            'joining_date' => ['nullable', 'date', 'after_or_equal:1950-01-01', 'before_or_equal:'.today()->addYear()->toDateString()],
            'ending_date' => ['nullable', 'date', 'after_or_equal:joining_date'],
            'tin_no' => ['nullable', 'string', 'max:100'],
            'present_address' => ['nullable', 'string'],
            'permanent_address' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
            'profile_photo' => ['nullable', 'image', 'max:2048'],
        ], [
            'roles.required' => __('Tick what this person does at the school.'),
            'date_of_birth.before_or_equal' => __('A staff member born on that date would be under 16: check the year.'),
            'date_of_birth.after_or_equal' => __('A staff member born on that date would be over 90: check the year.'),
            'joining_date.after_or_equal' => __('The joining date is before 1950: check the year.'),
            'joining_date.before_or_equal' => __('The joining date is more than a year ahead: check the year.'),
            'national_id.unique' => __('That national ID is already on file for another staff member.'),
        ]);

        // Joined before they were 16: one of the two years is wrong.
        if (! empty($data['date_of_birth']) && ! empty($data['joining_date'])
            && \Illuminate\Support\Carbon::parse($data['joining_date'])->lt(\Illuminate\Support\Carbon::parse($data['date_of_birth'])->addYears(16))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['joining_date' => __('The joining date is before the staff member turned 16: check both years.')]);
        }

        return $data;
    }
}
