<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Nobody hands out more than they hold (paxhitestbed round 4, U2).
 *
 * Only a super admin may touch a super admin's account or give the Super
 * Admin role, and nobody gives a role, or adds to one, rights they do not
 * hold themselves. Otherwise an admin could reset the owner's password, or
 * make anyone a super admin, which the role screens are meant to prevent.
 * A super admin is never refused.
 */
trait GuardsPrivilege
{
    /** Why the signed-in person may not change this account, or null. */
    protected function accountRefusal(User $target): ?string
    {
        $actor = auth()->user();
        if ($actor->isSuperAdmin() || ! $target->isSuperAdmin()) {
            return null;
        }

        return __('Only a super admin can change a super admin\'s account.');
    }

    /**
     * Why the signed-in person may not give these roles, or null.
     *
     * @param  iterable<Role>  $roles  the roles being given (not those already held)
     */
    protected function rolesRefusal(iterable $roles): ?string
    {
        $actor = auth()->user();
        if ($actor->isSuperAdmin()) {
            return null;
        }
        $roles = collect($roles);
        if ($roles->contains('name', 'super_admin')) {
            return __('Only a super admin can give the Super Admin role.');
        }

        return $this->beyondActor(
            Permission::whereHas('roles', fn ($q) => $q->whereIn('roles.id', $roles->pluck('id')))->pluck('name')
        );
    }

    /**
     * Why the signed-in person may not put these permissions on a role, or null.
     *
     * @param  array<int|string>  $permissionIds  the permissions being added
     */
    protected function permissionsRefusal(array $permissionIds): ?string
    {
        if (auth()->user()->isSuperAdmin() || $permissionIds === []) {
            return null;
        }

        return $this->beyondActor(Permission::whereIn('id', $permissionIds)->pluck('name'));
    }

    private function beyondActor(Collection $permissions): ?string
    {
        $missing = $permissions->unique()->diff(auth()->user()->permissionNames())->values();
        if ($missing->isEmpty()) {
            return null;
        }

        return __('You cannot give rights you do not hold yourself: :list.', [
            'list' => $missing->take(5)->implode(', ').($missing->count() > 5 ? ' …' : ''),
        ]);
    }
}
