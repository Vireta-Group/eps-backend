<?php

namespace App\Services\Accounting;

use App\Models\AccountingAuditorAccess;
use App\Models\AccountingAuditorActivityLog;
use App\Models\AccountingAuditNote;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Module 12 (Accounting & Finance) - Phase 4:
 * External auditor read-only access accounts, access period,
 * activity log, auto expiry and audit notes.
 */
class AccountingAuditorService
{
    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /**
     * Create the tenant level "auditor" role if missing.
     */
    public function ensureAuditorRole(string $tenantId, ?string $actorId = null): Role
    {
        $role = Role::where('tenant_id', $tenantId)->where('slug', 'auditor')->first();
        if ($role) {
            return $role;
        }

        return Role::create([
            'tenant_id' => $tenantId,
            'name' => 'Auditor',
            'slug' => 'auditor',
            'description' => 'External auditor read-only access (Accounting & Finance)',
            'is_system' => false,
            'display_order' => 80,
            'color' => '#64748b',
            'icon' => 'shield-check',
            'status' => 'active',
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);
    }

    private function nextAccessCode(string $tenantId, int $year): string
    {
        $prefix = 'AUD-'.$year.'-';
        $existing = AccountingAuditorAccess::where('tenant_id', $tenantId)
            ->where('access_code', 'like', $prefix.'%')
            ->pluck('access_code')
            ->all();

        $max = 0;
        foreach ($existing as $code) {
            $seq = (int) substr((string) $code, strlen($prefix));
            if ($seq > $max) {
                $max = $seq;
            }
        }

        do {
            $max++;
            $code = $prefix.str_pad((string) $max, 4, '0', STR_PAD_LEFT);
        } while (in_array($code, $existing, true));

        return $code;
    }

    private function generatePassword(int $length = 12): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
        $max = strlen($alphabet) - 1;
        $password = '';
        for ($i = 0; $i < $length; $i++) {
            $password .= $alphabet[random_int(0, $max)];
        }

        return $password.random_int(10, 99);
    }

    /**
     * Create an external auditor account with read-only access period.
     *
     * @return array{access: AccountingAuditorAccess, user: User, credentials: array<string, mixed>}
     */
    public function createAccess(string $tenantId, array $data, ?string $actorId = null): array
    {
        $auditorName = trim((string) ($data['auditor_name'] ?? ''));
        if ($auditorName === '') {
            $this->fail('auditor_name', 'Auditor name is required.');
        }

        $phone = trim((string) ($data['phone'] ?? ''));
        if ($phone === '') {
            $this->fail('phone', 'Phone number is required for auditor login.');
        }
        if (! preg_match('/^[0-9+\-\s]{6,20}$/', $phone)) {
            $this->fail('phone', 'Phone number must be 6 to 20 digits and may include +, - or spaces.');
        }
        if (User::withTrashed()->where('phone', $phone)->exists()) {
            $this->fail('phone', 'This phone number is already registered. Use a unique phone number for the auditor login.');
        }

        $email = isset($data['email']) ? trim((string) $data['email']) : null;
        if ($email === '') {
            $email = null;
        }
        if ($email && User::withTrashed()->where('email', $email)->exists()) {
            $this->fail('email', 'This email address is already registered.');
        }

        $accessStart = Carbon::parse($data['access_start'] ?? now()->toDateString())->startOfDay();
        $accessEnd = Carbon::parse($data['access_end'] ?? now()->addMonth()->toDateString())->startOfDay();
        if ($accessEnd->lt($accessStart)) {
            $this->fail('access_end', 'Access end date must be on or after the access start date.');
        }
        if ($accessEnd->lt(now()->startOfDay())) {
            $this->fail('access_end', 'Access end date cannot be in the past.');
        }

        $plainPassword = $this->generatePassword();
        $role = $this->ensureAuditorRole($tenantId, $actorId);
        $accessCode = $this->nextAccessCode($tenantId, (int) $accessStart->year);

        [$access, $user] = DB::transaction(function () use (
            $tenantId, $auditorName, $email, $phone, $accessStart, $accessEnd,
            $data, $plainPassword, $role, $accessCode, $actorId
        ) {
            $user = User::create([
                'tenant_id' => $tenantId,
                'user_type' => 'custom',
                'name_en' => $auditorName,
                'name_bn' => $auditorName,
                'email' => $email,
                'phone' => $phone,
                'password_hash' => $plainPassword,
                'force_password_change' => true,
                'user_status' => 'active',
                'status' => 'active',
                'is_demo' => (bool) ($data['is_demo'] ?? false),
                'metadata' => [
                    'accounting_auditor' => true,
                    'organization' => $data['organization'] ?? null,
                ],
            ]);

            $access = AccountingAuditorAccess::create([
                'tenant_id' => $tenantId,
                'access_code' => $accessCode,
                'auditor_name' => $auditorName,
                'organization' => isset($data['organization']) ? trim((string) $data['organization']) ?: null : null,
                'email' => $email,
                'phone' => $phone,
                'user_id' => $user->id,
                'access_start' => $accessStart->toDateString(),
                'access_end' => $accessEnd->toDateString(),
                'status' => AccountingAuditorAccess::STATUS_ACTIVE,
                'read_only' => true,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) ?: null : null,
                'is_demo' => (bool) ($data['is_demo'] ?? false),
                'created_by' => $actorId,
            ]);

            DB::table('user_roles')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'role_id' => $role->id,
                'scope_type' => null,
                'scope_id' => null,
                'expires_at' => $accessEnd->copy()->endOfDay(),
                'assigned_at' => now(),
                'assigned_by' => $actorId,
                'status' => 'active',
                'is_demo' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [$access, $user];
        });

        return [
            'access' => $access->fresh(['user:id,name_en,phone,email,user_status,status,force_password_change']),
            'user' => $user,
            'credentials' => [
                'login_identifier' => 'phone',
                'phone' => $phone,
                'password' => $plainPassword,
                'access_code' => $accessCode,
                'access_start' => $accessStart->toDateString(),
                'access_end' => $accessEnd->toDateString(),
                'note' => 'Password is shown only once. Share it securely with the auditor.',
            ],
        ];
    }

    public function listAccesses(string $tenantId, array $filters = [])
    {
        $query = AccountingAuditorAccess::where('tenant_id', $tenantId)
            ->with(['user:id,name_en,phone,email,user_status,status,last_login_at', 'creator:id,name_en,name_bn']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('auditor_name', 'like', '%'.$search.'%')
                    ->orWhere('organization', 'like', '%'.$search.'%')
                    ->orWhere('access_code', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')->paginate($filters['per_page'] ?? 25);
    }

    private function deactivateAuditorUser(AccountingAuditorAccess $access): void
    {
        $user = $access->user;
        if (! $user) {
            return;
        }

        $tenantId = (string) $access->tenant_id;
        $role = Role::where('tenant_id', $tenantId)->where('slug', 'auditor')->first();

        $user->update([
            'status' => 'inactive',
            'user_status' => 'inactive',
        ]);
        $user->tokens()->delete();

        if ($role) {
            DB::table('user_roles')
                ->where('user_id', $user->id)
                ->where('role_id', $role->id)
                ->update(['status' => 'inactive', 'updated_at' => now()]);
        }
    }

    public function revokeAccess(AccountingAuditorAccess $access, ?string $actorId, ?string $reason = null): AccountingAuditorAccess
    {
        if ($access->status === AccountingAuditorAccess::STATUS_REVOKED) {
            $this->fail('status', 'This auditor access is already revoked.');
        }
        if ($access->status === AccountingAuditorAccess::STATUS_EXPIRED) {
            $this->fail('status', 'This auditor access is already expired.');
        }

        DB::transaction(function () use ($access, $actorId, $reason) {
            $access->update([
                'status' => AccountingAuditorAccess::STATUS_REVOKED,
                'revoked_at' => now(),
                'revoked_by' => $actorId,
                'revoke_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ]);
            $this->deactivateAuditorUser($access);
        });

        return $access->fresh(['user:id,name_en,phone,email,user_status,status', 'revokedBy:id,name_en,name_bn']);
    }

    private function expireAccess(AccountingAuditorAccess $access): void
    {
        DB::transaction(function () use ($access) {
            $access->update([
                'status' => AccountingAuditorAccess::STATUS_EXPIRED,
                'revoked_at' => $access->revoked_at ?? now(),
            ]);
            $this->deactivateAuditorUser($access);
        });

        AccountingAuditorActivityLog::create([
            'tenant_id' => $access->tenant_id,
            'auditor_access_id' => $access->id,
            'user_id' => null,
            'action' => 'access_expired',
            'method' => null,
            'path' => null,
            'entity_type' => 'AccountingAuditorAccess',
            'entity_id' => $access->id,
            'ip_address' => null,
            'user_agent' => null,
            'metadata' => [
                'access_end' => $access->access_end?->toDateString(),
                'auto_revoked' => true,
            ],
        ]);
    }

    /**
     * Mark all active auditor accesses whose end date has passed as expired and revoke access.
     */
    public function expireDueAccesses(?string $tenantId = null): int
    {
        $query = AccountingAuditorAccess::where('status', AccountingAuditorAccess::STATUS_ACTIVE)
            ->whereDate('access_end', '<', now()->toDateString());

        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $count = 0;
        foreach ($query->get() as $access) {
            $this->expireAccess($access);
            $count++;
        }

        return $count;
    }

    /**
     * Validate the currently authenticated auditor and return their active access record.
     */
    public function requireActiveAccess(User $user): AccountingAuditorAccess
    {
        if (! $user->tenant_id) {
            $this->fail('access', 'No auditor access is assigned to this account.');
        }

        $access = AccountingAuditorAccess::where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->first();

        if (! $access) {
            $this->fail('access', 'No auditor access is assigned to this account.');
        }
        if ($access->status !== AccountingAuditorAccess::STATUS_ACTIVE) {
            $this->fail('access', 'Auditor access is '.$access->status.'.');
        }

        $today = now()->startOfDay();
        if ($access->access_start && $today->lt(Carbon::parse($access->access_start)->startOfDay())) {
            $this->fail('access', 'Auditor access is not active yet. It starts on '.$access->access_start->toDateString().'.');
        }
        if ($access->access_end && $today->gt(Carbon::parse($access->access_end)->startOfDay())) {
            $this->expireAccess($access);
            $this->fail('access', 'Auditor access has expired.');
        }

        $hasRole = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $user->id)
            ->where('roles.tenant_id', $user->tenant_id)
            ->where('roles.slug', 'auditor')
            ->where('user_roles.status', 'active')
            ->where(function ($q) {
                $q->whereNull('user_roles.expires_at')->orWhere('user_roles.expires_at', '>', now());
            })
            ->exists();

        if (! $hasRole) {
            $this->fail('access', 'Auditor role is not active for this account.');
        }

        $access->forceFill(['last_access_at' => now()])->save();

        return $access;
    }

    public function logActivity(
        AccountingAuditorAccess $access,
        Request $request,
        string $action,
        ?string $entityType = null,
        ?string $entityId = null,
        array $metadata = []
    ): AccountingAuditorActivityLog {
        $log = AccountingAuditorActivityLog::create([
            'tenant_id' => $access->tenant_id,
            'auditor_access_id' => $access->id,
            'user_id' => $request->user()?->id,
            'action' => $action,
            'method' => $request->method(),
            'path' => '/'.ltrim($request->path(), '/'),
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent() ? Str::limit($request->userAgent(), 500, '') : null,
            'metadata' => $metadata ?: null,
        ]);

        $access->forceFill(['last_access_at' => now()])->save();

        return $log;
    }

    public function notes(AccountingAuditorAccess $access)
    {
        return $access->notes()
            ->with(['user:id,name_en,name_bn'])
            ->orderByDesc('created_at')
            ->get();
    }

    public function addNote(AccountingAuditorAccess $access, array $data, ?string $userId): AccountingAuditNote
    {
        $note = trim((string) ($data['note'] ?? ''));
        if ($note === '') {
            $this->fail('note', 'Note text is required.');
        }
        $type = (string) ($data['note_type'] ?? 'general');
        if (! in_array($type, AccountingAuditNote::TYPES, true)) {
            $this->fail('note_type', 'Note type must be one of: '.implode(', ', AccountingAuditNote::TYPES).'.');
        }

        return AccountingAuditNote::create([
            'tenant_id' => $access->tenant_id,
            'auditor_access_id' => $access->id,
            'user_id' => $userId,
            'note_type' => $type,
            'title' => isset($data['title']) ? trim((string) $data['title']) ?: null : null,
            'note' => $note,
            'entity_type' => $data['entity_type'] ?? null,
            'entity_id' => $data['entity_id'] ?? null,
        ])->fresh(['user:id,name_en,name_bn']);
    }
}
