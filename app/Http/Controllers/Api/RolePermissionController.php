<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\Settings\PermissionService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Group('System Settings', weight: 81)]
class RolePermissionController extends Controller
{
    public function __construct(private readonly PermissionService $permissions) {}

    // ── ২. Role & Permission ──────────────────────────────────────────

    public function indexRoles(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $roles = Role::where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId))
            ->withCount('users')
            ->orderBy('display_order')
            ->get();

        return response()->json(['status' => 'success', 'data' => $roles]);
    }

    public function storeRole(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'parent_role_id' => ['nullable', 'uuid'], // Inherit from Base Role
            'color' => ['sometimes', 'nullable', 'string', 'max:20'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:50'],
        ]);

        $slug = Str::slug($validated['name']);
        $base = $slug ?: 'role';

        $counter = 1;
        while (Role::where('slug', $base)->exists()) {
            $base = $slug.'-'.$counter++;
        }

        if ($validated['parent_role_id'] ?? null) {
            $parent = Role::where('id', $validated['parent_role_id'])
                ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenant->id))
                ->firstOrFail();

            // Inheritance chain cycle check
            $seen = [$parent->id];
            $cursor = $parent->parent_role_id;
            while ($cursor) {
                if (in_array($cursor, $seen, true)) {
                    return response()->json(['status' => 'error', 'message' => 'Parent role inheritance cycle detected.'], 422);
                }
                $seen[] = $cursor;
                $cursor = Role::find($cursor)?->parent_role_id;
            }
        }

        $role = Role::create([
            'tenant_id' => $tenant->id,
            'name' => $validated['name'],
            'slug' => $base,
            'description' => $validated['description'] ?? null,
            'parent_role_id' => $validated['parent_role_id'] ?? null,
            'is_system' => false,
            'color' => $validated['color'] ?? null,
            'icon' => $validated['icon'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        // Parent এর Permission থেকে শুরু (inherit copy — পরে customize করা যাবে)
        if ($validated['parent_role_id'] ?? null) {
            $parentPerms = RolePermission::where('role_id', $validated['parent_role_id'])->get();

            foreach ($parentPerms as $perm) {
                RolePermission::create([
                    'role_id' => $role->id,
                    'permission_id' => $perm->permission_id,
                    'granted' => $perm->granted,
                    'created_by' => $request->user()->id,
                ]);
            }
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'Role', entityId: $role->id,
            newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $role->loadCount('users')], 201);
    }

    public function showRole(Request $request, Role $role): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        if ($role->tenant_id !== null && $role->tenant_id !== $tenantId) {
            abort(404);
        }

        // Inheritance Chain দেখা যাবে
        $chain = [];
        $cursor = $role;
        $seen = [];

        while ($cursor && ! in_array($cursor->id, $seen, true)) {
            $seen[] = $cursor->id;
            $chain[] = [
                'id' => $cursor->id,
                'name' => $cursor->name,
                'slug' => $cursor->slug,
                'is_system' => $cursor->is_system,
                'is_current' => $cursor->id === $role->id,
            ];
            $cursor = $cursor->parent_role_id ? Role::find($cursor->parent_role_id) : null;
        }

        $role->loadCount('users');

        return response()->json([
            'status' => 'success',
            'data' => [
                'role' => $role,
                'inheritance_chain' => $chain,
                'permission_count' => RolePermission::where('role_id', $role->id)->where('granted', true)->count(),
            ],
        ]);
    }

    public function updateRole(Request $request, Role $role): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($role->tenant_id !== null && $role->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'parent_role_id' => ['sometimes', 'nullable', 'uuid'],
            'color' => ['sometimes', 'nullable', 'string', 'max:20'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:50'],
            'status' => ['sometimes', 'string', 'in:active,inactive'],
        ]);

        // slug কখনো পরিবর্তন হয় না
        unset($validated['slug']);

        $old = $role->only(array_keys($validated));
        $role->update(array_merge($validated, ['updated_by' => $request->user()->id]));

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'Role', entityId: $role->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $role->fresh()]);
    }

    /**
     * Built-in System Role Delete করা যাবে না।
     */
    public function deleteRole(Request $request, Role $role): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($role->tenant_id !== $tenant->id || $role->is_system) {
            return response()->json([
                'status' => 'error',
                'message' => $role->is_system
                    ? 'Built-in system roles cannot be deleted.'
                    : 'Role not found.',
            ], $role->is_system ? 422 : 404);
        }

        $usersCount = $role->users()->count();

        if ($usersCount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "This role is assigned to {$usersCount} user(s). Reassign them first.",
            ], 422);
        }

        // Child roles re-parent check
        $childRoles = Role::where('parent_role_id', $role->id)->count();

        if ($childRoles > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "This role is a parent of {$childRoles} role(s). Change their parent role first.",
            ], 422);
        }

        $old = $role->only(['name', 'slug', 'description', 'parent_role_id']);
        RolePermission::where('role_id', $role->id)->delete();
        $role->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'settings', entityType: 'Role', entityId: $role->id,
            oldValues: $old, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Role deleted.']);
    }

    // ── Permission Matrix ─────────────────────────────────────────────

    public function indexPermissions(Request $request): JsonResponse
    {
        $permissions = Permission::where('status', 'active')
            ->orderBy('group_name')
            ->orderBy('key')
            ->get();

        return response()->json(['status' => 'success', 'data' => $permissions]);
    }

    /**
     * Matrix View — Module/Action অনুযায়ী সব permission এর granted/inherited state।
     */
    public function roleMatrix(Request $request, Role $role): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        if ($role->tenant_id !== null && $role->tenant_id !== $tenantId) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'role' => $role->only(['id', 'name', 'slug', 'parent_role_id']),
                'matrix' => $this->permissions->roleMatrix($role),
            ],
        ]);
    }

    /**
     * Matrix Save ও Publish (lockdown activate হয় এখান থেকেই)।
     */
    public function saveRoleMatrix(Request $request, Role $role): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($role->tenant_id !== null && $role->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*.permission_id' => ['required', 'uuid'],
            'permissions.*.granted' => ['required', 'boolean'],
        ]);

        $before = RolePermission::where('role_id', $role->id)->count();

        $this->permissions->syncRolePermissions($role, $validated['permissions'], $request->user()->id);

        $after = RolePermission::where('role_id', $role->id)->count();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'RolePermissionMatrix', entityId: $role->id,
            oldValues: ['assigned_rows' => $before],
            newValues: ['assigned_rows' => $after, 'changes' => count($validated['permissions'])],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Permission matrix saved and published.',
            'data' => $this->permissions->roleMatrix($role),
        ]);
    }

    /**
     * Compare Roles (Side by Side)।
     */
    public function compareRoles(Request $request, Role $roleA, Role $roleB): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        foreach ([$roleA, $roleB] as $role) {
            if ($role->tenant_id !== null && $role->tenant_id !== $tenantId) {
                abort(404);
            }
        }

        $matrixA = $this->permissions->roleMatrix($roleA)->keyBy('key');
        $matrixB = $this->permissions->roleMatrix($roleB)->keyBy('key');

        $allKeys = $matrixA->keys()->merge($matrixB->keys())->unique()->values();

        $comparison = $allKeys->map(function ($key) use ($matrixA, $matrixB) {
            $a = $matrixA->get($key);
            $b = $matrixB->get($key);

            return [
                'key' => $key,
                'module' => $a['module'] ?? $b['module'] ?? null,
                'label' => $a['label'] ?? $b['label'] ?? null,
                'role_a' => $a['granted'] ?? ($a['inherited'] ?? null),
                'role_b' => $b['granted'] ?? ($b['inherited'] ?? null),
                'conflict' => (($a['granted'] ?? $a['inherited'] ?? null) !== ($b['granted'] ?? $b['inherited'] ?? null)),
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'role_a' => $roleA->only(['id', 'name', 'slug']),
                'role_b' => $roleB->only(['id', 'name', 'slug']),
                'comparison' => $comparison,
            ],
        ]);
    }

    // ── Role Assign ───────────────────────────────────────────────────

    /**
     * Bulk Role Assignment (scope, expiry, reason সহ)।
     */
    public function assignRole(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'role_id' => ['required', 'uuid'],
            'user_ids' => ['required', 'array', 'min:1', 'max:500'],
            'user_ids.*' => ['uuid'],
            'scope_type' => ['nullable', 'string', 'max:50'], // school_wide|class|section|department
            'scope_id' => ['nullable', 'uuid'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $role = Role::where('id', $validated['role_id'])
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenant->id))
            ->firstOrFail();

        $validUsers = User::where('tenant_id', $tenant->id)
            ->whereIn('id', $validated['user_ids'])
            ->pluck('id');

        $assigned = $this->permissions->assignRole(
            $validated['role_id'],
            $validUsers->all(),
            $validated['scope_type'] ?? null,
            $validated['scope_id'] ?? null,
            $validated['expires_at'] ?? null,
            $request->user()->id
        );

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'UserRoleAssignment', entityId: $role->id,
            newValues: [
                'role' => $role->name,
                'requested' => count($validated['user_ids']),
                'newly_assigned' => $assigned,
                'scope_type' => $validated['scope_type'] ?? null,
                'scope_id' => $validated['scope_id'] ?? null,
                'expires_at' => $validated['expires_at'] ?? null,
                'reason' => $validated['reason'] ?? null,
            ],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => $assigned.' new assignment(s) created.',
            'data' => ['newly_assigned' => $assigned, 'skipped_existing' => count($validated['user_ids']) - $assigned],
        ]);
    }

    public function removeUserRole(Request $request, Role $role, User $user): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($user->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $pivot = DB::table('user_roles')
            ->where('user_id', $user->id)
            ->where('role_id', $role->id)
            ->where('status', 'active')
            ->get();

        if ($pivot->isEmpty()) {
            return response()->json(['status' => 'error', 'message' => 'User does not have this role.'], 404);
        }

        // Role Change History — পুরোনো Role, কে পরিবর্তন করেছে, কারণ
        $history = $pivot->map(fn ($row) => [
            'old_scope_type' => $row->scope_type,
            'old_scope_id' => $row->scope_id,
            'assigned_at' => $row->assigned_at,
        ])->values()->toArray();

        // user_roles.status = record_status enum — 'inactive' valid, 'revoked' নয়
        // inactive হলে relation (wherePivot status='active') থেকে বাদ পড়ে — same behavior
        DB::table('user_roles')
            ->where('user_id', $user->id)
            ->where('role_id', $role->id)
            ->where('status', 'active')
            ->update(['status' => 'inactive', 'updated_at' => now()]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'UserRoleAssignment', entityId: $role->id,
            oldValues: array_merge(['user_id' => $user->id, 'role' => $role->name], ['assignments' => $history]),
            newValues: ['status' => 'inactive', 'reason' => $validated['reason'] ?? null],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Role removed from user.']);
    }

    public function roleUsers(Request $request, Role $role): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        if ($role->tenant_id !== null && $role->tenant_id !== $tenantId) {
            abort(404);
        }

        $users = $role->users()
            ->where('users.tenant_id', $tenantId)
            ->withPivot(['scope_type', 'scope_id', 'assigned_at', 'expires_at', 'status'])
            ->paginate($request->integer('per_page', 25));

        return response()->json(['status' => 'success', 'data' => $users]);
    }

    // ── User Permission Overrides ─────────────────────────────────────

    /**
     * Effective permissions — role + inheritance + direct overrides (denied বাদে)।
     */
    public function userEffectivePermissions(Request $request, User $user): JsonResponse
    {
        if ($user->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'user_id' => $user->id,
                'roles' => $user->roles->pluck('slug'),
                'effective_permissions' => $this->permissions->effectivePermissions($user),
            ],
        ]);
    }

    public function myPermissions(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'status' => 'success',
            'data' => [
                'roles' => $user->roles->pluck('slug'),
                'effective_permissions' => $this->permissions->effectivePermissions($user),
            ],
        ]);
    }

    /**
     * Direct user override — grant/deny (role এর উপরে priority)।
     */
    public function storeUserPermission(Request $request, User $user): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($user->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'permission_id' => ['required', 'uuid'],
            'granted' => ['required', 'boolean'],
            'scope_type' => ['nullable', 'string', 'max:50'],
            'scope_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string', 'max:500'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $permission = Permission::where('id', $validated['permission_id'])
            ->where('status', 'active')->firstOrFail();

        $existing = UserPermission::where('user_id', $user->id)
            ->where('permission_id', $permission->id)->first();

        $old = $existing?->only(['granted', 'scope_type', 'expires_at']);

        $data = array_merge($validated, ['created_by' => $request->user()->id]);

        if ($existing) {
            $existing->update($data);
            $row = $existing->fresh();
        } else {
            $row = UserPermission::create($data);
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: $old ? 'update' : 'create', module: 'settings', entityType: 'UserPermission', entityId: $row->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $row]);
    }

    public function removeUserPermission(Request $request, User $user, Permission $permission): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($user->tenant_id !== $tenant->id) {
            abort(404);
        }

        $row = UserPermission::where('user_id', $user->id)
            ->where('permission_id', $permission->id)->first();

        if (! $row) {
            return response()->json(['status' => 'error', 'message' => 'No override exists for this permission.'], 404);
        }

        $old = $row->only(['granted', 'scope_type', 'expires_at']);
        $row->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'settings', entityType: 'UserPermission', entityId: $row->id,
            oldValues: $old, newValues: ['permission' => $permission->key, 'user_id' => $user->id],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Permission override removed.']);
    }
}
