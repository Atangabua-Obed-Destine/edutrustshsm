<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Concerns\GuardsPrivilege;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class RoleController extends Controller implements HasMiddleware
{
    use AuthorizesModule;
    use GuardsPrivilege;

    protected static string $access = 'role-and-permission';

    public function index()
    {
        $roles = Role::withCount(['permissions', 'users'])->orderBy('is_system', 'desc')->orderBy('name')->get();
        return view('admin.roles.index', compact('roles'));
    }

    public function create()
    {
        $permissionGroups = Permission::allGrouped();
        $totalPermissions = collect($permissionGroups)->flatten(1)->count();

        return view('admin.roles.create', compact('permissionGroups', 'totalPermissions'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'display_name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['array'],
            'permissions.*' => ['integer', 'exists:permissions,id'],
        ]);

        $name = strtolower(str_replace(' ', '_', trim($validated['display_name'])));

        if ($why = $this->permissionsRefusal($validated['permissions'] ?? [])) {
            return back()->withInput()->with('error', $why);
        }

        // Ensure uniqueness
        if (Role::where('name', $name)->exists()) {
            return back()->withInput()->with('error', __('A role with this name already exists.'));
        }

        $role = Role::create([
            'name' => $name,
            'display_name' => $validated['display_name'],
            'description' => $validated['description'] ?? null,
            'is_system' => false,
        ]);

        $this->allow($role, $validated['permissions'] ?? []);

        return redirect()->route('admin.roles.index')->with('success', __('Role ":name" created successfully.', ['name' => $role->display_name]));
    }

    public function show(Role $role)
    {
        $role->load('permissions', 'users');
        $permissionGroups = $role->permissions->groupBy('group_name');

        return view('admin.roles.show', compact('role', 'permissionGroups'));
    }

    public function edit(Role $role)
    {
        $permissionGroups = Permission::allGrouped();
        $totalPermissions = collect($permissionGroups)->flatten(1)->count();
        $rolePermissionIds = $role->permissions()->pluck('permissions.id')->toArray();

        return view('admin.roles.edit', compact('role', 'permissionGroups', 'totalPermissions', 'rolePermissionIds'));
    }

    public function update(Request $request, Role $role)
    {
        $validated = $request->validate([
            'display_name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['array'],
            'permissions.*' => ['integer', 'exists:permissions,id'],
        ]);

        $name = strtolower(str_replace(' ', '_', trim($validated['display_name'])));

        if (Role::where('name', $name)->where('id', '!=', $role->id)->exists()) {
            return back()->withInput()->with('error', __('A role with this name already exists.'));
        }

        // Don't rename system roles
        if (!$role->is_system) {
            $role->name = $name;
        }

        // Nobody puts on a role rights they do not hold (U2).
        $added = array_diff(array_map('intval', $validated['permissions'] ?? []), $role->permissions()->pluck('permissions.id')->map(fn ($id) => (int) $id)->all());
        if ($why = $this->permissionsRefusal(array_values($added))) {
            return back()->withInput()->with('error', $why);
        }

        // Nobody widens or narrows the rights of a role they hold themselves,
        // except a super admin (paxhitestbed 09ee472).
        $user = auth()->user();
        if (! $user->isSuperAdmin() && $user->roles()->whereKey($role->id)->exists()) {
            $current = $role->permissions()->pluck('permissions.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $wanted = collect($validated['permissions'] ?? [])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            if ($current !== $wanted) {
                return back()->withInput()->with('error', __('You cannot change the permissions of a role you hold. Another administrator must do it.'));
            }
        }

        $role->display_name = $validated['display_name'];
        $role->description = $validated['description'] ?? null;
        $role->save();

        $this->allow($role, $validated['permissions'] ?? []);

        return redirect()->route('admin.roles.index')->with('success', __('Role ":name" updated successfully.', ['name' => $role->display_name]));
    }

    /**
     * What the role may do, and in the audit log what was added and taken away:
     * the widest-reaching change there is, and it left no trace (round 4, P5).
     */
    private function allow(Role $role, array $ids): void
    {
        $before = $role->permissions()->pluck('name');
        $role->permissions()->sync($ids);
        $after = $role->permissions()->pluck('name');
        $added = $after->diff($before)->sort()->values();
        $removed = $before->diff($after)->sort()->values();

        if ($added->isNotEmpty() || $removed->isNotEmpty()) {
            AuditLog::log('role_rights_changed', Role::class, $role->id, null, array_filter([
                'role' => $role->display_name, 'rights_added' => $added->implode(', '), 'rights_removed' => $removed->implode(', '),
            ]));
        }
    }

    public function destroy(Role $role)
    {
        if ($role->is_system) {
            return back()->with('error', __('System roles cannot be deleted.'));
        }

        if ($role->users()->exists()) {
            return back()->with('error', __('Cannot delete — this role is assigned to :count user(s). Reassign them first.', ['count' => $role->users()->count()]));
        }

        $name = $role->display_name;
        $role->permissions()->detach();
        $role->delete();

        return redirect()->route('admin.roles.index')->with('success', __('Role ":name" deleted.', ['name' => $name]));
    }
}
