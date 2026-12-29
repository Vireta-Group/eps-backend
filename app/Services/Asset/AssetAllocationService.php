<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetAllocation;
use App\Models\AssetMaintenanceRequest;
use App\Models\AssetReturnRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Student;
use App\Models\StudentParent;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Asset\Concerns\AssetHelpers;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssetAllocationService
{
    use AssetHelpers;

    public function meta(string $tenantId): array
    {
        $statusCounts = AssetAllocation::where('tenant_id', $tenantId)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();

        $ackCounts = AssetAllocation::where('tenant_id', $tenantId)
            ->selectRaw('acknowledgement_status, COUNT(*) as count')
            ->groupBy('acknowledgement_status')
            ->pluck('count', 'acknowledgement_status')
            ->map(fn ($count) => (int) $count)
            ->all();

        return [
            'feature' => 'Asset Allocation',
            'allocation_types' => $this->keyOptions(AssetAllocation::ALLOCATION_TYPES),
            'location_types' => $this->keyOptions(AssetAllocation::LOCATION_TYPES),
            'person_types' => $this->keyOptions(AssetAllocation::PERSON_TYPES),
            'conditions' => $this->keyOptions(AssetAllocation::CONDITIONS),
            'statuses' => $this->keyOptions(AssetAllocation::STATUSES),
            'acknowledgement_statuses' => $this->keyOptions(AssetAllocation::ACKNOWLEDGEMENT_STATUSES),
            'acknowledgement_methods' => $this->keyOptions(AssetAllocation::ACKNOWLEDGEMENT_METHODS),
            'departments' => Department::where('tenant_id', $tenantId)
                ->orderBy('name_en')
                ->get(['id', 'name_en', 'code'])
                ->map(fn (Department $department) => [
                    'id' => $department->id,
                    'name_en' => $department->name_en,
                    'code' => $department->code,
                ])
                ->values()
                ->all(),
            'stats' => [
                'total_allocations' => array_sum($statusCounts),
                'active_allocations' => $statusCounts[AssetAllocation::STATUS_ACTIVE] ?? 0,
                'returned_allocations' => $statusCounts[AssetAllocation::STATUS_RETURNED] ?? 0,
                'pending_acknowledgements' => $ackCounts[AssetAllocation::ACK_PENDING] ?? 0,
                'acknowledged_allocations' => $ackCounts[AssetAllocation::ACK_ACKNOWLEDGED] ?? 0,
                'overdue_expected_returns' => AssetAllocation::where('tenant_id', $tenantId)
                    ->where('status', AssetAllocation::STATUS_ACTIVE)
                    ->whereNotNull('expected_return_date')
                    ->where('expected_return_date', '<', now()->toDateString())
                    ->count(),
                'unallocated_assets' => Asset::where('tenant_id', $tenantId)
                    ->whereIn('status', [Asset::STATUS_ACTIVE, Asset::STATUS_IDLE])
                    ->whereDoesntHave('allocations', fn ($q) => $q->where('status', AssetAllocation::STATUS_ACTIVE))
                    ->count(),
            ],
        ];
    }

    public function recipients(string $tenantId, array $filters = []): array
    {
        $type = isset($filters['type']) && $filters['type'] !== '' ? (string) $filters['type'] : null;
        $data = [
            'teachers' => [],
            'staff' => [],
            'departments' => [],
            'students' => [],
        ];

        if ($type === null || $type === 'teacher') {
            Teacher::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->with(['user:id,name_en,name_bn,email'])
                ->orderBy('id')
                ->chunk(500, function ($teachers) use (&$data) {
                    foreach ($teachers as $teacher) {
                        $data['teachers'][] = [
                            'id' => $teacher->id,
                            'user_id' => $teacher->user_id,
                            'name' => $this->assetUserName($teacher->user) ?? $teacher->employee_id,
                            'employee_id' => $teacher->employee_id,
                            'designation' => $teacher->designation,
                        ];
                    }
                });
        }

        if ($type === null || $type === 'staff') {
            Employee::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->with(['user:id,name_en,name_bn,email', 'department:id,name_en,code'])
                ->orderBy('id')
                ->chunk(500, function ($employees) use (&$data) {
                    foreach ($employees as $employee) {
                        $data['staff'][] = [
                            'id' => $employee->id,
                            'user_id' => $employee->user_id,
                            'name' => $this->assetUserName($employee->user) ?? $employee->employee_id,
                            'employee_id' => $employee->employee_id,
                            'designation' => $employee->designation,
                            'department_id' => $employee->department_id,
                            'department_name' => $employee->department?->name_en,
                        ];
                    }
                });
        }

        if ($type === null || $type === 'department') {
            $departments = Department::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->orderBy('name_en')
                ->get(['id', 'name_en', 'code', 'head_id']);
            $headIds = $departments->pluck('head_id')->filter()->unique()->values()->all();
            $employeeUsers = $headIds === []
                ? collect()
                : Employee::where('tenant_id', $tenantId)->whereIn('id', $headIds)->pluck('user_id', 'id');
            $headUserIds = $headIds === []
                ? []
                : User::where('tenant_id', $tenantId)->whereIn('id', $headIds)->pluck('id', 'id')->all();
            foreach ($departments as $department) {
                $headUserId = $department->head_id
                    ? ($employeeUsers[$department->head_id] ?? ($headUserIds[$department->head_id] ?? null))
                    : null;
                $data['departments'][] = [
                    'id' => $department->id,
                    'name' => $department->name_en,
                    'code' => $department->code,
                    'head_id' => $department->head_id,
                    'head_user_id' => $headUserId,
                ];
            }
        }

        if ($type === null || $type === 'student') {
            Student::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->orderBy('id')
                ->chunk(500, function ($students) use (&$data) {
                    $ids = $students->pluck('id')->all();
                    $parentMap = StudentParent::whereIn('student_id', $ids)
                        ->where('status', 'active')
                        ->orderByDesc('is_primary')
                        ->get(['student_id', 'user_id'])
                        ->groupBy('student_id')
                        ->map(fn ($rows) => $rows->first()->user_id)
                        ->all();
                    foreach ($students as $student) {
                        $data['students'][] = [
                            'id' => $student->id,
                            'student_id' => $student->student_id,
                            'name' => $student->name_en,
                            'parent_user_id' => $parentMap[$student->id] ?? null,
                        ];
                    }
                });
        }

        return [
            'type' => $type,
            'teachers' => $data['teachers'],
            'staff' => $data['staff'],
            'departments' => $data['departments'],
            'students' => $data['students'],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetAllocation::where('tenant_id', $tenantId)
            ->with($this->allocationRelations());

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('location_name', 'ilike', "%{$search}%")
                    ->orWhere('person_name', 'ilike', "%{$search}%")
                    ->orWhere('recipient_name', 'ilike', "%{$search}%")
                    ->orWhere('purpose', 'ilike', "%{$search}%")
                    ->orWhere('notes', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search) {
                        $assetQuery->where('name_en', 'ilike', "%{$search}%")
                            ->orWhere('name_bn', 'ilike', "%{$search}%")
                            ->orWhere('asset_code', 'ilike', "%{$search}%")
                            ->orWhere('category_asset_code', 'ilike', "%{$search}%")
                            ->orWhere('asset_tag_number', 'ilike', "%{$search}%");
                    })
                    ->orWhereHas('department', fn ($departmentQuery) => $departmentQuery->where('name_en', 'ilike', "%{$search}%"));
            });
        }
        if (! empty($filters['allocation_type'])) {
            $query->where('allocation_type', (string) $filters['allocation_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['location_type'])) {
            $query->where('location_type', (string) $filters['location_type']);
        }
        if (! empty($filters['person_type'])) {
            $query->where('person_type', (string) $filters['person_type']);
        }
        if (! empty($filters['department_id'])) {
            $query->where('department_id', (string) $filters['department_id']);
        }
        if (! empty($filters['asset_id'])) {
            $query->where('asset_id', (string) $filters['asset_id']);
        }
        if (! empty($filters['acknowledgement_status'])) {
            $query->where('acknowledgement_status', (string) $filters['acknowledgement_status']);
        }
        if (! empty($filters['date_from'])) {
            $query->where('allocation_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->where('allocation_date', '<=', (string) $filters['date_to']);
        }
        if (array_key_exists('overdue', $filters) && filter_var($filters['overdue'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('status', AssetAllocation::STATUS_ACTIVE)
                ->whereNotNull('expected_return_date')
                ->where('expected_return_date', '<', now()->toDateString());
        }

        return $query
            ->orderByDesc('allocation_date')
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    public function create(string $tenantId, array $data, User $actor): array
    {
        return DB::transaction(function () use ($tenantId, $data, $actor) {
            $this->lockTenant($tenantId);
            $asset = $this->findAsset($tenantId, (string) $data['asset_id']);
            $this->assertAllocatable($asset);

            $type = (string) $data['allocation_type'];
            if (! array_key_exists($type, AssetAllocation::ALLOCATION_TYPES)) {
                $this->fail('allocation_type', 'Invalid allocation type.');
            }

            $allocationDate = ! empty($data['allocation_date'])
                ? Carbon::parse((string) $data['allocation_date'])->toDateString()
                : now()->toDateString();
            $expectedReturn = ! empty($data['expected_return_date'])
                ? Carbon::parse((string) $data['expected_return_date'])->toDateString()
                : null;
            if ($expectedReturn !== null && $expectedReturn < $allocationDate) {
                $this->fail('expected_return_date', 'Expected return date cannot be before allocation date.');
            }

            $condition = (string) $data['condition_at_allocation'];
            if (! array_key_exists($condition, AssetAllocation::CONDITIONS)) {
                $this->fail('condition_at_allocation', 'Invalid condition at allocation.');
            }

            $target = $this->resolveTarget($tenantId, $type, $data, $asset);
            $allocatedBy = $this->resolveTenantUser($tenantId, $data['allocated_by'] ?? null) ?? $actor;
            $ackRequired = array_key_exists('acknowledgement_required', $data)
                ? (bool) $data['acknowledgement_required']
                : true;

            $allocation = AssetAllocation::create([
                'tenant_id' => $tenantId,
                'asset_id' => $asset->id,
                'allocation_type' => $type,
                'location_type' => $target['location_type'],
                'location_name' => $target['location_name'],
                'location_floor' => $target['location_floor'],
                'map_position_x' => $target['map_position_x'],
                'map_position_y' => $target['map_position_y'],
                'person_type' => $target['person_type'],
                'person_id' => $target['person_id'],
                'person_name' => $target['person_name'],
                'department_id' => $target['department_id'],
                'recipient_user_id' => $target['recipient_user_id'],
                'recipient_name' => $target['recipient_name'],
                'allocation_date' => $allocationDate,
                'expected_return_date' => $expectedReturn,
                'purpose' => trim((string) $data['purpose']),
                'condition_at_allocation' => $condition,
                'condition_photos' => $this->normalizeAssetEvidence($data['condition_photos'] ?? []),
                'allocated_by' => $allocatedBy->id,
                'acknowledgement_required' => $ackRequired,
                'acknowledgement_status' => $ackRequired ? AssetAllocation::ACK_PENDING : AssetAllocation::ACK_NOT_REQUIRED,
                'acknowledgement_reminder_count' => 0,
                'status' => AssetAllocation::STATUS_ACTIVE,
                'notes' => $this->assetCleanString($data['notes'] ?? null),
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $place = $this->assetAllocationPlace($allocation);
            $asset->update([
                'status' => Asset::STATUS_IN_USE,
                'location' => mb_substr($place, 0, 255),
                'updated_by' => $actor->id,
            ]);

            $this->assetLogAudit($tenantId, $actor, 'asset_allocated', 'asset_allocation', $allocation->id, null, [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'allocation_type' => $type,
                'location_or_person' => $place,
                'allocation_date' => $allocationDate,
                'acknowledgement_required' => $ackRequired,
            ]);

            $this->notifyAllocation($tenantId, $allocation, $asset, $ackRequired);

            return $this->payload($allocation->fresh(), true);
        });
    }

    public function show(string $tenantId, string $id): array
    {
        $allocation = $this->findAssetAllocation($tenantId, $id);

        return $this->payload($allocation, true);
    }

    public function acknowledge(string $tenantId, string $id, array $data, User $actor, bool $canManage = false): array
    {
        $existing = $this->findAssetAllocation($tenantId, $id);
        if (! $canManage && $existing->recipient_user_id !== $actor->id) {
            $this->fail('authorization', 'You are not allowed to acknowledge this asset allocation.');
        }

        return DB::transaction(function () use ($tenantId, $existing, $data, $actor) {
            $allocation = AssetAllocation::where('tenant_id', $tenantId)
                ->where('id', $existing->id)
                ->lockForUpdate()
                ->first();
            if (! $allocation) {
                abort(404);
            }
            if ($allocation->status !== AssetAllocation::STATUS_ACTIVE) {
                $this->fail('status', 'Only active allocations can be acknowledged.');
            }
            if (! $allocation->acknowledgement_required) {
                $this->fail('acknowledgement_required', 'This allocation does not require acknowledgement.');
            }
            if ($allocation->acknowledgement_status === AssetAllocation::ACK_ACKNOWLEDGED) {
                $this->fail('acknowledgement_status', 'This allocation is already acknowledged.');
            }

            $method = isset($data['acknowledgement_method']) && $data['acknowledgement_method'] !== ''
                ? (string) $data['acknowledgement_method']
                : AssetAllocation::ACK_METHOD_CLICK;
            if (! array_key_exists($method, AssetAllocation::ACKNOWLEDGEMENT_METHODS)) {
                $this->fail('acknowledgement_method', 'Invalid acknowledgement method.');
            }
            $signature = $this->assetCleanString($data['acknowledgement_signature'] ?? null);
            if ($method === AssetAllocation::ACK_METHOD_SIGNATURE && $signature === null) {
                $this->fail('acknowledgement_signature', 'Digital signature is required for signature acknowledgement.');
            }
            $confirmed = (string) ($data['confirmed_condition'] ?? '');
            if (! array_key_exists($confirmed, AssetAllocation::CONDITIONS)) {
                $this->fail('confirmed_condition', 'Please confirm the asset condition.');
            }

            $allocation->update([
                'acknowledgement_status' => AssetAllocation::ACK_ACKNOWLEDGED,
                'acknowledged_at' => now(),
                'acknowledged_by' => $actor->id,
                'acknowledgement_method' => $method,
                'acknowledgement_signature' => $signature,
                'confirmed_condition' => $confirmed,
                'acknowledgement_notes' => $this->assetCleanString($data['acknowledgement_notes'] ?? null),
                'updated_by' => $actor->id,
            ]);

            $this->assetLogAudit($tenantId, $actor, 'asset_allocation_acknowledged', 'asset_allocation', $allocation->id, [
                'acknowledgement_status' => AssetAllocation::ACK_PENDING,
            ], [
                'acknowledgement_status' => AssetAllocation::ACK_ACKNOWLEDGED,
                'acknowledgement_method' => $method,
                'confirmed_condition' => $confirmed,
            ]);

            return $this->payload($allocation->fresh(), true);
        });
    }

    public function sendReminder(string $tenantId, string $id, User $actor): array
    {
        return DB::transaction(function () use ($tenantId, $id, $actor) {
            $existing = $this->findAssetAllocation($tenantId, $id);
            $allocation = AssetAllocation::where('tenant_id', $tenantId)
                ->where('id', $existing->id)
                ->lockForUpdate()
                ->first();
            if (! $allocation) {
                abort(404);
            }
            if ($allocation->status !== AssetAllocation::STATUS_ACTIVE) {
                $this->fail('status', 'Reminder can only be sent for active allocations.');
            }
            if (! $allocation->acknowledgement_required || $allocation->acknowledgement_status !== AssetAllocation::ACK_PENDING) {
                $this->fail('acknowledgement_status', 'Reminder is only applicable to pending acknowledgements.');
            }
            if (! $allocation->recipient_user_id) {
                $this->fail('recipient_user_id', 'Allocation has no recipient user to remind.');
            }

            $allocation->update([
                'acknowledgement_reminder_count' => $allocation->acknowledgement_reminder_count + 1,
                'last_ack_reminder_at' => now(),
                'updated_by' => $actor->id,
            ]);

            $this->triggerAckReminder($tenantId, $allocation);
            $this->assetLogAudit($tenantId, $actor, 'asset_allocation_reminder_sent', 'asset_allocation', $allocation->id, null, [
                'reminder_count' => $allocation->acknowledgement_reminder_count,
                'recipient_user_id' => $allocation->recipient_user_id,
            ]);

            return $this->payload($allocation->fresh(), true) + ['reminder_sent' => true];
        });
    }

    public function processPendingReminders(?string $tenantId = null, int $hours = 24): array
    {
        $hours = max(1, min(720, $hours));
        $cutoff = now()->subHours($hours);

        $query = AssetAllocation::query()
            ->where('status', AssetAllocation::STATUS_ACTIVE)
            ->where('acknowledgement_required', true)
            ->where('acknowledgement_status', AssetAllocation::ACK_PENDING)
            ->whereNotNull('recipient_user_id')
            ->where('created_at', '<=', $cutoff)
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('last_ack_reminder_at')
                    ->orWhere('last_ack_reminder_at', '<=', $cutoff);
            });
        if ($tenantId !== null && $tenantId !== '') {
            $query->where('tenant_id', $tenantId);
        }

        $sent = 0;
        $tenants = [];
        $query->chunkById(100, function ($allocations) use (&$sent, &$tenants) {
            foreach ($allocations as $candidate) {
                DB::transaction(function () use ($candidate, &$sent, &$tenants) {
                    $allocation = AssetAllocation::where('tenant_id', $candidate->tenant_id)
                        ->where('id', $candidate->id)
                        ->lockForUpdate()
                        ->first();
                    if (! $allocation
                        || $allocation->status !== AssetAllocation::STATUS_ACTIVE
                        || $allocation->acknowledgement_status !== AssetAllocation::ACK_PENDING
                        || ! $allocation->recipient_user_id) {
                        return;
                    }

                    $allocation->update([
                        'acknowledgement_reminder_count' => $allocation->acknowledgement_reminder_count + 1,
                        'last_ack_reminder_at' => now(),
                    ]);
                    $this->triggerAckReminder($allocation->tenant_id, $allocation);
                    $this->assetLogAudit($allocation->tenant_id, null, 'asset_allocation_reminder_sent', 'asset_allocation', $allocation->id, null, [
                        'reminder_count' => $allocation->acknowledgement_reminder_count,
                        'via' => 'scheduler',
                    ]);
                    $tenants[$allocation->tenant_id] = ($tenants[$allocation->tenant_id] ?? 0) + 1;
                    $sent++;
                });
            }
        });

        return [
            'reminders_sent' => $sent,
            'tenants' => $tenants,
            'hours' => $hours,
            'cutoff' => $cutoff->toIso8601String(),
        ];
    }

    public function handoverForm(string $tenantId, string $id, User $actor): array
    {
        $allocation = $this->findAssetAllocation($tenantId, $id);
        $data = $this->payload($allocation, true);

        return [
            'title' => 'Physical Handover Form',
            'generated_at' => now()->toIso8601String(),
            'generated_by' => [
                'id' => $actor->id,
                'name' => $this->assetUserName($actor),
            ],
            'allocation' => $data,
            'print_html' => $this->handoverFormHtml($allocation, $data),
        ];
    }

    public function history(string $tenantId, string $assetId): array
    {
        $asset = $this->findAsset($tenantId, $assetId);
        $rows = AssetAllocation::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->with($this->allocationRelations())
            ->orderBy('allocation_date')
            ->orderBy('created_at')
            ->get()
            ->map(fn (AssetAllocation $allocation) => $this->historyRow($allocation))
            ->values()
            ->all();

        return [
            'asset' => $this->assetSummary($asset),
            'total' => count($rows),
            'history' => $rows,
        ];
    }

    public function exportHistory(string $tenantId, ?string $assetId = null, array $filters = []): array
    {
        $query = AssetAllocation::where('tenant_id', $tenantId)->with($this->allocationRelations());
        if ($assetId !== null && $assetId !== '') {
            $asset = $this->findAsset($tenantId, $assetId);
            $query->where('asset_id', $asset->id);
        }
        if (! empty($filters['allocation_type'])) {
            $query->where('allocation_type', (string) $filters['allocation_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['date_from'])) {
            $query->where('allocation_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->where('allocation_date', '<=', (string) $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('location_name', 'ilike', "%{$search}%")
                    ->orWhere('person_name', 'ilike', "%{$search}%")
                    ->orWhere('recipient_name', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search) {
                        $assetQuery->where('name_en', 'ilike', "%{$search}%")
                            ->orWhere('asset_code', 'ilike', "%{$search}%");
                    });
            });
        }

        $rows = [];
        $query->chunkById(500, function ($allocations) use (&$rows) {
            foreach ($allocations as $allocation) {
                $row = $this->historyRow($allocation);
                $asset = $allocation->asset;
                $rows[] = [
                    $asset?->asset_code,
                    $asset?->name_en,
                    $row['allocation_date'],
                    $row['return_date'] ?? '',
                    $row['duration_days'] ?? '',
                    AssetAllocation::ALLOCATION_TYPES[$allocation->allocation_type] ?? $allocation->allocation_type,
                    $row['location_or_person'],
                    $row['purpose'],
                    $row['condition_in_label'] ?? '',
                    $row['condition_out_label'] ?? '',
                    $row['allocated_by'] ?? '',
                    $row['returned_by'] ?? '',
                    $row['status_label'],
                    $row['notes'] ?? '',
                ];
            }
        });

        return [
            'filename' => 'asset_allocation_history_'.now()->format('Ymd_His').'.csv',
            'headers' => [
                'Asset Code', 'Asset Name', 'Allocation Date', 'Return Date', 'Duration (Days)',
                'Allocation Type', 'Location/Person', 'Purpose', 'Condition In', 'Condition Out',
                'Allocated By', 'Returned By', 'Status', 'Notes',
            ],
            'rows' => $rows,
        ];
    }

    public function currentReport(string $tenantId, array $filters = []): array
    {
        $query = AssetAllocation::where('tenant_id', $tenantId)
            ->where('status', AssetAllocation::STATUS_ACTIVE)
            ->with($this->allocationRelations());

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('location_name', 'ilike', "%{$search}%")
                    ->orWhere('person_name', 'ilike', "%{$search}%")
                    ->orWhere('recipient_name', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search) {
                        $assetQuery->where('name_en', 'ilike', "%{$search}%")
                            ->orWhere('asset_code', 'ilike', "%{$search}%");
                    });
            });
        }
        if (! empty($filters['allocation_type'])) {
            $query->where('allocation_type', (string) $filters['allocation_type']);
        }
        if (! empty($filters['department_id'])) {
            $query->where('department_id', (string) $filters['department_id']);
        }
        if (! empty($filters['location_type'])) {
            $query->where('location_type', (string) $filters['location_type']);
        }
        if (! empty($filters['person_type'])) {
            $query->where('person_type', (string) $filters['person_type']);
        }

        $items = $query->orderBy('allocation_date')
            ->get()
            ->map(fn (AssetAllocation $allocation) => $this->payload($allocation))
            ->values()
            ->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'total' => count($items),
            'items' => $items,
        ];
    }

    public function byPerson(string $tenantId): array
    {
        $allocations = AssetAllocation::where('tenant_id', $tenantId)
            ->where('status', AssetAllocation::STATUS_ACTIVE)
            ->where('allocation_type', AssetAllocation::TYPE_PERSON)
            ->with($this->allocationRelations())
            ->orderBy('person_type')
            ->orderBy('person_name')
            ->get();

        $groups = [];
        foreach ($allocations as $allocation) {
            $key = ($allocation->person_type ?? 'other').'|'.($allocation->person_id ?? $allocation->person_name ?? 'unknown');
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'person_type' => $allocation->person_type,
                    'person_type_label' => AssetAllocation::PERSON_TYPES[$allocation->person_type] ?? $allocation->person_type,
                    'person_id' => $allocation->person_id,
                    'person_name' => $allocation->person_name ?? $allocation->recipient_name,
                    'recipient_user_id' => $allocation->recipient_user_id,
                    'total_assets' => 0,
                    'assets' => [],
                ];
            }
            $groups[$key]['assets'][] = $this->reportAssetRow($allocation);
            $groups[$key]['total_assets']++;
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'total_groups' => count($groups),
            'groups' => array_values($groups),
        ];
    }

    public function byDepartment(string $tenantId): array
    {
        $allocations = AssetAllocation::where('tenant_id', $tenantId)
            ->where('status', AssetAllocation::STATUS_ACTIVE)
            ->with($this->allocationRelations())
            ->orderBy('department_id')
            ->get();

        $groups = [];
        foreach ($allocations as $allocation) {
            $asset = $allocation->asset;
            $departmentId = $allocation->department_id ?: $asset?->department_id;
            $departmentName = $allocation->department?->name_en
                ?? $asset?->department?->name_en
                ?? ($asset?->department?->code ?: 'Unassigned');
            if (! $departmentId) {
                $departmentId = 'unassigned';
                $departmentName = 'Unassigned';
            }
            if (! isset($groups[$departmentId])) {
                $groups[$departmentId] = [
                    'department_id' => $departmentId === 'unassigned' ? null : $departmentId,
                    'department_name' => $departmentName,
                    'total_assets' => 0,
                    'assets' => [],
                ];
            }
            $groups[$departmentId]['assets'][] = $this->reportAssetRow($allocation);
            $groups[$departmentId]['total_assets']++;
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'total_groups' => count($groups),
            'groups' => array_values($groups),
        ];
    }

    public function byLocation(string $tenantId): array
    {
        $allocations = AssetAllocation::where('tenant_id', $tenantId)
            ->where('status', AssetAllocation::STATUS_ACTIVE)
            ->where('allocation_type', AssetAllocation::TYPE_LOCATION)
            ->with($this->allocationRelations())
            ->orderBy('location_type')
            ->orderBy('location_name')
            ->get();

        $groups = [];
        foreach ($allocations as $allocation) {
            $key = ($allocation->location_type ?? 'other').'|'.($allocation->location_name ?? '').'|'.($allocation->location_floor ?? '');
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'location_type' => $allocation->location_type,
                    'location_type_label' => AssetAllocation::LOCATION_TYPES[$allocation->location_type] ?? $allocation->location_type,
                    'location_name' => $allocation->location_name,
                    'location_floor' => $allocation->location_floor,
                    'total_assets' => 0,
                    'assets' => [],
                ];
            }
            $groups[$key]['assets'][] = $this->reportAssetRow($allocation);
            $groups[$key]['total_assets']++;
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'total_groups' => count($groups),
            'groups' => array_values($groups),
        ];
    }

    public function unallocated(string $tenantId): array
    {
        $assets = Asset::where('tenant_id', $tenantId)
            ->whereIn('status', [Asset::STATUS_ACTIVE, Asset::STATUS_IDLE])
            ->whereDoesntHave('allocations', fn ($q) => $q->where('status', AssetAllocation::STATUS_ACTIVE))
            ->with(['category:id,name_en,code', 'department:id,name_en,code'])
            ->orderBy('asset_code')
            ->get()
            ->map(fn (Asset $asset) => [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'category_asset_code' => $asset->category_asset_code,
                'name_en' => $asset->name_en,
                'name_bn' => $asset->name_bn,
                'status' => $asset->status,
                'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                'location' => $asset->location,
                'category' => $asset->category ? [
                    'id' => $asset->category->id,
                    'name_en' => $asset->category->name_en,
                    'code' => $asset->category->code,
                ] : null,
                'department' => $asset->department ? [
                    'id' => $asset->department->id,
                    'name_en' => $asset->department->name_en,
                    'code' => $asset->department->code,
                ] : null,
                'purchase_price' => round((float) $asset->purchase_price, 2),
            ])
            ->values()
            ->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'total' => count($assets),
            'assets' => $assets,
        ];
    }

    public function longTerm(string $tenantId, int $days = 365): array
    {
        $days = max(1, min(3650, $days));
        $cutoff = now()->subDays($days)->toDateString();

        $items = AssetAllocation::where('tenant_id', $tenantId)
            ->where('status', AssetAllocation::STATUS_ACTIVE)
            ->whereNotNull('allocation_date')
            ->where('allocation_date', '<=', $cutoff)
            ->with($this->allocationRelations())
            ->orderBy('allocation_date')
            ->get()
            ->map(function (AssetAllocation $allocation) {
                $row = $this->payload($allocation);
                $row['days_in_location'] = $allocation->allocation_date
                    ? (int) Carbon::parse($allocation->allocation_date)->diffInDays(now())
                    : 0;
                $row['same_location_long_term'] = true;

                return $row;
            })
            ->values()
            ->all();

        return [
            'threshold_days' => $days,
            'cutoff_date' => $cutoff,
            'generated_at' => now()->toIso8601String(),
            'total' => count($items),
            'items' => $items,
        ];
    }

    public function tracking(string $tenantId, array $filters = []): array
    {
        $code = trim((string) ($filters['code'] ?? ''));
        if ($code === '') {
            $this->fail('code', 'Asset code or QR value is required.');
        }
        $asset = $this->findAssetByScanCode($tenantId, $code);
        $active = AssetAllocation::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->where('status', AssetAllocation::STATUS_ACTIVE)
            ->with($this->allocationRelations())
            ->first();
        $latest = AssetAllocation::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->with($this->allocationRelations())
            ->orderByDesc('allocation_date')
            ->orderByDesc('created_at')
            ->first();

        return [
            'scanned_code' => $code,
            'scanned_at' => now()->toIso8601String(),
            'asset' => $this->assetSummary($asset),
            'current_status' => [
                'status' => $asset->status,
                'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                'location' => $asset->location,
                'condition_at_purchase' => $asset->condition_at_purchase,
                'condition_label' => Asset::CONDITIONS[$asset->condition_at_purchase] ?? $asset->condition_at_purchase,
            ],
            'is_allocated' => $active !== null,
            'current_allocation' => $active ? $this->payload($active, true) : null,
            'latest_allocation' => $latest ? $this->historyRow($latest) : null,
            'allocation_history_count' => AssetAllocation::where('tenant_id', $tenantId)->where('asset_id', $asset->id)->count(),
            'maintenance_requests_count' => AssetMaintenanceRequest::where('tenant_id', $tenantId)->where('asset_id', $asset->id)->count(),
        ];
    }

    public function quickCheck(string $tenantId, array $data, User $actor): array
    {
        if (! empty($data['code'])) {
            $code = trim((string) $data['code']);
        } elseif (! empty($data['asset_id'])) {
            $asset = $this->findAsset($tenantId, (string) $data['asset_id']);
            $code = $asset->asset_code;
        } else {
            $this->fail('asset_id', 'Asset or scanned code is required.');
        }

        $tracking = $this->tracking($tenantId, ['code' => $code]);
        $this->assetLogAudit($tenantId, $actor, 'asset_quick_check', 'asset', $tracking['asset']['id'], null, [
            'code' => $code,
            'status' => $tracking['asset']['status'],
        ]);

        return $tracking + [
            'quick_check' => [
                'checked_at' => now()->toIso8601String(),
                'checked_by' => [
                    'id' => $actor->id,
                    'name' => $this->assetUserName($actor),
                ],
                'mobile_friendly' => true,
            ],
        ];
    }

    public function locationMap(string $tenantId, array $filters = []): array
    {
        $query = AssetAllocation::where('tenant_id', $tenantId)
            ->where('status', AssetAllocation::STATUS_ACTIVE)
            ->where('allocation_type', AssetAllocation::TYPE_LOCATION)
            ->with($this->allocationRelations());

        if (! empty($filters['location_type'])) {
            $query->where('location_type', (string) $filters['location_type']);
        }
        if (! empty($filters['location_floor'])) {
            $query->where('location_floor', (string) $filters['location_floor']);
        }
        if (! empty($filters['location_name'])) {
            $query->where('location_name', 'ilike', '%'.trim((string) $filters['location_name']).'%');
        }

        $items = $query->orderBy('location_floor')
            ->orderBy('location_name')
            ->get()
            ->map(fn (AssetAllocation $allocation) => [
                'allocation_id' => $allocation->id,
                'asset_id' => $allocation->asset_id,
                'asset_code' => $allocation->asset?->asset_code,
                'asset_name' => $allocation->asset?->name_en,
                'location_type' => $allocation->location_type,
                'location_type_label' => AssetAllocation::LOCATION_TYPES[$allocation->location_type] ?? $allocation->location_type,
                'location_name' => $allocation->location_name,
                'location_floor' => $allocation->location_floor,
                'map_position_x' => $allocation->map_position_x !== null ? (float) $allocation->map_position_x : null,
                'map_position_y' => $allocation->map_position_y !== null ? (float) $allocation->map_position_y : null,
                'has_coordinates' => $allocation->map_position_x !== null && $allocation->map_position_y !== null,
                'allocation_date' => $allocation->allocation_date?->toDateString(),
                'location_or_person' => $this->assetAllocationPlace($allocation),
            ])
            ->values()
            ->all();

        $floors = collect($items)->pluck('location_floor')->filter()->unique()->values()->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'total' => count($items),
            'floors' => $floors,
            'locations' => $items,
        ];
    }

    protected function assertAllocatable(Asset $asset): void
    {
        if (AssetAllocation::where('tenant_id', $asset->tenant_id)
            ->where('asset_id', $asset->id)
            ->where('status', AssetAllocation::STATUS_ACTIVE)
            ->exists()) {
            $this->fail('asset_id', 'Asset already has an active allocation. Return it before reallocating (Return → Reallocate).');
        }
        if (! in_array($asset->status, [Asset::STATUS_ACTIVE, Asset::STATUS_IDLE], true)) {
            $this->fail('asset_id', 'Asset status ('.$asset->status.') cannot be allocated. Only active or idle assets can be allocated.');
        }
    }

    protected function resolveTarget(string $tenantId, string $type, array $data, Asset $asset): array
    {
        $target = [
            'location_type' => null,
            'location_name' => null,
            'location_floor' => null,
            'map_position_x' => null,
            'map_position_y' => null,
            'person_type' => null,
            'person_id' => null,
            'person_name' => null,
            'department_id' => null,
            'recipient_user_id' => null,
            'recipient_name' => null,
        ];

        if ($type === AssetAllocation::TYPE_LOCATION) {
            $locationType = (string) ($data['location_type'] ?? '');
            if (! array_key_exists($locationType, AssetAllocation::LOCATION_TYPES)) {
                $this->fail('location_type', 'Location type is required for location based allocation.');
            }
            $locationName = $this->assetCleanString($data['location_name'] ?? null);
            if ($locationType === 'custom' && $locationName === null) {
                $this->fail('location_name', 'Location name is required for custom location.');
            }
            $locationName = $locationName ?? AssetAllocation::LOCATION_TYPES[$locationType];
            $target['location_type'] = $locationType;
            $target['location_name'] = $locationName;
            $target['location_floor'] = $this->assetCleanString($data['location_floor'] ?? null);
            $target['map_position_x'] = isset($data['map_position_x']) && $data['map_position_x'] !== '' ? round((float) $data['map_position_x'], 2) : null;
            $target['map_position_y'] = isset($data['map_position_y']) && $data['map_position_y'] !== '' ? round((float) $data['map_position_y'], 2) : null;

            $recipient = $this->resolveTenantUser($tenantId, $data['recipient_user_id'] ?? null);
            if ($recipient) {
                $target['recipient_user_id'] = $recipient->id;
                $target['recipient_name'] = $this->assetUserName($recipient) ?? $locationName;
            } else {
                $target['recipient_name'] = $locationName;
            }
            $target['department_id'] = $this->resolveDepartmentId($tenantId, $data['department_id'] ?? null, $asset->department_id);

            return $target;
        }

        $personType = (string) ($data['person_type'] ?? '');
        if (! array_key_exists($personType, AssetAllocation::PERSON_TYPES)) {
            $this->fail('person_type', 'Person type is required for person based allocation.');
        }
        $personId = $this->assetCleanString($data['person_id'] ?? null);
        $personName = $this->assetCleanString($data['person_name'] ?? null);
        $recipientId = null;
        $departmentFallback = $asset->department_id;

        if ($personType === 'teacher') {
            if ($personId === null || ! Str::isUuid($personId)) {
                $this->fail('person_id', 'Teacher is required for person based allocation.');
            }
            $teacher = Teacher::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->with(['user:id,name_en,name_bn,email'])
                ->find($personId);
            if (! $teacher) {
                $this->fail('person_id', 'Selected teacher was not found.');
            }
            $personName = $personName ?? $this->assetUserName($teacher->user) ?? $teacher->employee_id;
            $recipientId = $teacher->user_id;
        } elseif ($personType === 'staff') {
            if ($personId === null || ! Str::isUuid($personId)) {
                $this->fail('person_id', 'Staff member is required for person based allocation.');
            }
            $employee = Employee::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->with(['user:id,name_en,name_bn,email'])
                ->find($personId);
            if (! $employee) {
                $this->fail('person_id', 'Selected staff member was not found.');
            }
            $personName = $personName ?? $this->assetUserName($employee->user) ?? $employee->employee_id;
            $recipientId = $employee->user_id;
            $departmentFallback = $employee->department_id ?? $departmentFallback;
        } elseif ($personType === 'department') {
            if ($personId === null || ! Str::isUuid($personId)) {
                $this->fail('person_id', 'Department is required for person based allocation.');
            }
            $department = Department::where('tenant_id', $tenantId)->where('is_active', true)->find($personId);
            if (! $department) {
                $this->fail('person_id', 'Selected department was not found.');
            }
            $personName = $personName ?? $department->name_en;
            $departmentFallback = $department->id;
            if ($department->head_id) {
                $employee = Employee::where('tenant_id', $tenantId)->where('id', $department->head_id)->first();
                if ($employee && $employee->user_id) {
                    $recipientId = $employee->user_id;
                } else {
                    $headUser = User::where('tenant_id', $tenantId)->where('id', $department->head_id)->first();
                    $recipientId = $headUser?->id;
                }
            }
        } else {
            if ($personId === null || ! Str::isUuid($personId)) {
                $this->fail('person_id', 'Student is required for student asset allocation.');
            }
            $student = Student::where('tenant_id', $tenantId)->where('is_active', true)->find($personId);
            if (! $student) {
                $this->fail('person_id', 'Selected student was not found.');
            }
            $personName = $personName ?? $student->name_en;
            $parent = StudentParent::where('student_id', $student->id)
                ->where('status', 'active')
                ->orderByDesc('is_primary')
                ->first();
            $recipientId = $parent?->user_id;
        }

        $explicitRecipient = $this->resolveTenantUser($tenantId, $data['recipient_user_id'] ?? null);
        if ($explicitRecipient) {
            $recipientId = $explicitRecipient->id;
            if ($personName === null) {
                $personName = $this->assetUserName($explicitRecipient);
            }
        }
        $recipient = $recipientId ? $this->resolveTenantUser($tenantId, $recipientId) : null;

        $target['person_type'] = $personType;
        $target['person_id'] = $personId;
        $target['person_name'] = $personName;
        $target['recipient_user_id'] = $recipient?->id;
        $target['recipient_name'] = $this->assetUserName($recipient) ?? $personName;
        $target['department_id'] = $this->resolveDepartmentId($tenantId, $data['department_id'] ?? null, $departmentFallback);

        return $target;
    }

    protected function resolveTenantUser(string $tenantId, mixed $userId): ?User
    {
        $userId = $this->assetCleanString($userId);
        if ($userId === null || ! Str::isUuid($userId)) {
            return null;
        }

        return User::where('tenant_id', $tenantId)->find($userId);
    }

    protected function resolveDepartmentId(string $tenantId, mixed $departmentId, ?string $fallback = null): ?string
    {
        $departmentId = $this->assetCleanString($departmentId);
        if ($departmentId !== null) {
            if (! Str::isUuid($departmentId)) {
                $this->fail('department_id', 'Invalid department selected.');
            }
            $exists = Department::where('tenant_id', $tenantId)->where('id', $departmentId)->exists();
            if (! $exists) {
                $this->fail('department_id', 'Selected department was not found.');
            }

            return $departmentId;
        }

        return $fallback;
    }

    protected function notifyAllocation(string $tenantId, AssetAllocation $allocation, Asset $asset, bool $ackRequired): void
    {
        $recipientId = $allocation->recipient_user_id;
        if (! $recipientId) {
            return;
        }
        $variables = [
            'asset_name' => $asset->name_en,
            'asset_code' => $asset->asset_code,
            'allocation_type' => AssetAllocation::ALLOCATION_TYPES[$allocation->allocation_type] ?? $allocation->allocation_type,
            'location_or_person' => $this->assetAllocationPlace($allocation),
            'allocation_date' => $allocation->allocation_date?->toDateString(),
            'expected_return_date' => $allocation->expected_return_date?->toDateString() ?? 'N/A',
            'purpose' => $allocation->purpose,
            'condition_at_allocation' => AssetAllocation::CONDITIONS[$allocation->condition_at_allocation] ?? $allocation->condition_at_allocation,
            'message' => 'Asset '.$asset->asset_code.' has been allocated to you.',
            'school_name' => $this->schoolCodeForTenant($tenantId),
        ];

        try {
            app(NotificationEngine::class)->trigger($tenantId, 'asset.allocation_assigned', $variables, [
                'user_ids' => [$recipientId],
            ]);
            if ($ackRequired) {
                app(NotificationEngine::class)->trigger($tenantId, 'asset.allocation_ack_request', $variables + [
                    'message' => 'Please acknowledge receipt of asset '.$asset->asset_code.'.',
                ], [
                    'user_ids' => [$recipientId],
                ]);
            }
        } catch (\Throwable) {
            // Notification failures must never block an allocation.
        }
    }

    protected function triggerAckReminder(string $tenantId, AssetAllocation $allocation): void
    {
        if (! $allocation->recipient_user_id) {
            return;
        }
        $asset = $allocation->asset;
        $variables = [
            'asset_name' => $asset?->name_en,
            'asset_code' => $asset?->asset_code,
            'allocation_type' => AssetAllocation::ALLOCATION_TYPES[$allocation->allocation_type] ?? $allocation->allocation_type,
            'location_or_person' => $this->assetAllocationPlace($allocation),
            'allocation_date' => $allocation->allocation_date?->toDateString(),
            'acknowledgement_reminder_count' => $allocation->acknowledgement_reminder_count,
            'message' => 'Reminder: please acknowledge receipt of asset '.($asset?->asset_code ?? '').'.',
            'school_name' => $this->schoolCodeForTenant($tenantId),
        ];

        try {
            app(NotificationEngine::class)->trigger($tenantId, 'asset.allocation_ack_reminder', $variables, [
                'user_ids' => [$allocation->recipient_user_id],
            ]);
        } catch (\Throwable) {
            // Notification failures must never block a reminder.
        }
    }

    protected function allocationRelations(): array
    {
        return [
            'asset:id,asset_code,category_asset_code,name_en,name_bn,category_id,department_id,status,location,serial_number,model_number,purchase_price,current_book_value',
            'asset.category:id,name_en,code',
            'asset.department:id,name_en,code',
            'department:id,name_en,code',
            'recipient:id,name_en,name_bn,email',
            'allocatedBy:id,name_en,name_bn,email',
            'acknowledgedBy:id,name_en,name_bn,email',
            'returnRequest',
            'returnRequest.returnedBy:id,name_en,name_bn,email',
        ];
    }

    protected function payload(AssetAllocation $allocation, bool $detail = false): array
    {
        $allocation->loadMissing($this->allocationRelations());
        $asset = $allocation->asset;
        $returnRequest = $allocation->returnRequest;
        $start = $allocation->allocation_date ? Carbon::parse($allocation->allocation_date) : null;
        $end = $returnRequest?->return_date
            ? Carbon::parse($returnRequest->return_date)
            : ($allocation->returned_at ? Carbon::parse($allocation->returned_at) : now());
        $durationDays = $start ? max(0, (int) $start->diffInDays($end)) : null;
        $isOverdue = $allocation->status === AssetAllocation::STATUS_ACTIVE
            && $allocation->expected_return_date !== null
            && $allocation->expected_return_date->toDateString() < now()->toDateString();

        $data = [
            'id' => $allocation->id,
            'asset_id' => $allocation->asset_id,
            'asset' => $asset ? [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'category_asset_code' => $asset->category_asset_code,
                'name_en' => $asset->name_en,
                'name_bn' => $asset->name_bn,
                'status' => $asset->status,
                'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                'location' => $asset->location,
                'serial_number' => $asset->serial_number,
                'model_number' => $asset->model_number,
                'category' => $asset->category ? [
                    'id' => $asset->category->id,
                    'name_en' => $asset->category->name_en,
                    'code' => $asset->category->code,
                ] : null,
            ] : null,
            'allocation_type' => $allocation->allocation_type,
            'allocation_type_label' => AssetAllocation::ALLOCATION_TYPES[$allocation->allocation_type] ?? $allocation->allocation_type,
            'location_type' => $allocation->location_type,
            'location_type_label' => $allocation->location_type
                ? (AssetAllocation::LOCATION_TYPES[$allocation->location_type] ?? $allocation->location_type)
                : null,
            'location_name' => $allocation->location_name,
            'location_floor' => $allocation->location_floor,
            'map_position_x' => $allocation->map_position_x !== null ? (float) $allocation->map_position_x : null,
            'map_position_y' => $allocation->map_position_y !== null ? (float) $allocation->map_position_y : null,
            'person_type' => $allocation->person_type,
            'person_type_label' => $allocation->person_type
                ? (AssetAllocation::PERSON_TYPES[$allocation->person_type] ?? $allocation->person_type)
                : null,
            'person_id' => $allocation->person_id,
            'person_name' => $allocation->person_name,
            'department_id' => $allocation->department_id,
            'department' => $allocation->department ? [
                'id' => $allocation->department->id,
                'name_en' => $allocation->department->name_en,
                'code' => $allocation->department->code,
            ] : null,
            'recipient_user_id' => $allocation->recipient_user_id,
            'recipient_name' => $allocation->recipient_name,
            'location_or_person' => $this->assetAllocationPlace($allocation),
            'allocation_date' => $allocation->allocation_date?->toDateString(),
            'expected_return_date' => $allocation->expected_return_date?->toDateString(),
            'purpose' => $allocation->purpose,
            'condition_at_allocation' => $allocation->condition_at_allocation,
            'condition_at_allocation_label' => AssetAllocation::CONDITIONS[$allocation->condition_at_allocation] ?? $allocation->condition_at_allocation,
            'condition_photos' => $allocation->condition_photos ?? [],
            'allocated_by' => $allocation->allocated_by,
            'allocated_by_name' => $this->assetUserName($allocation->allocatedBy) ?? $allocation->allocated_by,
            'acknowledgement_required' => (bool) $allocation->acknowledgement_required,
            'acknowledgement_status' => $allocation->acknowledgement_status,
            'acknowledgement_status_label' => AssetAllocation::ACKNOWLEDGEMENT_STATUSES[$allocation->acknowledgement_status] ?? $allocation->acknowledgement_status,
            'acknowledged_at' => $allocation->acknowledged_at?->toIso8601String(),
            'acknowledged_by' => $allocation->acknowledged_by,
            'acknowledged_by_name' => $this->assetUserName($allocation->acknowledgedBy),
            'acknowledgement_method' => $allocation->acknowledgement_method,
            'acknowledgement_signature' => $allocation->acknowledgement_signature,
            'confirmed_condition' => $allocation->confirmed_condition,
            'confirmed_condition_label' => $allocation->confirmed_condition
                ? (AssetAllocation::CONDITIONS[$allocation->confirmed_condition] ?? $allocation->confirmed_condition)
                : null,
            'acknowledgement_notes' => $allocation->acknowledgement_notes,
            'acknowledgement_reminder_count' => (int) $allocation->acknowledgement_reminder_count,
            'last_ack_reminder_at' => $allocation->last_ack_reminder_at?->toIso8601String(),
            'status' => $allocation->status,
            'status_label' => AssetAllocation::STATUSES[$allocation->status] ?? $allocation->status,
            'returned_at' => $allocation->returned_at?->toIso8601String(),
            'duration_days' => $durationDays,
            'is_overdue' => $isOverdue,
            'notes' => $allocation->notes,
            'created_at' => $allocation->created_at?->toIso8601String(),
            'updated_at' => $allocation->updated_at?->toIso8601String(),
        ];

        if ($detail) {
            $data['acknowledge_url'] = '/api/asset-management/allocations/'.$allocation->id.'/acknowledge';
            $data['handover_form_url'] = '/api/asset-management/allocations/'.$allocation->id.'/handover-form';
            $data['return_request'] = $this->returnSummary($returnRequest);
        }

        return $data;
    }

    protected function returnSummary(?AssetReturnRequest $return): ?array
    {
        if (! $return) {
            return null;
        }

        return [
            'id' => $return->id,
            'return_number' => $return->return_number,
            'return_date' => $return->return_date?->toDateString(),
            'condition_at_return' => $return->condition_at_return,
            'condition_at_return_label' => AssetReturnRequest::RETURN_CONDITIONS[$return->condition_at_return] ?? $return->condition_at_return,
            'damage_assessment' => $return->damage_assessment,
            'damage_assessment_label' => $return->damage_assessment
                ? (AssetReturnRequest::DAMAGE_ASSESSMENTS[$return->damage_assessment] ?? $return->damage_assessment)
                : null,
            'damage_charge' => round((float) $return->damage_charge, 2),
            'charge_process_type' => $return->charge_process_type,
            'charge_process_status' => $return->charge_process_status,
            'post_return_status' => $return->post_return_status,
            'maintenance_required' => (bool) $return->maintenance_required,
        ];
    }

    protected function historyRow(AssetAllocation $allocation): array
    {
        $allocation->loadMissing($this->allocationRelations());
        $return = $allocation->returnRequest;
        $start = $allocation->allocation_date ? Carbon::parse($allocation->allocation_date) : null;
        $end = $return?->return_date
            ? Carbon::parse($return->return_date)
            : ($allocation->returned_at ? Carbon::parse($allocation->returned_at) : null);
        $duration = $start ? max(0, (int) $start->diffInDays($end ?? now())) : null;
        $notes = [];
        if ($allocation->notes) {
            $notes[] = $allocation->notes;
        }
        if ($return?->notes) {
            $notes[] = 'Return: '.$return->notes;
        }

        return [
            'id' => $allocation->id,
            'asset_id' => $allocation->asset_id,
            'allocation_date' => $allocation->allocation_date?->toDateString(),
            'return_date' => $end?->toDateString(),
            'duration_days' => $duration,
            'allocation_type' => $allocation->allocation_type,
            'allocation_type_label' => AssetAllocation::ALLOCATION_TYPES[$allocation->allocation_type] ?? $allocation->allocation_type,
            'location_or_person' => $this->assetAllocationPlace($allocation),
            'purpose' => $allocation->purpose,
            'condition_in' => $allocation->condition_at_allocation,
            'condition_in_label' => AssetAllocation::CONDITIONS[$allocation->condition_at_allocation] ?? $allocation->condition_at_allocation,
            'condition_out' => $return?->condition_at_return,
            'condition_out_label' => $return
                ? (AssetReturnRequest::RETURN_CONDITIONS[$return->condition_at_return] ?? $return->condition_at_return)
                : null,
            'allocated_by' => $allocation->allocated_by,
            'allocated_by_name' => $this->assetUserName($allocation->allocatedBy) ?? $allocation->allocated_by,
            'returned_by' => $return?->returned_by,
            'returned_by_name' => $return
                ? ($return->returned_by_name ?? $this->assetUserName($return->returnedBy))
                : null,
            'notes' => $notes === [] ? null : implode(' | ', $notes),
            'status' => $allocation->status,
            'status_label' => AssetAllocation::STATUSES[$allocation->status] ?? $allocation->status,
        ];
    }

    protected function reportAssetRow(AssetAllocation $allocation): array
    {
        $asset = $allocation->asset;

        return [
            'allocation_id' => $allocation->id,
            'asset_id' => $allocation->asset_id,
            'asset_code' => $asset?->asset_code,
            'name_en' => $asset?->name_en,
            'category' => $asset?->category?->name_en,
            'location_or_person' => $this->assetAllocationPlace($allocation),
            'allocation_date' => $allocation->allocation_date?->toDateString(),
            'expected_return_date' => $allocation->expected_return_date?->toDateString(),
            'condition_at_allocation' => $allocation->condition_at_allocation,
            'acknowledgement_status' => $allocation->acknowledgement_status,
        ];
    }

    protected function assetSummary(Asset $asset): array
    {
        return [
            'id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'category_asset_code' => $asset->category_asset_code,
            'asset_tag_number' => $asset->asset_tag_number,
            'name_en' => $asset->name_en,
            'name_bn' => $asset->name_bn,
            'status' => $asset->status,
            'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
            'location' => $asset->location,
            'serial_number' => $asset->serial_number,
            'model_number' => $asset->model_number,
            'barcode_value' => $asset->barcode_value,
            'qr_code_value' => $asset->qr_code_value,
        ];
    }

    protected function findAssetByScanCode(string $tenantId, string $code): Asset
    {
        $asset = Asset::where('tenant_id', $tenantId)
            ->where(function ($q) use ($code) {
                $q->where('asset_code', $code)
                    ->orWhere('category_asset_code', $code)
                    ->orWhere('asset_tag_number', $code)
                    ->orWhere('barcode_value', $code)
                    ->orWhere('qr_code_value', $code);
            })
            ->first();
        if (! $asset) {
            $asset = Asset::where('tenant_id', $tenantId)
                ->where(function ($q) use ($code) {
                    $q->where('asset_code', 'ilike', '%'.$code.'%')
                        ->orWhere('category_asset_code', 'ilike', '%'.$code.'%')
                        ->orWhere('barcode_value', 'ilike', '%'.$code.'%');
                })
                ->first();
        }
        if (! $asset) {
            $this->fail('code', 'No asset found for the scanned code.');
        }

        return $asset;
    }

    protected function handoverFormHtml(AssetAllocation $allocation, array $data): string
    {
        $e = static fn ($value) => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $asset = $data['asset'] ?? [];
        $rows = [
            'Asset' => ($asset['name_en'] ?? '').' ('.($asset['asset_code'] ?? '').')',
            'Allocation Type' => $data['allocation_type_label'] ?? '',
            'Location / Person' => $data['location_or_person'] ?? '',
            'Department' => $data['department']['name_en'] ?? '',
            'Allocation Date' => $data['allocation_date'] ?? '',
            'Expected Return Date' => $data['expected_return_date'] ?? 'N/A',
            'Purpose / Reason' => $data['purpose'] ?? '',
            'Condition at Allocation' => $data['condition_at_allocation_label'] ?? '',
            'Allocated By' => $data['allocated_by_name'] ?? '',
            'Acknowledgement Required' => $data['acknowledgement_required'] ? 'Yes' : 'No',
            'Acknowledgement Status' => $data['acknowledgement_status_label'] ?? '',
            'Confirmed Condition' => $data['confirmed_condition_label'] ?? 'Pending',
        ];
        $tableRows = '';
        foreach ($rows as $label => $value) {
            $tableRows .= '<tr><th style="text-align:left;border:1px solid #999;padding:6px;width:32%">'.$e($label).'</th>'
                .'<td style="border:1px solid #999;padding:6px">'.$e($value).'</td></tr>';
        }
        $ackSection = '';
        if ($data['acknowledgement_required']) {
            $ackSection = '<p><strong>Acknowledgement Method:</strong> '.$e($data['acknowledgement_method'] ?? 'Pending')
                .' &nbsp; <strong>Acknowledged At:</strong> '.$e($data['acknowledged_at'] ?? 'Pending')
                .'</p>'
                .'<p><strong>Confirmed Condition:</strong> '.$e($data['confirmed_condition_label'] ?? 'Pending').'</p>'
                .'<p><strong>Recipient Signature:</strong> ____________________ &nbsp; <strong>Date:</strong> ____________</p>';
        } else {
            $ackSection = '<p><strong>Acknowledgement:</strong> Not required</p>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Physical Handover Form</title></head><body style="font-family:Arial,sans-serif;font-size:13px;color:#111">'
            .'<h2 style="margin-bottom:4px">Physical Asset Handover Form</h2>'
            .'<p style="margin-top:0">Generated at '.$e($data['created_at'] ?? now()->toIso8601String()).'</p>'
            .'<table style="border-collapse:collapse;width:100%">'.$tableRows.'</table>'
            .'<h3>Recipient Acknowledgement</h3>'
            .'<p>I confirm that I have received the above asset and verified its condition.</p>'
            .$ackSection
            .'<table style="width:100%;margin-top:36px"><tr>'
            .'<td>__________________________<br>Allocated By: '.$e($data['allocated_by_name'] ?? '').'</td>'
            .'<td>__________________________<br>Recipient: '.$e($data['recipient_name'] ?? $data['location_or_person'] ?? '').'</td>'
            .'</tr></table></body></html>';
    }
}
