<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetMaintenanceRequest;
use App\Models\AssetMaintenanceSchedule;
use App\Models\AssetMaintenanceUpdate;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Asset\Concerns\AssetHelpers;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssetMaintenanceScheduleService
{
    use AssetHelpers;

    public const DEFAULT_TEMPLATES = [
        'computers' => [
            'label' => 'Computers',
            'tasks' => [
                [
                    'template_key' => 'computers_monthly_dust_clean',
                    'task_name' => 'Dust Clean',
                    'description' => 'Monthly dust cleaning of computer, monitor, keyboard and vents.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_MONTHLY,
                    'day_of_month' => 1,
                    'estimated_duration_hours' => 1,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 0,
                    'checklist' => ['Clean CPU cabinet and vents', 'Clean monitor and keyboard', 'Check cable dust buildup'],
                    'tools_required' => ['Air blower', 'Cleaning cloth', 'Brush'],
                ],
                [
                    'template_key' => 'computers_monthly_software_update',
                    'task_name' => 'Software Update',
                    'description' => 'Monthly operating system, antivirus and driver updates.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_MONTHLY,
                    'day_of_month' => 1,
                    'estimated_duration_hours' => 1,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 0,
                    'checklist' => ['Install OS updates', 'Update antivirus definitions', 'Check device drivers'],
                    'tools_required' => ['Computer', 'Internet connection'],
                ],
                [
                    'template_key' => 'computers_quarterly_hardware_check',
                    'task_name' => 'Hardware Check',
                    'description' => 'Quarterly hardware inspection for computers.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_QUARTERLY,
                    'estimated_duration_hours' => 2,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 0,
                    'checklist' => ['Check RAM, HDD/SSD and power supply', 'Inspect cables and ports', 'Verify cooling fan operation'],
                    'tools_required' => ['Screwdriver set', 'Diagnostic software'],
                ],
                [
                    'template_key' => 'computers_annual_full_service',
                    'task_name' => 'Full Service',
                    'description' => 'Annual full service and deep diagnostics for computers.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_ANNUAL,
                    'estimated_duration_hours' => 4,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 2000,
                    'checklist' => ['Deep clean internal components', 'Apply thermal paste if needed', 'Run full diagnostics'],
                    'tools_required' => ['Service kit', 'Thermal paste'],
                ],
            ],
        ],
        'vehicles' => [
            'label' => 'Vehicles',
            'tasks' => [
                [
                    'template_key' => 'vehicles_monthly_oil_level',
                    'task_name' => 'Oil Level',
                    'description' => 'Monthly vehicle engine oil level check.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_MONTHLY,
                    'day_of_month' => 1,
                    'estimated_duration_hours' => 0.5,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 0,
                    'checklist' => ['Check engine oil level', 'Top up oil if required', 'Check for visible leaks'],
                    'tools_required' => ['Dipstick', 'Engine oil'],
                ],
                [
                    'template_key' => 'vehicles_monthly_tyre_pressure',
                    'task_name' => 'Tyre Pressure',
                    'description' => 'Monthly tyre pressure and tread inspection.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_MONTHLY,
                    'day_of_month' => 1,
                    'estimated_duration_hours' => 0.5,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 0,
                    'checklist' => ['Check tyre pressure', 'Inspect tyre tread', 'Check spare tyre'],
                    'tools_required' => ['Tyre pressure gauge'],
                ],
                [
                    'template_key' => 'vehicles_usage_oil_change',
                    'task_name' => 'Oil Change',
                    'description' => 'Engine oil and filter change after every 5,000 km.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_USAGE_BASED,
                    'usage_metric' => AssetMaintenanceSchedule::USAGE_KM,
                    'usage_interval' => 5000,
                    'estimated_duration_hours' => 1.5,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 3000,
                    'checklist' => ['Drain old engine oil', 'Replace oil filter', 'Fill new engine oil'],
                    'tools_required' => ['Oil filter wrench', 'Oil pan', 'New engine oil'],
                ],
                [
                    'template_key' => 'vehicles_annual_full_service',
                    'task_name' => 'Full Service',
                    'description' => 'Annual vehicle full service.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_ANNUAL,
                    'estimated_duration_hours' => 4,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 6000,
                    'checklist' => ['Engine service', 'Brake inspection', 'Battery and electrical check'],
                    'tools_required' => ['Service kit'],
                ],
                [
                    'template_key' => 'vehicles_annual_fitness_check',
                    'task_name' => 'Fitness Check',
                    'description' => 'Annual vehicle fitness and document check.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_ANNUAL,
                    'estimated_duration_hours' => 1,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 1500,
                    'checklist' => ['Check fitness documents', 'Check lights and horn', 'Check emission'],
                    'tools_required' => ['Inspection checklist'],
                ],
            ],
        ],
        'ac_cooler' => [
            'label' => 'AC/Cooler',
            'tasks' => [
                [
                    'template_key' => 'ac_cooler_monthly_filter_clean',
                    'task_name' => 'Filter Clean',
                    'description' => 'Monthly AC/cooler filter cleaning.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_MONTHLY,
                    'day_of_month' => 1,
                    'estimated_duration_hours' => 0.5,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 0,
                    'checklist' => ['Remove and clean air filter', 'Check water drainage', 'Check cooling airflow'],
                    'tools_required' => ['Filter brush', 'Cleaning cloth'],
                ],
                [
                    'template_key' => 'ac_cooler_annual_full_service',
                    'task_name' => 'Full Service',
                    'description' => 'Annual AC/cooler full service.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_ANNUAL,
                    'estimated_duration_hours' => 2,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 2500,
                    'checklist' => ['Check gas pressure', 'Clean condenser/evaporator coil', 'Check electrical connections'],
                    'tools_required' => ['Pressure gauge', 'Coil cleaner', 'Multimeter'],
                ],
            ],
        ],
        'generator' => [
            'label' => 'Generator',
            'tasks' => [
                [
                    'template_key' => 'generator_weekly_test_run',
                    'task_name' => 'Test Run',
                    'description' => 'Weekly generator test run.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_WEEKLY,
                    'day_of_week' => 1,
                    'estimated_duration_hours' => 0.5,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 0,
                    'checklist' => ['Start generator', 'Run for 15 minutes', 'Check fuel and coolant leaks', 'Record readings'],
                    'tools_required' => ['Logbook'],
                ],
                [
                    'template_key' => 'generator_monthly_oil_check',
                    'task_name' => 'Oil Check',
                    'description' => 'Monthly generator oil and coolant check.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_MONTHLY,
                    'day_of_month' => 1,
                    'estimated_duration_hours' => 0.5,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 0,
                    'checklist' => ['Check engine oil level', 'Check coolant level', 'Inspect belts and hoses'],
                    'tools_required' => ['Engine oil', 'Funnel'],
                ],
                [
                    'template_key' => 'generator_annual_full_service',
                    'task_name' => 'Full Service',
                    'description' => 'Annual generator full service and load test.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_ANNUAL,
                    'estimated_duration_hours' => 4,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
                    'estimated_cost' => 5000,
                    'checklist' => ['Replace engine oil and filter', 'Check alternator and battery', 'Perform load test'],
                    'tools_required' => ['Service kit', 'Load tester'],
                ],
            ],
        ],
        'lift' => [
            'label' => 'Lift',
            'tasks' => [
                [
                    'template_key' => 'lift_monthly_safety_check',
                    'task_name' => 'Safety Check',
                    'description' => 'Monthly lift safety inspection.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_MONTHLY,
                    'day_of_month' => 1,
                    'estimated_duration_hours' => 1,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_CRITICAL,
                    'estimated_cost' => 0,
                    'checklist' => ['Check alarm and intercom', 'Check door safety sensor', 'Test emergency brake'],
                    'tools_required' => ['Inspection checklist'],
                ],
                [
                    'template_key' => 'lift_annual_official_inspection',
                    'task_name' => 'Official Inspection',
                    'description' => 'Annual official lift inspection and certificate renewal.',
                    'frequency' => AssetMaintenanceSchedule::FREQUENCY_ANNUAL,
                    'estimated_duration_hours' => 4,
                    'priority' => AssetMaintenanceSchedule::PRIORITY_CRITICAL,
                    'estimated_cost' => 10000,
                    'service_interruption' => true,
                    'checklist' => ['Schedule official inspection', 'Inspect mechanical and electrical safety', 'Renew compliance certificate'],
                    'tools_required' => ['Inspection agency', 'Checklist'],
                ],
            ],
        ],
    ];

    public function meta(string $tenantId): array
    {
        $base = AssetMaintenanceSchedule::where('tenant_id', $tenantId);
        $counts = (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'feature' => 'Asset Preventive Maintenance Schedule',
            'frequencies' => $this->keyOptions(AssetMaintenanceSchedule::FREQUENCIES),
            'assignment_types' => $this->keyOptions(AssetMaintenanceSchedule::ASSIGNMENT_TYPES),
            'priorities' => $this->keyOptions(AssetMaintenanceSchedule::PRIORITIES),
            'usage_metrics' => $this->keyOptions(AssetMaintenanceSchedule::USAGE_METRICS),
            'statuses' => $this->keyOptions(AssetMaintenanceSchedule::STATUSES),
            'default_templates' => $this->defaultTemplateList(),
            'stats' => [
                'total' => (int) (clone $base)->count(),
                'active' => (int) ($counts[AssetMaintenanceSchedule::STATUS_ACTIVE] ?? 0),
                'paused' => (int) ($counts[AssetMaintenanceSchedule::STATUS_PAUSED] ?? 0),
                'today_due' => (int) (clone $base)->where('status', AssetMaintenanceSchedule::STATUS_ACTIVE)->whereDate('next_due_date', now()->toDateString())->count(),
                'overdue' => (int) (clone $base)->where('status', AssetMaintenanceSchedule::STATUS_ACTIVE)->whereDate('next_due_date', '<', now()->toDateString())->count(),
            ],
        ];
    }

    public function defaultTemplateList(): array
    {
        $rows = [];
        foreach (self::DEFAULT_TEMPLATES as $key => $group) {
            foreach ($group['tasks'] as $task) {
                $rows[] = [
                    'template_category' => $key,
                    'template_category_label' => $group['label'],
                ] + $task;
            }
        }

        return $rows;
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetMaintenanceSchedule::where('tenant_id', $tenantId)
            ->with(['asset:id,asset_code,name_en,location,status,purchase_date,purchase_price,current_book_value', 'asset.category:id,name_en,code', 'category:id,name_en,code', 'assignedUser:id,name_en,username,email', 'assignedVendor:id,code,name']);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('task_name', 'ilike', "%{$search}%")
                    ->orWhere('description', 'ilike', "%{$search}%")
                    ->orWhere('schedule_number', 'ilike', "%{$search}%")
                    ->orWhere('assigned_name', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search) {
                        $assetQuery->where('name_en', 'ilike', "%{$search}%")
                            ->orWhere('asset_code', 'ilike', "%{$search}%");
                    });
            });
        }
        foreach (['frequency', 'priority', 'status', 'assignment_type', 'asset_id', 'category_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, (string) $filters[$field]);
            }
        }
        $dueFilter = $filters['due_filter'] ?? null;
        if ($dueFilter === 'today') {
            $query->whereDate('next_due_date', now()->toDateString());
        } elseif ($dueFilter === 'overdue') {
            $query->whereDate('next_due_date', '<', now()->toDateString());
        } elseif ($dueFilter === 'week') {
            $query->whereDate('next_due_date', '>=', now()->toDateString())->whereDate('next_due_date', '<=', now()->addDays(7)->toDateString());
        } elseif ($dueFilter === 'month') {
            $query->whereDate('next_due_date', '>=', now()->toDateString())->whereDate('next_due_date', '<=', now()->endOfMonth()->toDateString());
        }

        $paginator = $query->orderByRaw("CASE WHEN next_due_date IS NULL THEN 1 ELSE 0 END")
            ->orderBy('next_due_date')
            ->orderBy('priority')
            ->paginate($perPage);

        $paginator->getCollection()->transform(fn (AssetMaintenanceSchedule $schedule) => $this->payload($schedule));

        return $paginator;
    }

    public function create(string $tenantId, array $data, User $actor): array
    {
        $asset = $this->findAsset($tenantId, (string) ($data['asset_id'] ?? ''));
        $prepared = $this->prepareScheduleData($tenantId, $data, $actor);

        $schedule = DB::transaction(function () use ($tenantId, $asset, $prepared, $actor) {
            $this->lockTenant($tenantId);
            $schedule = AssetMaintenanceSchedule::create([
                'tenant_id' => $tenantId,
                'asset_id' => $asset->id,
                'category_id' => $asset->category_id,
                'schedule_number' => $this->nextMaintenanceScheduleNumber($tenantId),
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ] + $prepared);

            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_schedule_created', 'asset_maintenance_schedule', $schedule->id, null, [
                'asset_id' => $asset->id,
                'schedule_number' => $schedule->schedule_number,
                'task_name' => $schedule->task_name,
                'frequency' => $schedule->frequency,
                'next_due_date' => $schedule->next_due_date?->toDateString(),
                'priority' => $schedule->priority,
            ]);

            return $schedule;
        });

        $schedule->load(['asset.category', 'category', 'assignedUser', 'assignedVendor']);

        return $this->payload($schedule) + ['next_work_order_preview' => $this->scheduleDueLabel($schedule)];
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $schedule = $this->findAssetMaintenanceSchedule($tenantId, $id);
        $old = $schedule->only(['task_name', 'frequency', 'priority', 'status', 'next_due_date', 'assigned_name', 'estimated_cost']);
        $prepared = $this->prepareScheduleData($tenantId, $data, $actor, $schedule);
        $prepared['updated_by'] = $actor->id;

        DB::transaction(function () use ($tenantId, $schedule, $prepared, $actor, $old) {
            $this->lockTenant($tenantId);
            $schedule->update($prepared);
            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_schedule_updated', 'asset_maintenance_schedule', $schedule->id, $old, [
                'task_name' => $schedule->task_name,
                'frequency' => $schedule->frequency,
                'priority' => $schedule->priority,
                'status' => $schedule->status,
                'next_due_date' => $schedule->next_due_date?->toDateString(),
                'assigned_name' => $schedule->assigned_name,
                'estimated_cost' => $schedule->estimated_cost,
            ]);
        });

        $schedule->refresh()->load(['asset.category', 'category', 'assignedUser', 'assignedVendor']);

        return $this->payload($schedule);
    }

    public function show(string $tenantId, string $id): array
    {
        $schedule = $this->findAssetMaintenanceSchedule($tenantId, $id);
        $schedule->load([
            'asset.category:id,name_en,code',
            'category:id,name_en,code',
            'assignedUser:id,name_en,username,email',
            'assignedVendor:id,code,name,phone,email',
            'workOrders' => fn ($q) => $q->orderByDesc('request_date')->limit(50),
            'certificates' => fn ($q) => $q->orderByDesc('issued_date')->limit(50),
        ]);

        return $this->payload($schedule) + [
            'work_orders' => $schedule->workOrders->map(fn (AssetMaintenanceRequest $r) => [
                'id' => $r->id,
                'request_number' => $r->request_number,
                'status' => $r->status,
                'status_label' => AssetMaintenanceRequest::STATUSES[$r->status] ?? $r->status,
                'request_date' => $r->request_date?->toDateString(),
                'assigned_name' => $r->assigned_name,
                'completed_at' => $r->completed_at?->toIso8601String(),
            ])->values()->all(),
            'certificates' => $schedule->certificates->map(fn ($c) => [
                'id' => $c->id,
                'certificate_number' => $c->certificate_number,
                'certificate_type' => $c->certificate_type,
                'certificate_type_label' => \App\Models\AssetMaintenanceCertificate::TYPES[$c->certificate_type] ?? $c->certificate_type,
                'issued_date' => $c->issued_date?->toDateString(),
                'expiry_date' => $c->expiry_date?->toDateString(),
            ])->values()->all(),
        ];
    }

    public function applyDefaults(string $tenantId, array $data, User $actor): array
    {
        $explicitCategory = $data['template_category'] ?? null;
        if ($explicitCategory !== null && ! isset(self::DEFAULT_TEMPLATES[$explicitCategory])) {
            $this->fail('template_category', 'Template category must be one of: '.implode(', ', array_keys(self::DEFAULT_TEMPLATES)).'.');
        }

        $assets = collect();
        if (! empty($data['asset_id'])) {
            $assets = collect([$this->findAsset($tenantId, (string) $data['asset_id'])]);
        } elseif (! empty($data['category_id'])) {
            $category = $this->findAssetCategory($tenantId, (string) $data['category_id']);
            $categoryIds = $this->categoryAndDescendantIds($tenantId, $category->id);
            $assets = Asset::where('tenant_id', $tenantId)->whereIn('category_id', $categoryIds)->orderBy('asset_code')->get();
        } else {
            $assets = Asset::where('tenant_id', $tenantId)->orderBy('asset_code')->get();
        }

        $created = 0;
        $skipped = 0;
        $createdSchedules = [];

        foreach ($assets as $asset) {
            $category = $asset->category_id ? AssetCategory::where('tenant_id', $tenantId)->find($asset->category_id) : null;
            $templateKey = $explicitCategory ?? ($category ? $this->templateCategoryKey($category) : null);
            if (! $templateKey || ! isset(self::DEFAULT_TEMPLATES[$templateKey])) {
                continue;
            }

            foreach (self::DEFAULT_TEMPLATES[$templateKey]['tasks'] as $task) {
                $exists = AssetMaintenanceSchedule::where('tenant_id', $tenantId)
                    ->where('asset_id', $asset->id)
                    ->where('task_name', $task['task_name'])
                    ->where('frequency', $task['frequency'])
                    ->exists();
                if ($exists) {
                    $skipped++;
                    continue;
                }

                $payload = $this->prepareScheduleData($tenantId, array_merge($task, [
                    'asset_id' => $asset->id,
                    'assignment_type' => $task['assignment_type'] ?? AssetMaintenanceSchedule::ASSIGNMENT_INTERNAL,
                    'assigned_user_id' => $task['assigned_user_id'] ?? null,
                    'assigned_vendor_id' => $task['assigned_vendor_id'] ?? null,
                    'assigned_name' => $task['assigned_name'] ?? null,
                ]), $actor, null, true);

                $schedule = DB::transaction(function () use ($tenantId, $asset, $payload, $actor) {
                    $this->lockTenant($tenantId);
                    $schedule = AssetMaintenanceSchedule::create([
                        'tenant_id' => $tenantId,
                        'asset_id' => $asset->id,
                        'category_id' => $asset->category_id,
                        'schedule_number' => $this->nextMaintenanceScheduleNumber($tenantId),
                        'created_by' => $actor->id,
                        'updated_by' => $actor->id,
                    ] + $payload);

                    $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_schedule_created', 'asset_maintenance_schedule', $schedule->id, null, [
                        'asset_id' => $asset->id,
                        'schedule_number' => $schedule->schedule_number,
                        'task_name' => $schedule->task_name,
                        'frequency' => $schedule->frequency,
                        'template_category' => $payload['template_category'] ?? null,
                    ]);

                    return $schedule;
                });

                $created++;
                $createdSchedules[] = [
                    'id' => $schedule->id,
                    'schedule_number' => $schedule->schedule_number,
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'task_name' => $schedule->task_name,
                    'frequency' => $schedule->frequency,
                    'next_due_date' => $schedule->next_due_date?->toDateString(),
                ];
            }
        }

        $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_schedule_defaults_applied', 'asset_maintenance_schedule', null, null, [
            'template_category' => $explicitCategory,
            'created_count' => $created,
            'skipped_count' => $skipped,
        ]);

        return [
            'created_count' => $created,
            'skipped_count' => $skipped,
            'schedules' => $createdSchedules,
        ];
    }

    public function upcoming(string $tenantId): array
    {
        $today = now()->startOfDay();
        $todayStr = $today->toDateString();
        $weekEnd = $today->copy()->addDays(7)->toDateString();
        $monthEnd = $today->copy()->endOfMonth()->toDateString();

        $base = AssetMaintenanceSchedule::where('tenant_id', $tenantId)
            ->where('status', AssetMaintenanceSchedule::STATUS_ACTIVE)
            ->with(['asset:id,asset_code,name_en,location', 'asset.category:id,name_en,code', 'assignedUser:id,name_en,username', 'assignedVendor:id,code,name']);

        $overdue = (clone $base)->whereNotNull('next_due_date')->whereDate('next_due_date', '<', $todayStr)->orderBy('next_due_date')->get();
        $todayDue = (clone $base)->whereDate('next_due_date', $todayStr)->orderBy('priority')->get();
        $thisWeek = (clone $base)->whereNotNull('next_due_date')->whereDate('next_due_date', '>', $todayStr)->whereDate('next_due_date', '<=', $weekEnd)->orderBy('next_due_date')->get();
        $thisMonth = (clone $base)->whereNotNull('next_due_date')->whereDate('next_due_date', '>', $weekEnd)->whereDate('next_due_date', '<=', $monthEnd)->orderBy('next_due_date')->get();

        $map = fn ($rows) => $rows->map(fn (AssetMaintenanceSchedule $s) => $this->payload($s))->values()->all();

        return [
            'as_of' => now()->toIso8601String(),
            'today_due' => ['count' => $todayDue->count(), 'items' => $map($todayDue)],
            'this_week_due' => ['count' => $thisWeek->count(), 'items' => $map($thisWeek)],
            'this_month_due' => ['count' => $thisMonth->count(), 'items' => $map($thisMonth)],
            'overdue' => ['count' => $overdue->count(), 'items' => $map($overdue)],
            'totals' => [
                'today' => $todayDue->count(),
                'this_week' => $thisWeek->count(),
                'this_month' => $thisMonth->count(),
                'overdue' => $overdue->count(),
            ],
        ];
    }

    public function recordUsage(string $tenantId, string $id, array $data, User $actor): array
    {
        $schedule = $this->findAssetMaintenanceSchedule($tenantId, $id);
        if ($schedule->frequency !== AssetMaintenanceSchedule::FREQUENCY_USAGE_BASED) {
            $this->fail('frequency', 'Usage readings can only be recorded for usage-based schedules.');
        }
        $hasReading = array_key_exists('reading', $data) && $data['reading'] !== null && $data['reading'] !== '';
        $hasIncrement = array_key_exists('increment', $data) && $data['increment'] !== null && $data['increment'] !== '';
        if (! $hasReading && ! $hasIncrement) {
            $this->fail('reading', 'Provide either the current usage reading or a usage increment.');
        }

        $oldUsage = (float) $schedule->current_usage;
        $newUsage = $hasReading ? (float) $data['reading'] : $oldUsage + (float) $data['increment'];
        if ($newUsage < 0) {
            $this->fail('reading', 'Usage reading cannot be negative.');
        }

        $thresholdReached = $schedule->usage_interval !== null
            && (float) $schedule->usage_interval > 0
            && $newUsage >= (float) $schedule->usage_interval;
        $updates = [
            'current_usage' => round($newUsage, 2),
            'last_usage_recorded_at' => now(),
            'updated_by' => $actor->id,
        ];
        if ($thresholdReached && $schedule->next_due_date === null) {
            $updates['next_due_date'] = now()->toDateString();
        }

        DB::transaction(function () use ($tenantId, $schedule, $updates, $actor, $oldUsage, $newUsage, $thresholdReached) {
            $this->lockTenant($tenantId);
            $schedule->update($updates);
            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_usage_recorded', 'asset_maintenance_schedule', $schedule->id, [
                'current_usage' => $oldUsage,
            ], [
                'current_usage' => $newUsage,
                'usage_metric' => $schedule->usage_metric,
                'usage_interval' => $schedule->usage_interval !== null ? (float) $schedule->usage_interval : null,
                'threshold_reached' => $thresholdReached,
            ]);
        });

        $schedule->refresh()->load(['asset.category', 'category', 'assignedUser', 'assignedVendor']);

        return $this->payload($schedule) + [
            'threshold_reached' => $thresholdReached,
            'usage_remaining' => $schedule->usage_interval !== null
                ? round(max(0, (float) $schedule->usage_interval - (float) $schedule->current_usage), 2)
                : null,
        ];
    }

    public function processDueWorkOrders(string $tenantId, ?string $date = null): array
    {
        $today = $date ? Carbon::parse($date)->startOfDay() : now()->startOfDay();
        $todayStr = $today->toDateString();
        $summary = ['generated_count' => 0, 'skipped_count' => 0, 'items' => []];

        $scheduleIds = AssetMaintenanceSchedule::where('tenant_id', $tenantId)
            ->where('status', AssetMaintenanceSchedule::STATUS_ACTIVE)
            ->whereNotNull('next_due_date')
            ->whereDate('next_due_date', '<=', $todayStr)
            ->orderBy('next_due_date')
            ->pluck('id')
            ->all();

        foreach ($scheduleIds as $scheduleId) {
            $outcome = DB::transaction(function () use ($tenantId, $scheduleId, $today, $todayStr) {
                $this->lockTenant($tenantId);
                $schedule = AssetMaintenanceSchedule::where('tenant_id', $tenantId)->whereKey($scheduleId)->lockForUpdate()->first();
                if (! $schedule || $schedule->status !== AssetMaintenanceSchedule::STATUS_ACTIVE) {
                    return ['status' => 'skipped', 'reason' => 'Schedule is not active.'];
                }
                if (! $schedule->next_due_date || $schedule->next_due_date->toDateString() > $todayStr) {
                    return ['status' => 'skipped', 'reason' => 'Schedule is not due.'];
                }
                if ($schedule->due_processed_at !== null && $schedule->due_processed_at->toDateString() >= $schedule->next_due_date->toDateString()) {
                    return ['status' => 'skipped', 'reason' => 'Due date already processed.'];
                }
                $existing = AssetMaintenanceRequest::where('tenant_id', $tenantId)
                    ->where('schedule_id', $schedule->id)
                    ->whereIn('status', [
                        AssetMaintenanceRequest::STATUS_SUBMITTED,
                        AssetMaintenanceRequest::STATUS_ASSIGNED,
                        AssetMaintenanceRequest::STATUS_IN_PROGRESS,
                        AssetMaintenanceRequest::STATUS_PENDING_PARTS,
                    ])
                    ->exists();
                if ($existing) {
                    return ['status' => 'skipped', 'reason' => 'An open work order already exists for this schedule.'];
                }

                $asset = Asset::where('tenant_id', $tenantId)->find($schedule->asset_id);
                if (! $asset) {
                    return ['status' => 'skipped', 'reason' => 'Asset not found.'];
                }

                $urgency = $schedule->priority === AssetMaintenanceSchedule::PRIORITY_CRITICAL
                    ? AssetMaintenanceRequest::URGENCY_CRITICAL
                    : AssetMaintenanceRequest::URGENCY_NORMAL;
                $sla = $this->maintenanceSlaFor($urgency);
                $hasAssignment = $schedule->assigned_user_id !== null || $schedule->assigned_vendor_id !== null;
                $status = $hasAssignment ? AssetMaintenanceRequest::STATUS_ASSIGNED : AssetMaintenanceRequest::STATUS_SUBMITTED;
                $requestNumber = $this->nextMaintenanceRequestNumber($tenantId);
                $description = trim($schedule->task_name.($schedule->description ? ' - '.$schedule->description : ''));

                $request = AssetMaintenanceRequest::create([
                    'tenant_id' => $tenantId,
                    'asset_id' => $asset->id,
                    'schedule_id' => $schedule->id,
                    'request_number' => $requestNumber,
                    'request_type' => AssetMaintenanceRequest::REQUEST_TYPE_PREVENTIVE,
                    'source' => AssetMaintenanceRequest::SOURCE_PREVENTIVE_SCHEDULE,
                    'issue_type' => AssetMaintenanceRequest::ISSUE_PREVENTIVE,
                    'issue_description' => $description,
                    'urgency_level' => $urgency,
                    'priority' => $schedule->priority,
                    'status' => $status,
                    'request_date' => $todayStr,
                    'requested_at' => now(),
                    'requested_by' => null,
                    'requester_name' => 'Preventive Schedule',
                    'asset_location' => $asset->location,
                    'photos' => [],
                    'notes' => 'Auto-generated work order from preventive schedule '.$schedule->schedule_number,
                    'auto_created' => true,
                    'sla_hours' => $sla['hours'],
                    'sla_due_at' => $sla['due_at'],
                    'assignment_type' => $hasAssignment ? $schedule->assignment_type : null,
                    'assigned_user_id' => $schedule->assigned_user_id,
                    'assigned_vendor_id' => $schedule->assigned_vendor_id,
                    'assigned_name' => $schedule->assigned_name,
                    'assigned_at' => $hasAssignment ? now() : null,
                    'auto_assigned' => $hasAssignment,
                    'created_by' => null,
                    'updated_by' => null,
                ]);

                AssetMaintenanceUpdate::create([
                    'tenant_id' => $tenantId,
                    'request_id' => $request->id,
                    'update_type' => AssetMaintenanceUpdate::TYPE_STATUS_CHANGE,
                    'from_status' => null,
                    'to_status' => $status,
                    'comment' => 'Auto-generated from preventive schedule '.$schedule->schedule_number,
                    'created_by' => null,
                ]);

                $schedule->update([
                    'due_processed_at' => now(),
                    'last_work_order_id' => $request->id,
                    'updated_by' => null,
                ]);

                $this->assetLogAudit($tenantId, null, 'asset_maintenance_work_order_generated', 'asset_maintenance_request', $request->id, null, [
                    'asset_id' => $asset->id,
                    'schedule_id' => $schedule->id,
                    'request_number' => $requestNumber,
                    'due_date' => $schedule->next_due_date?->toDateString(),
                    'priority' => $schedule->priority,
                    'assigned_name' => $schedule->assigned_name,
                ]);

                $this->notifyScheduleDue($tenantId, $schedule, $asset, $request);

                return [
                    'status' => 'generated',
                    'request_id' => $request->id,
                    'request_number' => $request->request_number,
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'schedule_id' => $schedule->id,
                    'schedule_number' => $schedule->schedule_number,
                    'task_name' => $schedule->task_name,
                    'assigned_name' => $schedule->assigned_name,
                    'assignment_type' => $schedule->assignment_type,
                ];
            });

            if (($outcome['status'] ?? '') === 'generated') {
                $summary['generated_count']++;
                $summary['items'][] = $outcome;
            } else {
                $summary['skipped_count']++;
            }
        }

        return $summary;
    }

    public function processOverdueEscalations(string $tenantId, ?string $date = null): array
    {
        $todayStr = $date ? Carbon::parse($date)->toDateString() : now()->toDateString();
        $summary = ['escalated_count' => 0, 'items' => []];

        $scheduleIds = AssetMaintenanceSchedule::where('tenant_id', $tenantId)
            ->where('status', AssetMaintenanceSchedule::STATUS_ACTIVE)
            ->whereNotNull('next_due_date')
            ->whereDate('next_due_date', '<', $todayStr)
            ->whereNull('overdue_notified_at')
            ->pluck('id')
            ->all();

        foreach ($scheduleIds as $scheduleId) {
            $outcome = DB::transaction(function () use ($tenantId, $scheduleId, $todayStr) {
                $this->lockTenant($tenantId);
                $schedule = AssetMaintenanceSchedule::where('tenant_id', $tenantId)->whereKey($scheduleId)->lockForUpdate()->first();
                if (! $schedule || $schedule->status !== AssetMaintenanceSchedule::STATUS_ACTIVE || $schedule->overdue_notified_at !== null) {
                    return null;
                }
                if (! $schedule->next_due_date || $schedule->next_due_date->toDateString() >= $todayStr) {
                    return null;
                }
                $asset = Asset::where('tenant_id', $tenantId)->find($schedule->asset_id);
                if (! $asset) {
                    return null;
                }

                $schedule->update([
                    'overdue_notified_at' => now(),
                    'updated_by' => null,
                ]);

                $this->assetLogAudit($tenantId, null, 'asset_maintenance_schedule_escalated', 'asset_maintenance_schedule', $schedule->id, null, [
                    'asset_id' => $asset->id,
                    'schedule_number' => $schedule->schedule_number,
                    'task_name' => $schedule->task_name,
                    'due_date' => $schedule->next_due_date?->toDateString(),
                    'days_overdue' => max(1, (int) Carbon::parse($todayStr)->diffInDays($schedule->next_due_date->copy()->startOfDay(), true)),
                    'assigned_name' => $schedule->assigned_name,
                ]);

                $this->notifyScheduleOverdue($tenantId, $schedule, $asset);

                return [
                    'schedule_id' => $schedule->id,
                    'schedule_number' => $schedule->schedule_number,
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'task_name' => $schedule->task_name,
                    'due_date' => $schedule->next_due_date?->toDateString(),
                    'assigned_name' => $schedule->assigned_name,
                ];
            });

            if ($outcome !== null) {
                $summary['escalated_count']++;
                $summary['items'][] = $outcome;
            }
        }

        return $summary;
    }

    protected function prepareScheduleData(string $tenantId, array $data, User $actor, ?AssetMaintenanceSchedule $existing = null, bool $fromTemplate = false): array
    {
        $taskName = $this->assetCleanString($data['task_name'] ?? null) ?? $existing?->task_name;
        if ($taskName === null) {
            $this->fail('task_name', 'Task name is required.');
        }
        $frequency = $this->assetCleanString($data['frequency'] ?? null)
            ?? ($existing?->frequency ?? AssetMaintenanceSchedule::FREQUENCY_MONTHLY);
        if (! isset(AssetMaintenanceSchedule::FREQUENCIES[$frequency])) {
            $this->fail('frequency', 'Frequency is invalid.');
        }

        $priority = $this->assetCleanString($data['priority'] ?? null)
            ?? ($existing?->priority ?? AssetMaintenanceSchedule::PRIORITY_NORMAL);
        if (! isset(AssetMaintenanceSchedule::PRIORITIES[$priority])) {
            $this->fail('priority', 'Priority must be critical, normal or low.');
        }

        $assignmentType = $this->assetCleanString($data['assignment_type'] ?? null)
            ?? ($existing?->assignment_type)
            ?? AssetMaintenanceSchedule::ASSIGNMENT_INTERNAL;
        if (! isset(AssetMaintenanceSchedule::ASSIGNMENT_TYPES[$assignmentType])) {
            $this->fail('assignment_type', 'Assignment type must be internal_staff or external_vendor.');
        }

        $assignedUserId = $data['assigned_user_id'] ?? ($existing?->assigned_user_id);
        $assignedVendorId = $data['assigned_vendor_id'] ?? ($existing?->assigned_vendor_id);
        $assignedName = array_key_exists('assigned_name', $data)
            ? $this->assetCleanString($data['assigned_name'])
            : ($existing?->assigned_name);
        if ($assignmentType === AssetMaintenanceSchedule::ASSIGNMENT_INTERNAL) {
            $assignedVendorId = null;
            if ($assignedUserId) {
                if (! Str::isUuid((string) $assignedUserId)) {
                    $this->fail('assigned_user_id', 'Assigned staff is invalid.');
                }
                $user = User::where('tenant_id', $tenantId)->find($assignedUserId);
                if (! $user) {
                    $this->fail('assigned_user_id', 'Assigned staff not found.');
                }
                $assignedName = $this->assetUserName($user) ?? $assignedName;
            } elseif (! $fromTemplate) {
                $this->fail('assigned_user_id', 'Internal staff assignment requires an assigned user.');
            } else {
                $assignedUserId = null;
                $assignedName = $assignedName ?? 'Unassigned';
            }
        } else {
            $assignedUserId = null;
            if ($assignedVendorId) {
                if (! Str::isUuid((string) $assignedVendorId)) {
                    $this->fail('assigned_vendor_id', 'Assigned vendor is invalid.');
                }
                $vendor = Vendor::where('tenant_id', $tenantId)->find($assignedVendorId);
                if (! $vendor) {
                    $this->fail('assigned_vendor_id', 'Assigned vendor not found.');
                }
                $assignedName = $this->assetCleanString($vendor->name) ?? $assignedName;
            } elseif (! $fromTemplate) {
                $this->fail('assigned_vendor_id', 'External vendor assignment requires an assigned vendor.');
            } else {
                $assignedVendorId = null;
                $assignedName = $assignedName ?? 'Unassigned';
            }
        }

        $dayOfWeek = array_key_exists('day_of_week', $data) ? $data['day_of_week'] : ($existing?->day_of_week);
        $dayOfMonth = array_key_exists('day_of_month', $data) ? $data['day_of_month'] : ($existing?->day_of_month);
        $customIntervalDays = array_key_exists('custom_interval_days', $data) ? $data['custom_interval_days'] : ($existing?->custom_interval_days);
        $usageMetric = array_key_exists('usage_metric', $data) ? $data['usage_metric'] : ($existing?->usage_metric);
        $usageInterval = array_key_exists('usage_interval', $data) ? $data['usage_interval'] : ($existing?->usage_interval);

        if ($frequency === AssetMaintenanceSchedule::FREQUENCY_WEEKLY) {
            if ($dayOfWeek === null || (int) $dayOfWeek < 0 || (int) $dayOfWeek > 6) {
                $this->fail('day_of_week', 'Weekly frequency requires day_of_week between 0 (Sunday) and 6 (Saturday).');
            }
            $dayOfWeek = (int) $dayOfWeek;
        } else {
            $dayOfWeek = null;
        }
        if ($frequency === AssetMaintenanceSchedule::FREQUENCY_MONTHLY) {
            if ($dayOfMonth === null || (int) $dayOfMonth < 1 || (int) $dayOfMonth > 31) {
                $this->fail('day_of_month', 'Monthly frequency requires day_of_month between 1 and 31.');
            }
            $dayOfMonth = (int) $dayOfMonth;
        } else {
            $dayOfMonth = null;
        }
        if ($frequency === AssetMaintenanceSchedule::FREQUENCY_CUSTOM_INTERVAL) {
            if ($customIntervalDays === null || (int) $customIntervalDays < 1) {
                $this->fail('custom_interval_days', 'Custom interval requires at least 1 day.');
            }
            $customIntervalDays = (int) $customIntervalDays;
        } else {
            $customIntervalDays = null;
        }
        if ($frequency === AssetMaintenanceSchedule::FREQUENCY_USAGE_BASED) {
            if (! isset(AssetMaintenanceSchedule::USAGE_METRICS[(string) $usageMetric])) {
                $this->fail('usage_metric', 'Usage based frequency requires usage_metric km or hours.');
            }
            if ($usageInterval === null || (float) $usageInterval <= 0) {
                $this->fail('usage_interval', 'Usage based frequency requires a positive usage interval.');
            }
            $usageInterval = round((float) $usageInterval, 2);
        } else {
            $usageMetric = null;
            $usageInterval = null;
        }

        $duration = array_key_exists('estimated_duration_hours', $data) && $data['estimated_duration_hours'] !== null
            ? round((float) $data['estimated_duration_hours'], 2)
            : (float) ($existing?->estimated_duration_hours ?? 0.0);
        if ($duration < 0) {
            $this->fail('estimated_duration_hours', 'Estimated duration cannot be negative.');
        }
        $estimatedCost = array_key_exists('estimated_cost', $data) && $data['estimated_cost'] !== null
            ? round((float) $data['estimated_cost'], 2)
            : (float) ($existing?->estimated_cost ?? 0.0);
        if ($estimatedCost < 0) {
            $this->fail('estimated_cost', 'Estimated cost cannot be negative.');
        }

        $fieldBase = $existing ? [
            'task_name' => $existing->task_name,
            'description' => $existing->description,
            'frequency' => $existing->frequency,
            'day_of_week' => $existing->day_of_week,
            'day_of_month' => $existing->day_of_month,
            'custom_interval_days' => $existing->custom_interval_days,
            'usage_metric' => $existing->usage_metric,
            'usage_interval' => $existing->usage_interval,
            'estimated_duration_hours' => $existing->estimated_duration_hours,
            'assignment_type' => $existing->assignment_type,
            'assigned_user_id' => $existing->assigned_user_id,
            'assigned_vendor_id' => $existing->assigned_vendor_id,
            'assigned_name' => $existing->assigned_name,
            'estimated_cost' => $existing->estimated_cost,
            'checklist' => $existing->checklist ?? [],
            'tools_required' => $existing->tools_required ?? [],
            'priority' => $existing->priority,
            'service_interruption' => $existing->service_interruption,
            'interruption_details' => $existing->interruption_details,
            'next_due_date' => $existing->next_due_date?->toDateString(),
            'status' => $existing->status,
        ] : [
            'task_name' => $taskName,
            'description' => null,
            'frequency' => $frequency,
            'day_of_week' => null,
            'day_of_month' => null,
            'custom_interval_days' => null,
            'usage_metric' => null,
            'usage_interval' => null,
            'estimated_duration_hours' => 0,
            'assignment_type' => AssetMaintenanceSchedule::ASSIGNMENT_INTERNAL,
            'assigned_user_id' => null,
            'assigned_vendor_id' => null,
            'assigned_name' => null,
            'estimated_cost' => 0,
            'checklist' => [],
            'tools_required' => [],
            'priority' => AssetMaintenanceSchedule::PRIORITY_NORMAL,
            'service_interruption' => false,
            'interruption_details' => null,
            'next_due_date' => null,
            'status' => AssetMaintenanceSchedule::STATUS_ACTIVE,
        ];

        $serviceInterruption = array_key_exists('service_interruption', $data)
            ? (bool) $data['service_interruption']
            : (bool) ($existing?->service_interruption ?? false);
        $interruptionDetails = array_key_exists('interruption_details', $data)
            ? $this->assetCleanString($data['interruption_details'])
            : ($existing?->interruption_details);
        $description = array_key_exists('description', $data)
            ? $this->assetCleanString($data['description'])
            : ($fromTemplate ? ($data['description'] ?? null) : ($existing?->description));
        $status = $this->assetCleanString($data['status'] ?? null) ?? ($existing?->status ?? AssetMaintenanceSchedule::STATUS_ACTIVE);
        if (! isset(AssetMaintenanceSchedule::STATUSES[$status])) {
            $this->fail('status', 'Status must be active or paused.');
        }

        $nextDueDate = $data['next_due_date'] ?? null;
        $shouldComputeDue = ! $existing
            || ($data['next_due_date'] ?? null) !== null
            || array_key_exists('frequency', $data)
            || array_key_exists('day_of_week', $data)
            || array_key_exists('day_of_month', $data)
            || array_key_exists('custom_interval_days', $data);
        if ($frequency === AssetMaintenanceSchedule::FREQUENCY_USAGE_BASED && $nextDueDate === null) {
            $nextDue = $fromTemplate || ! $existing ? null : ($existing->frequency === $frequency ? $existing->next_due_date?->toDateString() : null);
        } elseif ($nextDueDate !== null) {
            $nextDue = Carbon::parse($nextDueDate)->toDateString();
        } elseif ($shouldComputeDue) {
            $nextDue = $this->computeNextDueDate([
                'frequency' => $frequency,
                'day_of_week' => $dayOfWeek,
                'day_of_month' => $dayOfMonth,
                'custom_interval_days' => $customIntervalDays,
            ], now()->startOfDay(), false)?->toDateString();
        } else {
            $nextDue = $existing?->next_due_date?->toDateString();
        }

        $payload = [
            'task_name' => $taskName,
            'description' => $description,
            'frequency' => $frequency,
            'day_of_week' => $dayOfWeek,
            'day_of_month' => $dayOfMonth,
            'custom_interval_days' => $customIntervalDays,
            'usage_metric' => $usageMetric,
            'usage_interval' => $usageInterval,
            'estimated_duration_hours' => $duration,
            'assignment_type' => $assignmentType,
            'assigned_user_id' => $assignedUserId,
            'assigned_vendor_id' => $assignedVendorId,
            'assigned_name' => $assignedName,
            'estimated_cost' => $estimatedCost,
            'checklist' => array_key_exists('checklist', $data) ? $this->cleanList($data['checklist']) : ($existing?->checklist ?? []),
            'tools_required' => array_key_exists('tools_required', $data) ? $this->cleanList($data['tools_required']) : ($existing?->tools_required ?? []),
            'priority' => $priority,
            'service_interruption' => $serviceInterruption,
            'interruption_details' => $serviceInterruption ? $interruptionDetails : null,
            'next_due_date' => $nextDue,
            'status' => $status,
        ];

        if ($fromTemplate) {
            $payload['template_category'] = $data['template_category'] ?? null;
            if ($data['service_interruption'] ?? false) {
                $payload['service_interruption'] = true;
            }
        }

        if ($existing && array_key_exists('frequency', $data) && $frequency !== $existing->frequency) {
            $payload['due_processed_at'] = null;
            $payload['overdue_notified_at'] = null;
        }

        return $payload;
    }

    public function computeNextDueDate(array $data, Carbon $base, bool $after = true): ?Carbon
    {
        $frequency = $data['frequency'] ?? AssetMaintenanceSchedule::FREQUENCY_MONTHLY;
        $date = $base->copy()->startOfDay();

        return match ($frequency) {
            AssetMaintenanceSchedule::FREQUENCY_DAILY => $date->addDay(),
            AssetMaintenanceSchedule::FREQUENCY_WEEKLY => (function () use ($date, $data, $after) {
                $target = (int) ($data['day_of_week'] ?? 1);
                $diff = ($target - $date->dayOfWeek + 7) % 7;
                if ($diff === 0 && $after) {
                    $diff = 7;
                }

                return $date->addDays($diff);
            })(),
            AssetMaintenanceSchedule::FREQUENCY_MONTHLY => (function () use ($date, $data, $after) {
                $day = (int) ($data['day_of_month'] ?? $date->day);
                $candidate = $date->copy()->day(min($day, $date->daysInMonth));
                if ($candidate->lt($date) || ($after && $candidate->lte($date))) {
                    $candidate->addMonthNoOverflow()->day(min($day, $candidate->daysInMonth));
                }

                return $candidate;
            })(),
            AssetMaintenanceSchedule::FREQUENCY_QUARTERLY => $date->copy()->addMonthsNoOverflow(3),
            AssetMaintenanceSchedule::FREQUENCY_SEMI_ANNUAL => $date->copy()->addMonthsNoOverflow(6),
            AssetMaintenanceSchedule::FREQUENCY_ANNUAL => $date->copy()->addYearNoOverflow(),
            AssetMaintenanceSchedule::FREQUENCY_CUSTOM_INTERVAL => $date->copy()->addDays(max(1, (int) ($data['custom_interval_days'] ?? 30))),
            AssetMaintenanceSchedule::FREQUENCY_USAGE_BASED => null,
            default => $date->copy()->addMonthNoOverflow(),
        };
    }

    public function completeScheduleForRequest(AssetMaintenanceRequest $request, ?Carbon $completedAt = null): ?AssetMaintenanceSchedule
    {
        if (! $request->schedule_id) {
            return null;
        }
        $schedule = AssetMaintenanceSchedule::where('tenant_id', $request->tenant_id)
            ->whereKey($request->schedule_id)
            ->lockForUpdate()
            ->first();
        if (! $schedule) {
            return null;
        }
        $date = ($completedAt ?? now())->copy()->startOfDay();
        $updates = [
            'last_completed_date' => $date->toDateString(),
            'due_processed_at' => null,
            'overdue_notified_at' => null,
            'last_work_order_id' => $request->id,
        ];
        if ($schedule->frequency === AssetMaintenanceSchedule::FREQUENCY_USAGE_BASED) {
            $remaining = $schedule->usage_interval !== null
                ? max(0, (float) $schedule->current_usage - (float) $schedule->usage_interval)
                : 0;
            $updates['current_usage'] = round($remaining, 2);
            $updates['next_due_date'] = $schedule->usage_interval !== null && $remaining >= (float) $schedule->usage_interval
                ? $date->toDateString()
                : null;
        } else {
            $next = $this->computeNextDueDate([
                'frequency' => $schedule->frequency,
                'day_of_week' => $schedule->day_of_week,
                'day_of_month' => $schedule->day_of_month,
                'custom_interval_days' => $schedule->custom_interval_days,
            ], $date, true);
            $updates['next_due_date'] = $next?->toDateString();
        }
        $schedule->update($updates);

        return $schedule;
    }

    public function payload(AssetMaintenanceSchedule $schedule): array
    {
        $asset = $schedule->relationLoaded('asset') ? $schedule->asset : null;
        $category = $schedule->relationLoaded('category') ? $schedule->category : null;
        $assignedUser = $schedule->relationLoaded('assignedUser') ? $schedule->assignedUser : null;
        $assignedVendor = $schedule->relationLoaded('assignedVendor') ? $schedule->assignedVendor : null;
        $today = now()->startOfDay();
        $effectiveDue = $schedule->next_due_date?->copy()->startOfDay();
        if (! $effectiveDue && $schedule->frequency === AssetMaintenanceSchedule::FREQUENCY_USAGE_BASED
            && $schedule->usage_interval !== null && (float) $schedule->usage_interval > 0
            && (float) $schedule->current_usage >= (float) $schedule->usage_interval) {
            $effectiveDue = $today->copy();
        }
        $isOverdue = $schedule->status === AssetMaintenanceSchedule::STATUS_ACTIVE && $effectiveDue !== null && $effectiveDue->lt($today);
        $dueBucket = 'not_scheduled';
        if ($effectiveDue !== null) {
            if ($effectiveDue->lt($today)) {
                $dueBucket = 'overdue';
            } elseif ($effectiveDue->equalTo($today)) {
                $dueBucket = 'today';
            } elseif ($effectiveDue->lte($today->copy()->addDays(7))) {
                $dueBucket = 'this_week';
            } elseif ($effectiveDue->lte($today->copy()->endOfMonth())) {
                $dueBucket = 'this_month';
            } else {
                $dueBucket = 'upcoming';
            }
        }

        return [
            'id' => $schedule->id,
            'schedule_number' => $schedule->schedule_number,
            'asset_id' => $schedule->asset_id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'asset_status' => $asset?->status,
            'category_id' => $schedule->category_id,
            'category_name' => $category?->name_en ?? $asset?->category?->name_en,
            'task_name' => $schedule->task_name,
            'description' => $schedule->description,
            'frequency' => $schedule->frequency,
            'frequency_label' => AssetMaintenanceSchedule::FREQUENCIES[$schedule->frequency] ?? $schedule->frequency,
            'day_of_week' => $schedule->day_of_week,
            'day_of_month' => $schedule->day_of_month,
            'custom_interval_days' => $schedule->custom_interval_days,
            'usage_metric' => $schedule->usage_metric,
            'usage_interval' => $schedule->usage_interval !== null ? (float) $schedule->usage_interval : null,
            'current_usage' => (float) $schedule->current_usage,
            'last_usage_recorded_at' => $schedule->last_usage_recorded_at?->toIso8601String(),
            'estimated_duration_hours' => (float) $schedule->estimated_duration_hours,
            'assignment_type' => $schedule->assignment_type,
            'assignment_type_label' => AssetMaintenanceSchedule::ASSIGNMENT_TYPES[$schedule->assignment_type] ?? $schedule->assignment_type,
            'assigned_user_id' => $schedule->assigned_user_id,
            'assigned_vendor_id' => $schedule->assigned_vendor_id,
            'assigned_name' => $schedule->assigned_name ?? ($assignedUser?->name_en ?? $assignedVendor?->name),
            'assigned_user' => $assignedUser ? ['id' => $assignedUser->id, 'name' => $assignedUser->name_en ?? $assignedUser->username] : null,
            'assigned_vendor' => $assignedVendor ? ['id' => $assignedVendor->id, 'code' => $assignedVendor->code, 'name' => $assignedVendor->name] : null,
            'estimated_cost' => (float) $schedule->estimated_cost,
            'checklist' => $schedule->checklist ?? [],
            'tools_required' => $schedule->tools_required ?? [],
            'priority' => $schedule->priority,
            'priority_label' => AssetMaintenanceSchedule::PRIORITIES[$schedule->priority] ?? $schedule->priority,
            'service_interruption' => (bool) $schedule->service_interruption,
            'interruption_details' => $schedule->interruption_details,
            'next_due_date' => $schedule->next_due_date?->toDateString(),
            'last_completed_date' => $schedule->last_completed_date?->toDateString(),
            'last_work_order_id' => $schedule->last_work_order_id,
            'status' => $schedule->status,
            'status_label' => AssetMaintenanceSchedule::STATUSES[$schedule->status] ?? $schedule->status,
            'is_overdue' => $isOverdue,
            'due_bucket' => $dueBucket,
            'days_until_due' => $effectiveDue !== null ? (int) $today->diffInDays($effectiveDue, false) : null,
            'due_processed_at' => $schedule->due_processed_at?->toIso8601String(),
            'overdue_notified_at' => $schedule->overdue_notified_at?->toIso8601String(),
            'created_at' => $schedule->created_at?->toIso8601String(),
        ];
    }

    protected function templateCategoryKey(AssetCategory $category): ?string
    {
        $text = strtolower(trim(($category->name_en ?? '').' '.($category->code ?? '')));
        if (str_contains($text, 'lift') || str_contains($text, 'elevator') || in_array(strtoupper((string) $category->code), ['LFT', 'LIFT', 'ELV'], true)) {
            return 'lift';
        }
        if (str_contains($text, 'generator') || in_array(strtoupper((string) $category->code), ['GEN', 'GNR'], true)) {
            return 'generator';
        }
        if (str_contains($text, 'cooler') || str_contains($text, 'air condition') || preg_match('/\b(ac|a\/c)\b/i', $text) === 1
            || in_array(strtoupper((string) $category->code), ['AC', 'ACL', 'COOL', 'CLR'], true)) {
            return 'ac_cooler';
        }
        if (str_contains($text, 'vehicle') || str_contains($text, 'bus') || str_contains($text, 'microbus')
            || str_contains($text, 'car') || str_contains($text, 'motorcycle') || str_contains($text, 'transport')
            || in_array(strtoupper((string) $category->code), ['VEH', 'BUS', 'MBS', 'CAR', 'MTC', 'BIC'], true)) {
            return 'vehicles';
        }
        if (str_contains($text, 'computer') || str_contains($text, 'laptop') || str_contains($text, 'it equipment')
            || in_array(strtoupper((string) $category->code), ['ITE', 'CML', 'ECI', 'DTC', 'LPT'], true)) {
            return 'computers';
        }

        return null;
    }

    protected function cleanList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : preg_split('/[\r\n,]+/', $value);
        }
        if (! is_array($value)) {
            return [];
        }
        $items = [];
        foreach (array_values($value) as $item) {
            if (is_array($item)) {
                $item = $item['text'] ?? $item['name'] ?? $item['label'] ?? null;
            }
            $clean = $this->assetCleanString(is_scalar($item) ? $item : null);
            if ($clean !== null) {
                $items[] = mb_substr($clean, 0, 255);
            }
            if (count($items) >= 50) {
                break;
            }
        }

        return $items;
    }

    protected function scheduleDueLabel(AssetMaintenanceSchedule $schedule): array
    {
        $auto = $schedule->status === AssetMaintenanceSchedule::STATUS_ACTIVE && $schedule->next_due_date !== null;
        $assignee = $schedule->assigned_name
            ?? $this->assetUserName($schedule->relationLoaded('assignedUser') ? $schedule->assignedUser : null)
            ?? ($schedule->relationLoaded('assignedVendor') ? $schedule->assignedVendor?->name : null);

        return [
            'auto_work_order_enabled' => $auto,
            'assigned_to' => $assignee,
            'assigned_notification_event' => 'asset.maintenance_schedule_due',
        ];
    }

    protected function notifyScheduleDue(string $tenantId, AssetMaintenanceSchedule $schedule, Asset $asset, AssetMaintenanceRequest $request): void
    {
        $assignee = $schedule->assigned_name;
        if (! $assignee && $schedule->assigned_user_id) {
            $assignee = $this->assetUserName(User::where('tenant_id', $tenantId)->find($schedule->assigned_user_id));
        }
        if (! $assignee && $schedule->assigned_vendor_id) {
            $assignee = Vendor::where('tenant_id', $tenantId)->find($schedule->assigned_vendor_id)?->name;
        }
        $variables = [
            'asset_name' => $asset->name_en,
            'asset_code' => $asset->asset_code,
            'schedule_number' => $schedule->schedule_number,
            'task_name' => $schedule->task_name,
            'due_date' => $schedule->next_due_date?->toDateString(),
            'priority' => AssetMaintenanceSchedule::PRIORITIES[$schedule->priority] ?? $schedule->priority,
            'frequency' => AssetMaintenanceSchedule::FREQUENCIES[$schedule->frequency] ?? $schedule->frequency,
            'work_order_number' => $request->request_number,
            'assigned_to' => $assignee ?? 'Maintenance Team',
            'assignment_type' => AssetMaintenanceSchedule::ASSIGNMENT_TYPES[$schedule->assignment_type] ?? $schedule->assignment_type,
            'message' => 'Preventive maintenance work order '.$request->request_number.' has been auto-created for '.$asset->asset_code.'.',
            'school_name' => $this->schoolCodeForTenant($tenantId),
            'date' => now()->toDateString(),
        ];
        try {
            $context = $schedule->assigned_user_id ? ['user_ids' => [$schedule->assigned_user_id]] : [];
            app(NotificationEngine::class)->trigger($tenantId, 'asset.maintenance_schedule_due', $variables, $context);
        } catch (\Throwable) {
            // Notification failures must never block maintenance automation.
        }
    }

    protected function notifyScheduleOverdue(string $tenantId, AssetMaintenanceSchedule $schedule, Asset $asset): void
    {
        $assignee = $schedule->assigned_name;
        if (! $assignee && $schedule->assigned_user_id) {
            $assignee = $this->assetUserName(User::where('tenant_id', $tenantId)->find($schedule->assigned_user_id));
        }
        if (! $assignee && $schedule->assigned_vendor_id) {
            $assignee = Vendor::where('tenant_id', $tenantId)->find($schedule->assigned_vendor_id)?->name;
        }
        $variables = [
            'asset_name' => $asset->name_en,
            'asset_code' => $asset->asset_code,
            'schedule_number' => $schedule->schedule_number,
            'task_name' => $schedule->task_name,
            'due_date' => $schedule->next_due_date?->toDateString(),
            'priority' => AssetMaintenanceSchedule::PRIORITIES[$schedule->priority] ?? $schedule->priority,
            'frequency' => AssetMaintenanceSchedule::FREQUENCIES[$schedule->frequency] ?? $schedule->frequency,
            'assigned_to' => $assignee ?? 'Maintenance Team',
            'message' => 'Overdue escalation: preventive maintenance for '.$asset->asset_code.' is past its due date.',
            'school_name' => $this->schoolCodeForTenant($tenantId),
            'date' => now()->toDateString(),
        ];
        try {
            app(NotificationEngine::class)->trigger($tenantId, 'asset.maintenance_schedule_overdue', $variables);
        } catch (\Throwable) {
            // Notification failures must never block overdue escalation.
        }
    }
}
