<?php

namespace App\Services\Asset;

use App\Models\AssetCategory;
use App\Models\AssetMaintenanceAssignmentRule;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Asset\Concerns\AssetHelpers;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssetMaintenanceRuleService
{
    use AssetHelpers;

    public function meta(string $tenantId): array
    {
        $base = AssetMaintenanceAssignmentRule::where('tenant_id', $tenantId);

        return [
            'feature' => 'Asset Maintenance Auto-Assign Rules',
            'assignment_types' => $this->keyOptions(AssetMaintenanceAssignmentRule::ASSIGNMENT_TYPES),
            'stats' => [
                'total_rules' => (int) (clone $base)->count(),
                'active_rules' => (int) (clone $base)->where('is_active', true)->count(),
                'category_specific_rules' => (int) (clone $base)->whereNotNull('asset_category_id')->count(),
                'default_rules' => (int) (clone $base)->whereNull('asset_category_id')->count(),
                'internal_rules' => (int) (clone $base)->where('assignment_type', AssetMaintenanceAssignmentRule::ASSIGNMENT_INTERNAL)->count(),
                'external_rules' => (int) (clone $base)->where('assignment_type', AssetMaintenanceAssignmentRule::ASSIGNMENT_EXTERNAL)->count(),
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $query = AssetMaintenanceAssignmentRule::where('tenant_id', $tenantId)
            ->with(['category:id,name_en,code', 'assignedUser:id,name_en,username,email', 'assignedVendor:id,code,name,phone,email']);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('rule_name', 'ilike', "%{$search}%")
                    ->orWhere('assigned_name', 'ilike', "%{$search}%")
                    ->orWhere('notes', 'ilike', "%{$search}%");
            });
        }
        if (! empty($filters['assignment_type'])) {
            $query->where('assignment_type', (string) $filters['assignment_type']);
        }
        if (! empty($filters['asset_category_id'])) {
            $query->where('asset_category_id', (string) $filters['asset_category_id']);
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $paginator = $query->orderByDesc('priority')->orderBy('sort_order')->orderBy('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (AssetMaintenanceAssignmentRule $rule) => $this->payload($rule));

        return $paginator;
    }

    public function store(string $tenantId, array $data, User $actor): array
    {
        $prepared = $this->prepare($tenantId, $data, $actor);
        $rule = DB::transaction(function () use ($tenantId, $prepared, $actor, $data) {
            $this->lockTenant($tenantId);
            $rule = AssetMaintenanceAssignmentRule::create($prepared + [
                'tenant_id' => $tenantId,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_assignment_rule_created', 'asset_maintenance_assignment_rule', $rule->id, null, [
                'rule_name' => $rule->rule_name,
                'asset_category_id' => $rule->asset_category_id,
                'priority' => $rule->priority,
                'assignment_type' => $rule->assignment_type,
                'assigned_name' => $rule->assigned_name,
                'is_active' => $rule->is_active,
            ]);

            return $rule;
        });

        $rule->load(['category:id,name_en,code', 'assignedUser:id,name_en,username,email', 'assignedVendor:id,code,name,phone,email']);

        return $this->payload($rule, true);
    }

    public function show(string $tenantId, string $id): array
    {
        $rule = $this->findAssetMaintenanceAssignmentRule($tenantId, $id);
        $rule->load(['category:id,name_en,code', 'assignedUser:id,name_en,username,email', 'assignedVendor:id,code,name,phone,email']);

        return $this->payload($rule, true);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $rule = $this->findAssetMaintenanceAssignmentRule($tenantId, $id);
        $old = $rule->only(['rule_name', 'asset_category_id', 'priority', 'assignment_type', 'assigned_name', 'is_active']);
        $prepared = $this->prepare($tenantId, $data, $actor, $rule);
        $prepared['updated_by'] = $actor->id;
        DB::transaction(function () use ($tenantId, $rule, $prepared, $actor, $old) {
            $this->lockTenant($tenantId);
            $locked = AssetMaintenanceAssignmentRule::where('tenant_id', $tenantId)->whereKey($rule->id)->lockForUpdate()->firstOrFail();
            $locked->update($prepared);
            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_assignment_rule_updated', 'asset_maintenance_assignment_rule', $locked->id, $old, [
                'rule_name' => $locked->rule_name,
                'asset_category_id' => $locked->asset_category_id,
                'priority' => $locked->priority,
                'assignment_type' => $locked->assignment_type,
                'assigned_name' => $locked->assigned_name,
                'is_active' => $locked->is_active,
            ]);
        });
        $rule->refresh()->load(['category:id,name_en,code', 'assignedUser:id,name_en,username,email', 'assignedVendor:id,code,name,phone,email']);

        return $this->payload($rule, true);
    }

    public function destroy(string $tenantId, string $id, User $actor): array
    {
        $rule = $this->findAssetMaintenanceAssignmentRule($tenantId, $id);
        $old = $rule->only(['rule_name', 'asset_category_id', 'assignment_type', 'assigned_name', 'is_active']);
        DB::transaction(function () use ($tenantId, $rule, $actor, $old) {
            $this->lockTenant($tenantId);
            $locked = AssetMaintenanceAssignmentRule::where('tenant_id', $tenantId)->whereKey($rule->id)->lockForUpdate()->firstOrFail();
            $ruleId = $locked->id;
            $locked->delete();
            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_assignment_rule_deleted', 'asset_maintenance_assignment_rule', $ruleId, $old, null);
        });

        return ['deleted' => true, 'id' => $id];
    }

    protected function prepare(string $tenantId, array $data, User $actor, ?AssetMaintenanceAssignmentRule $existing = null): array
    {
        $ruleName = $this->assetCleanString($data['rule_name'] ?? null) ?? $existing?->rule_name;
        if ($ruleName === null) {
            $this->fail('rule_name', 'Rule name is required.');
        }
        $assignmentType = $this->assetCleanString($data['assignment_type'] ?? null)
            ?? ($existing?->assignment_type ?? AssetMaintenanceAssignmentRule::ASSIGNMENT_INTERNAL);
        if (! isset(AssetMaintenanceAssignmentRule::ASSIGNMENT_TYPES[$assignmentType])) {
            $this->fail('assignment_type', 'Assignment type must be internal_staff or external_vendor.');
        }
        $categoryId = array_key_exists('asset_category_id', $data)
            ? ($data['asset_category_id'] ?: null)
            : $existing?->asset_category_id;
        if ($categoryId) {
            if (! Str::isUuid((string) $categoryId)) {
                $this->fail('asset_category_id', 'Asset category is invalid.');
            }
            $category = AssetCategory::where('tenant_id', $tenantId)->find($categoryId);
            if (! $category) {
                $this->fail('asset_category_id', 'Asset category not found.');
            }
        }
        $assignedUserId = array_key_exists('assigned_user_id', $data)
            ? ($data['assigned_user_id'] ?: null)
            : $existing?->assigned_user_id;
        $assignedVendorId = array_key_exists('assigned_vendor_id', $data)
            ? ($data['assigned_vendor_id'] ?: null)
            : $existing?->assigned_vendor_id;
        $assignedName = array_key_exists('assigned_name', $data)
            ? $this->assetCleanString($data['assigned_name'])
            : null;
        if ($assignmentType === AssetMaintenanceAssignmentRule::ASSIGNMENT_INTERNAL) {
            $assignedVendorId = null;
            if (! $assignedUserId) {
                $this->fail('assigned_user_id', 'Internal assignment rule requires an assigned staff user.');
            }
            if (! Str::isUuid((string) $assignedUserId)) {
                $this->fail('assigned_user_id', 'Assigned staff is invalid.');
            }
            $user = User::where('tenant_id', $tenantId)->find($assignedUserId);
            if (! $user) {
                $this->fail('assigned_user_id', 'Assigned staff not found.');
            }
            if ($assignedName === null) {
                $targetChanged = ! $existing
                    || (string) $existing->assigned_user_id !== (string) $assignedUserId
                    || $existing->assignment_type !== $assignmentType;
                $assignedName = ($targetChanged || ! $existing?->assigned_name)
                    ? $this->assetUserName($user)
                    : $existing->assigned_name;
            }
        } else {
            $assignedUserId = null;
            if (! $assignedVendorId) {
                $this->fail('assigned_vendor_id', 'External assignment rule requires an assigned vendor.');
            }
            if (! Str::isUuid((string) $assignedVendorId)) {
                $this->fail('assigned_vendor_id', 'Assigned vendor is invalid.');
            }
            $vendor = Vendor::where('tenant_id', $tenantId)->find($assignedVendorId);
            if (! $vendor) {
                $this->fail('assigned_vendor_id', 'Assigned vendor not found.');
            }
            if ($assignedName === null) {
                $targetChanged = ! $existing
                    || (string) $existing->assigned_vendor_id !== (string) $assignedVendorId
                    || $existing->assignment_type !== $assignmentType;
                $assignedName = ($targetChanged || ! $existing?->assigned_name)
                    ? $this->assetCleanString($vendor->name)
                    : $existing->assigned_name;
            }
        }

        return [
            'asset_category_id' => $categoryId ?: null,
            'rule_name' => $ruleName,
            'priority' => max(0, (int) ($data['priority'] ?? $existing?->priority ?? 0)),
            'assignment_type' => $assignmentType,
            'assigned_user_id' => $assignedUserId ?: null,
            'assigned_vendor_id' => $assignedVendorId ?: null,
            'assigned_name' => $assignedName,
            'is_active' => array_key_exists('is_active', $data)
                ? filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN)
                : (bool) ($existing?->is_active ?? true),
            'sort_order' => max(0, (int) ($data['sort_order'] ?? $existing?->sort_order ?? 0)),
            'notes' => array_key_exists('notes', $data) ? $this->assetCleanString($data['notes']) : $existing?->notes,
        ];
    }

    public function payload(AssetMaintenanceAssignmentRule $rule, bool $detail = false): array
    {
        $category = $rule->relationLoaded('category') ? $rule->category : null;
        $user = $rule->relationLoaded('assignedUser') ? $rule->assignedUser : null;
        $vendor = $rule->relationLoaded('assignedVendor') ? $rule->assignedVendor : null;
        $payload = [
            'id' => $rule->id,
            'rule_name' => $rule->rule_name,
            'asset_category_id' => $rule->asset_category_id,
            'category_name' => $category?->name_en,
            'category_code' => $category?->code,
            'priority' => (int) $rule->priority,
            'assignment_type' => $rule->assignment_type,
            'assignment_type_label' => AssetMaintenanceAssignmentRule::ASSIGNMENT_TYPES[$rule->assignment_type] ?? $rule->assignment_type,
            'assigned_user_id' => $rule->assigned_user_id,
            'assigned_vendor_id' => $rule->assigned_vendor_id,
            'assigned_name' => $rule->assigned_name ?? ($user ? $this->assetUserName($user) : $vendor?->name),
            'assigned_user' => $user ? ['id' => $user->id, 'name' => $this->assetUserName($user), 'email' => $user->email] : null,
            'assigned_vendor' => $vendor ? ['id' => $vendor->id, 'code' => $vendor->code, 'name' => $vendor->name, 'phone' => $vendor->phone, 'email' => $vendor->email] : null,
            'is_active' => (bool) $rule->is_active,
            'sort_order' => (int) $rule->sort_order,
            'notes' => $rule->notes,
            'created_at' => $rule->created_at?->toIso8601String(),
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
        if ($detail) {
            $payload['used_in_requests'] = (int) \App\Models\AssetMaintenanceRequest::where('tenant_id', $rule->tenant_id)
                ->where('assignment_rule_id', $rule->id)
                ->count();
        }

        return $payload;
    }
}
