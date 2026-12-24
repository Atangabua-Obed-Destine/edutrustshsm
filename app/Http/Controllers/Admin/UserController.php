<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Concerns\GuardsPrivilege;
use App\Models\Role;
use App\Models\User;
use App\Support\Passwords;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller implements HasMiddleware
{
    use AuthorizesModule;
    use GuardsPrivilege;

    protected static string $access = 'staff';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('staff.edit', ['toggleActive']),
        ];
    }

    public function index(Request $request)
    {
        $query = User::query();

        if ($search = $request->input('search')) {
            \App\Support\Search::apply($query, $search, ['first_name', 'last_name', 'email', 'staff_id', 'phone']);
        }

        if ($role = $request->input('role')) {
            $query->where('role', $role);
        }

        if ($request->input('status') === 'active') {
            $query->where('is_active', true);
        } elseif ($request->input('status') === 'inactive') {
            $query->where('is_active', false);
        }

        $list = $this->userList($request)->filters([
            __('Search') => $search ?: null,
            __('Role') => $role ? $this->roleLabel($role) : null,
            __('Status') => match ($request->input('status')) {
                'active' => __('Active'),
                'inactive' => __('Inactive'),
                default => null,
            },
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $users = $list->paginate($query);

        $roleCounts = User::selectRaw('role, count(*) as count')->groupBy('role')->pluck('count', 'role');

        return view('admin.users.index', compact('users', 'roleCounts', 'list'));
    }

    /** The staff accounts list's columns: what sorts, and what an export writes. */
    private function userList(Request $request): \App\Support\Listing
    {
        return new \App\Support\Listing($request, 'users', __('Staff Management'), [
            'name' => ['label' => __('Staff Member'), 'sort' => ['users.last_name', 'users.first_name'],
                'value' => fn ($u) => $u->full_name],
            'phone' => ['label' => __('Phone'), 'value' => fn ($u) => $u->phone],
            'email' => ['label' => __('Email'), 'sort' => 'users.email', 'value' => fn ($u) => $u->email],
            'role' => ['label' => __('Role'), 'sort' => 'users.role', 'value' => fn ($u) => $this->roleLabel((string) $u->role)],
            'status' => ['label' => __('Status'), 'sort' => 'users.is_active', 'value' => fn ($u) => $u->is_active ? __('Active') : __('Inactive')],
            'last_login' => ['label' => __('Last Login'), 'sort' => 'users.last_login_at',
                'value' => fn ($u) => $u->last_login_at ? $u->last_login_at->format('d/m/Y H:i') : __('Never')],
        ], default: 'name');
    }

    private function roleLabel(string $role): string
    {
        return [
            'super_admin' => __('Super Admin'), 'admin' => __('Admin'), 'accountant' => __('Accountant'),
            'teacher' => __('Teacher'), 'staff' => __('Staff'),
        ][$role] ?? say_code($role);
    }

    public function create()
    {
        $roles = Role::orderBy('is_system', 'desc')->orderBy('display_name')->get();
        return view('admin.users.create', compact('roles'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'other_names' => 'nullable|string|max:100',
            'email' => 'required|email|max:255|unique:users,email',
            'phone' => 'nullable|string|max:20',
            'gender' => 'nullable|in:male,female',
            'roles' => 'required|array|min:1',
            'roles.*' => 'integer|exists:roles,id',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $selectedRoles = Role::whereIn('id', $validated['roles'])->get();
        if ($why = $this->rolesRefusal($selectedRoles)) {
            return back()->withInput()->with('error', $why);
        }

        // Derive the primary role enum from the selected roles (used by CheckRole middleware).
        $primaryRole = $this->derivePrimaryRole($selectedRoles);

        $user = new User([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'other_names' => $validated['other_names'] ?? null,
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'gender' => $validated['gender'] ?? null,
            'role' => $primaryRole,
            'password' => Hash::make($validated['password']),
            'is_active' => true,
        ]);
        // Given by the office: they choose their own at the first sign-in.
        $user->must_change_password = true;
        $user->save();

        $user->giveRoles($validated['roles']);
        $user->joinWorkingBranch();

        return redirect()->route('admin.users.index')->with('success', __('Staff member created successfully.'));
    }

    public function edit(User $user)
    {
        $roles = Role::orderBy('is_system', 'desc')->orderBy('display_name')->get();
        $userRoleIds = $user->roles()->pluck('roles.id')->toArray();
        return view('admin.users.edit', compact('user', 'roles', 'userRoleIds'));
    }

    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'other_names' => 'nullable|string|max:100',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => 'nullable|string|max:20',
            'gender' => 'nullable|in:male,female',
            'roles' => 'required|array|min:1',
            'roles.*' => 'integer|exists:roles,id',
            'password' => 'nullable|string|min:8|confirmed',
        ]);

        $selectedRoles = Role::whereIn('id', $validated['roles'])->get();

        // Only a super admin touches a super admin, and nobody gives roles
        // carrying rights they do not hold (paxhitestbed round 4, U2).
        if ($why = $this->accountRefusal($user)) {
            return back()->withInput()->with('error', $why);
        }
        $held = $user->roles()->pluck('roles.id')->all();
        if ($why = $this->rolesRefusal($selectedRoles->reject(fn ($r) => in_array($r->id, $held)))) {
            return back()->withInput()->with('error', $why);
        }

        // Nobody changes their own roles; another administrator must, except
        // a super admin, or a school with one administrator locks itself out
        // (paxhitestbed 09ee472).
        if ($user->id === auth()->id() && ! auth()->user()->isSuperAdmin()) {
            $current = $user->roles()->pluck('roles.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $wanted = collect($validated['roles'])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            if ($current !== $wanted) {
                return back()->withInput()->with('error', __('You cannot change your own roles. Another administrator must do it.'));
            }
        }

        // Protect super_admin: cannot strip the super_admin role from a super_admin user.
        if ($user->role === 'super_admin' && !$selectedRoles->contains('name', 'super_admin')) {
            return back()->withInput()->with('error', __('You cannot remove the Super Admin role from a Super Admin user.'));
        }

        $primaryRole = $user->role === 'super_admin'
            ? 'super_admin'
            : $this->derivePrimaryRole($selectedRoles);

        $updateData = [
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'other_names' => $validated['other_names'] ?? null,
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'gender' => $validated['gender'] ?? null,
            'role' => $primaryRole,
        ];

        $user->update($updateData);
        if (! empty($validated['password'])) {
            Passwords::fromOffice($user, $validated['password']);
        }
        $user->giveRoles($validated['roles']);

        return redirect()->route('admin.users.index')->with('success', __('Staff member updated successfully.'));
    }

    /**
     * Map the highest-privilege role from selected roles to the legacy `role` enum
     * (used by the CheckRole middleware and isAdmin/isTeacher helpers).
     */
    private function derivePrimaryRole($selectedRoles): string
    {
        return User::primaryRoleFor($selectedRoles->pluck('name')->all());
    }

    public function toggleActive(User $user)
    {
        // Prevent deactivating self
        if ($user->id === auth()->id()) {
            return back()->with('error', __('You cannot deactivate your own account.'));
        }
        if ($why = $this->accountRefusal($user)) {
            return back()->with('error', $why);
        }

        $user->update(['is_active' => !$user->is_active]);

        return back()->with('success', $user->is_active ? __(':name can sign in again.', ['name' => $user->full_name]) : __(':name can no longer sign in.', ['name' => $user->full_name]));
    }
}
