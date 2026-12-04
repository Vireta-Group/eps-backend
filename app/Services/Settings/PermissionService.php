<?php

namespace App\Services\Settings;

use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Support\Collection;

class PermissionService
{
    /** Roles that always have full access (Super Admin, School Admin). */
    public const FULL_ACCESS_SLUGS = ['super_admin', 'school_admin'];

    /**
     * Effective permission keys for a user:
     * role permissions (inherited up the parent chain) + direct user overrides.
     * Rules: explicit deny > inherited allow; direct user grant/deny wins over roles.
     *
     * @return Collection<int, string> granted permission keys
     */
    public function effectivePermissions(User $user): Collection
    {
        $roleIds = $this->activeRoleIds($user);

        if ($roleIds->isEmpty()) {
            return collect();
        }

        $roleSlugs = Role::whereIn('id', $roleIds)->pluck('slug');

        // Super Admin / School Admin: সব কিছু Access
        if ($roleSlugs->intersect(self::FULL_ACCESS_SLUGS)->isNotEmpty()) {
            return Permission::pluck('key')
                ->merge($roleSlugs->map(fn ($s) => 'role.'.$s))
                ->unique()
                ->values();
        }

        // Collect permissions walking the inheritance chain per role
        $granted = collect();
        $denied = collect();

        foreach ($roleIds as $roleId) {
            $this->collectRolePermissions($roleId, $granted, $denied);
        }

        // Direct user overrides win over role assignments
        $userPerms = UserPermission::where('user_id', $user->id)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get();

        foreach ($userPerms as $userPerm) {
            $key = $userPerm->permission?->key;

            if (! $key) {
                continue;
            }

            if ($userPerm->granted) {
                $granted->push($key);
                $denied = $denied->reject(fn ($k) => $k === $key)->values();
            } else {
                $denied->push($key);
                $granted = $granted->reject(fn ($k) => $k === $key)->values();
            }
        }

        return $granted->diff($denied)->unique()->values();
    }

    /**
     * Check a permission key.
     *
     * Open-mode fallback: when NO permission rows exist anywhere for the user's
     * roles (system not yet configured), access is allowed so existing
     * functionality keeps working — lockdown activates once a matrix is saved.
     */
    public function can(User $user, string $permissionKey): bool
    {
        $roleIds = $this->activeRoleIds($user);

        if ($roleIds->isNotEmpty()) {
            $roleSlugs = Role::whereIn('id', $roleIds)->pluck('slug');

            if ($roleSlugs->intersect(self::FULL_ACCESS_SLUGS)->isNotEmpty()) {
                return true;
            }
        }

        if ($this->permissionsConfigured($roleIds)) {
            return $this->effectivePermissions($user)->contains($permissionKey);
        }

        return true; // open mode — no matrix configured yet
    }

    /**
     * Permission matrix for a role: all permissions with granted/denied state.
     */
    public function roleMatrix(Role $role): Collection
    {
        $all = Permission::where('status', 'active')->orderBy('group_name')->orderBy('key')->get();

        $assigned = RolePermission::where('role_id', $role->id)->get()->keyBy('permission_id');

        // Inherited from parent chain (defaults)
        $inherited = collect();
        $seen = collect([$role->id]);

        $parentId = $role->parent_role_id;

        while ($parentId && ! $seen->contains($parentId)) {
            $seen->push($parentId);

            foreach (RolePermission::where('role_id', $parentId)->get() as $parentPerm) {
                $inherited->put($parentPerm->permission_id, $parentPerm->granted);
            }

            $parent = Role::find($parentId);
            $parentId = $parent?->parent_role_id;
        }

        return $all->map(function ($permission) use ($assigned, $inherited, $role) {
            $own = $assigned->get($permission->id);

            return [
                'permission_id' => $permission->id,
                'key' => $permission->key,
                'module' => $permission->module,
                'action' => $permission->action,
                'scope' => $permission->scope,
                'label' => $permission->label,
                'group' => $permission->group_name,
                'granted' => $own?->granted,
                'inherited' => $own === null ? $inherited->get($permission->id) : null,
                'explicit' => $own !== null,
            ];
        })->values();
    }

    /**
     * Save the permission matrix for a role (sync).
     *
     * @param  array<int, array{permission_id: string, granted: bool}>  $permissions
     */
    public function syncRolePermissions(Role $role, array $permissions, ?string $userId = null): void
    {
        $existing = RolePermission::where('role_id', $role->id)->get()->keyBy('permission_id');

        foreach ($permissions as $entry) {
            $permissionId = $entry['permission_id'];
            $granted = (bool) $entry['granted'];

            if ($existing->has($permissionId)) {
                $existing[$permissionId]->update(['granted' => $granted]);
            } else {
                RolePermission::create([
                    'role_id' => $role->id,
                    'permission_id' => $permissionId,
                    'granted' => $granted,
                    'created_by' => $userId,
                ]);
            }
        }
    }

    /**
     * Bulk assign a role to users with scope.
     */
    public function assignRole(string $roleId, array $userIds, ?string $scopeType, ?string $scopeId, ?string $expiresAt, string $assignedBy): int
    {
        $count = 0;

        foreach ($userIds as $userId) {
            $exists = \DB::table('user_roles')
                ->where('user_id', $userId)
                ->where('role_id', $roleId)
                ->where('scope_type', $scopeType)
                ->where('scope_id', $scopeId)
                ->where('status', 'active')
                ->exists();

            if ($exists) {
                continue;
            }

            \DB::table('user_roles')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'user_id' => $userId,
                'role_id' => $roleId,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'expires_at' => $expiresAt,
                'assigned_at' => now(),
                'assigned_by' => $assignedBy,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $count++;
        }

        return $count;
    }

    protected function activeRoleIds(User $user): Collection
    {
        return collect(
            \DB::table('user_roles')
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->pluck('role_id')
        );
    }

    protected function permissionsConfigured(Collection $roleIds): bool
    {
        if ($roleIds->isEmpty()) {
            return false;
        }

        return RolePermission::whereIn('role_id', $roleIds)->exists()
            || UserPermission::where('user_id', auth()->id())->exists();
    }

    /**
     * Walk role → parent chain collecting granted/denied keys.
     */
    protected function collectRolePermissions(string $roleId, Collection &$granted, Collection &$denied, ?Collection $seen = null): void
    {
        $seen ??= collect();
        $seen->push($roleId);

        $role = Role::find($roleId);

        if (! $role) {
            return;
        }

        // Parent permissions first (base), then own role overrides
        if ($role->parent_role_id && ! $seen->contains($role->parent_role_id)) {
            $this->collectRolePermissions($role->parent_role_id, $granted, $denied, $seen);
        }

        foreach (RolePermission::where('role_id', $roleId)->get() as $rolePerm) {
            $key = $rolePerm->permission?->key;

            if (! $key) {
                continue;
            }

            // Own-role assignment overrides inherited state for the same key
            $granted = $granted->reject(fn ($k) => $k === $key)->values();
            $denied = $denied->reject(fn ($k) => $k === $key)->values();

            if ($rolePerm->granted) {
                $granted->push($key);
            } else {
                $denied->push($key);
            }
        }
    }
}
