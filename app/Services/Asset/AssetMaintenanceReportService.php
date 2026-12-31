<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetDowntimeRecord;
use App\Models\AssetMaintenanceCertificate;
use App\Models\AssetMaintenanceCostRecord;
use App\Models\AssetMaintenanceRequest;
use App\Models\AssetMaintenanceSchedule;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Asset\Concerns\AssetHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssetMaintenanceReportService
{
    use AssetHelpers;

    public function meta(string $tenantId): array
    {
        $certificates = AssetMaintenanceCertificate::where('tenant_id', $tenantId);
        $typeCounts = (clone $certificates)->selectRaw('certificate_type, COUNT(*) as total')->groupBy('certificate_type')->pluck('total', 'certificate_type');

        return [
            'feature' => 'Asset Maintenance Reports - Service History, Certificates & Performance',
            'certificate_types' => $this->keyOptions(AssetMaintenanceCertificate::TYPES),
            'certificate_statuses' => $this->keyOptions(AssetMaintenanceCertificate::STATUSES),
            'stats' => [
                'total_certificates' => (int) (clone $certificates)->count(),
                'active_certificates' => (int) (clone $certificates)->where('status', AssetMaintenanceCertificate::STATUS_ACTIVE)->count(),
                'expiring_soon' => (int) (clone $certificates)->where('status', AssetMaintenanceCertificate::STATUS_ACTIVE)
                    ->whereNotNull('expiry_date')
                    ->whereDate('expiry_date', '>=', now()->toDateString())
                    ->whereDate('expiry_date', '<=', now()->addDays(30)->toDateString())
                    ->count(),
                'expired_certificates' => (int) (clone $certificates)->where(function ($q) {
                    $q->where('status', AssetMaintenanceCertificate::STATUS_EXPIRED)
                        ->orWhere(function ($inner) {
                            $inner->whereNotNull('expiry_date')->whereDate('expiry_date', '<', now()->toDateString());
                        });
                })->count(),
                'type_counts' => $typeCounts,
                'total_downtime_hours' => round((float) AssetDowntimeRecord::where('tenant_id', $tenantId)->sum('downtime_hours'), 2),
                'open_downtime_records' => (int) AssetDowntimeRecord::where('tenant_id', $tenantId)->where('status', AssetDowntimeRecord::STATUS_OPEN)->count(),
                'warranty_work_requests' => (int) AssetMaintenanceRequest::where('tenant_id', $tenantId)->where('is_warranty_work', true)->count(),
            ],
        ];
    }

    public function serviceHistory(string $tenantId, string $assetId, array $filters = []): array
    {
        $asset = $this->findAsset($tenantId, $assetId);
        $asset->load(['category:id,name_en,code', 'department:id,name_en,code']);

        $query = AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->with([
                'costRecord:id,request_id,cost_number,total_cost,status,payment_method,payment_date,labor_cost,parts_cost,transportation_cost,other_cost',
                'schedule:id,schedule_number,task_name,frequency,next_due_date,last_completed_date',
                'assignedUser:id,name_en,username',
                'assignedVendor:id,code,name',
            ])
            ->withCount('certificates');

        if (! empty($filters['request_type'])) {
            $query->where('request_type', (string) $filters['request_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('request_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('request_date', '<=', (string) $filters['date_to']);
        }

        $requests = $query->orderByDesc('request_date')->orderByDesc('created_at')->limit(500)->get();

        $entries = [];
        $totalCost = 0.0;
        $lastServiceDate = null;
        foreach ($requests as $request) {
            $cost = $request->costRecord ? (float) $request->costRecord->total_cost : 0.0;
            $totalCost += $cost;
            $entryDate = $request->completed_at?->toDateString()
                ?? $request->request_date?->toDateString()
                ?? $request->created_at?->toDateString();
            if ($lastServiceDate === null && $entryDate !== null && in_array($request->status, AssetMaintenanceRequest::DONE_STATUSES, true)) {
                $lastServiceDate = $entryDate;
            }
            $entries[] = [
                'id' => $request->id,
                'request_number' => $request->request_number,
                'request_type' => $request->request_type,
                'request_type_label' => AssetMaintenanceRequest::REQUEST_TYPES[$request->request_type] ?? $request->request_type,
                'source' => $request->source,
                'source_label' => AssetMaintenanceRequest::SOURCES[$request->source] ?? $request->source,
                'issue_type' => $request->issue_type,
                'issue_type_label' => AssetMaintenanceRequest::ISSUE_TYPES[$request->issue_type] ?? $request->issue_type,
                'issue_description' => $request->issue_description,
                'task_name' => $request->schedule?->task_name,
                'schedule_number' => $request->schedule?->schedule_number,
                'request_date' => $request->request_date?->toDateString(),
                'completed_at' => $request->completed_at?->toIso8601String(),
                'closed_at' => $request->closed_at?->toIso8601String(),
                'status' => $request->status,
                'status_label' => AssetMaintenanceRequest::STATUSES[$request->status] ?? $request->status,
                'is_completed' => in_array($request->status, AssetMaintenanceRequest::DONE_STATUSES, true),
                'assigned_name' => $request->assigned_name
                    ?? ($request->relationLoaded('assignedUser') && $request->assignedUser ? $this->assetUserName($request->assignedUser) : $request->assignedVendor?->name),
                'cost' => $cost,
                'cost_number' => $request->costRecord?->cost_number,
                'cost_status' => $request->costRecord?->status,
                'cost_status_label' => $request->costRecord ? (AssetMaintenanceCostRecord::STATUSES[$request->costRecord->status] ?? $request->costRecord->status) : null,
                'is_warranty_work' => (bool) $request->is_warranty_work,
                'is_emergency_repair' => (bool) $request->is_emergency_repair,
                'has_certificate' => (int) ($request->certificates_count ?? 0) > 0,
            ];
        }

        $totalCost = round($totalCost, 2);
        $nextSchedule = AssetMaintenanceSchedule::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->where('status', AssetMaintenanceSchedule::STATUS_ACTIVE)
            ->whereNotNull('next_due_date')
            ->orderBy('next_due_date')
            ->first();
        $purchasePrice = (float) $asset->purchase_price;
        $highMaintenance = $purchasePrice > 0 && $totalCost > ($purchasePrice * 0.30);
        $certificates = AssetMaintenanceCertificate::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->orderByDesc('issued_date')
            ->get()
            ->map(fn (AssetMaintenanceCertificate $c) => $this->certificatePayload($c))
            ->values()
            ->all();

        return [
            'asset' => [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'name_en' => $asset->name_en,
                'category_name' => $asset->category?->name_en,
                'department_name' => $asset->department?->name_en,
                'location' => $asset->location,
                'status' => $asset->status,
                'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                'purchase_date' => $asset->purchase_date?->toDateString(),
                'purchase_price' => $purchasePrice,
                'current_book_value' => (float) $asset->current_book_value,
            ],
            'summary' => [
                'total_services' => count($entries),
                'total_maintenance_cost' => $totalCost,
                'last_service_date' => $lastServiceDate,
                'next_service_due' => $nextSchedule?->next_due_date?->toDateString(),
                'next_service_task' => $nextSchedule?->task_name,
                'next_service_schedule_number' => $nextSchedule?->schedule_number,
                'high_maintenance_flag' => $highMaintenance,
                'replacement_recommendation' => $highMaintenance ? 'Maintenance cost exceeds 30% of asset value - evaluate replacement.' : null,
            ],
            'entries' => $entries,
            'certificates' => $certificates,
        ];
    }

    public function certificatesMeta(string $tenantId): array
    {
        $certificates = AssetMaintenanceCertificate::where('tenant_id', $tenantId);
        $expiredNow = (clone $certificates)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', now()->toDateString())
            ->where('status', AssetMaintenanceCertificate::STATUS_ACTIVE)
            ->pluck('id');
        if ($expiredNow->isNotEmpty()) {
            AssetMaintenanceCertificate::where('tenant_id', $tenantId)
                ->whereIn('id', $expiredNow->all())
                ->update(['status' => AssetMaintenanceCertificate::STATUS_EXPIRED, 'updated_at' => now()]);
        }

        return [
            'feature' => 'Asset Maintenance Certificates & Warranty Work',
            'certificate_types' => $this->keyOptions(AssetMaintenanceCertificate::TYPES),
            'statuses' => $this->keyOptions(AssetMaintenanceCertificate::STATUSES),
            'stats' => [
                'total' => (int) (clone $certificates)->count(),
                'active' => (int) (clone $certificates)->where('status', AssetMaintenanceCertificate::STATUS_ACTIVE)->count(),
                'expired' => (int) (clone $certificates)->where('status', AssetMaintenanceCertificate::STATUS_EXPIRED)->count(),
                'expiring_soon' => (int) (clone $certificates)->where('status', AssetMaintenanceCertificate::STATUS_ACTIVE)
                    ->whereNotNull('expiry_date')
                    ->whereDate('expiry_date', '>=', now()->toDateString())
                    ->whereDate('expiry_date', '<=', now()->addDays(30)->toDateString())
                    ->count(),
                'compliance_certificates' => (int) (clone $certificates)->where('certificate_type', AssetMaintenanceCertificate::TYPE_COMPLIANCE)->count(),
                'annual_inspections' => (int) (clone $certificates)->where('certificate_type', AssetMaintenanceCertificate::TYPE_ANNUAL_INSPECTION)->count(),
                'warranty_work_records' => (int) (clone $certificates)->where('certificate_type', AssetMaintenanceCertificate::TYPE_WARRANTY_WORK)->count(),
                'service_certificates' => (int) (clone $certificates)->where('certificate_type', AssetMaintenanceCertificate::TYPE_SERVICE)->count(),
            ],
        ];
    }

    public function certificatesIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        AssetMaintenanceCertificate::where('tenant_id', $tenantId)
            ->where('status', AssetMaintenanceCertificate::STATUS_ACTIVE)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', now()->toDateString())
            ->update(['status' => AssetMaintenanceCertificate::STATUS_EXPIRED, 'updated_at' => now()]);

        $query = AssetMaintenanceCertificate::where('tenant_id', $tenantId)
            ->with([
                'asset:id,asset_code,name_en,location,status,category_id',
                'asset.category:id,name_en,code',
                'request:id,request_number,issue_type,request_type,status',
                'schedule:id,schedule_number,task_name',
                'vendor:id,code,name,phone,email',
            ]);
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('certificate_number', 'ilike', "%{$search}%")
                    ->orWhere('title', 'ilike', "%{$search}%")
                    ->orWhere('vendor_name', 'ilike', "%{$search}%")
                    ->orWhere('notes', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search) {
                        $assetQuery->where('name_en', 'ilike', "%{$search}%")
                            ->orWhere('asset_code', 'ilike', "%{$search}%");
                    });
            });
        }
        foreach (['certificate_type', 'status', 'asset_id', 'request_id', 'schedule_id', 'vendor_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, (string) $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('issued_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('issued_date', '<=', (string) $filters['date_to']);
        }
        if (filter_var($filters['expiring_soon'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where('status', AssetMaintenanceCertificate::STATUS_ACTIVE)
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '>=', now()->toDateString())
                ->whereDate('expiry_date', '<=', now()->addDays(30)->toDateString());
        }
        if (filter_var($filters['expired'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where(function ($q) {
                $q->where('status', AssetMaintenanceCertificate::STATUS_EXPIRED)
                    ->orWhere(function ($inner) {
                        $inner->whereNotNull('expiry_date')->whereDate('expiry_date', '<', now()->toDateString());
                    });
            });
        }

        $paginator = $query->orderByDesc('issued_date')->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (AssetMaintenanceCertificate $c) => $this->certificatePayload($c));

        return $paginator;
    }

    public function storeCertificate(string $tenantId, array $data, User $actor): array
    {
        $asset = $this->findAsset($tenantId, (string) ($data['asset_id'] ?? ''));
        $type = $this->assetCleanString($data['certificate_type'] ?? null);
        if ($type === null || ! isset(AssetMaintenanceCertificate::TYPES[$type])) {
            $this->fail('certificate_type', 'Certificate type is invalid.');
        }
        $title = $this->assetCleanString($data['title'] ?? null);
        if ($title === null) {
            $this->fail('title', 'Certificate title is required.');
        }
        $issuedDate = isset($data['issued_date']) && $data['issued_date']
            ? Carbon::parse($data['issued_date'])->toDateString()
            : now()->toDateString();
        $expiryDate = isset($data['expiry_date']) && $data['expiry_date']
            ? Carbon::parse($data['expiry_date'])->toDateString()
            : null;
        if ($expiryDate !== null && $expiryDate < $issuedDate) {
            $this->fail('expiry_date', 'Expiry date cannot be earlier than issued date.');
        }

        $request = null;
        if (! empty($data['request_id'])) {
            $request = $this->findAssetMaintenanceRequest($tenantId, (string) $data['request_id']);
            if ($request->asset_id !== $asset->id) {
                $this->fail('request_id', 'Maintenance request does not belong to the selected asset.');
            }
        }
        $schedule = null;
        if (! empty($data['schedule_id'])) {
            $schedule = $this->findAssetMaintenanceSchedule($tenantId, (string) $data['schedule_id']);
            if ($schedule->asset_id !== $asset->id) {
                $this->fail('schedule_id', 'Maintenance schedule does not belong to the selected asset.');
            }
        }
        $vendorId = $data['vendor_id'] ?? null;
        $vendorName = $this->assetCleanString($data['vendor_name'] ?? null);
        if ($vendorId) {
            if (! Str::isUuid((string) $vendorId)) {
                $this->fail('vendor_id', 'Vendor is invalid.');
            }
            $vendor = Vendor::where('tenant_id', $tenantId)->find($vendorId);
            if (! $vendor) {
                $this->fail('vendor_id', 'Vendor not found.');
            }
            $vendorName = $vendorName ?? $vendor->name;
        }
        $filePath = $this->assetCleanString($data['certificate_file_path'] ?? null);
        if (isset($data['certificate_file']) && is_array($data['certificate_file'])) {
            $normalized = $this->normalizeAssetEvidence([$data['certificate_file']]);
            $filePath = $filePath ?? ($normalized[0]['file_path'] ?? $normalized[0]['path'] ?? $normalized[0]['url'] ?? null);
        }
        if (in_array($type, [AssetMaintenanceCertificate::TYPE_SERVICE, AssetMaintenanceCertificate::TYPE_COMPLIANCE, AssetMaintenanceCertificate::TYPE_ANNUAL_INSPECTION], true)
            && $filePath === null && empty($data['allow_without_file'])) {
            $this->fail('certificate_file_path', 'Certificate file is required for this certificate type.');
        }

        $status = $expiryDate !== null && $expiryDate < now()->toDateString()
            ? AssetMaintenanceCertificate::STATUS_EXPIRED
            : AssetMaintenanceCertificate::STATUS_ACTIVE;

        $certificate = DB::transaction(function () use ($tenantId, $asset, $type, $title, $issuedDate, $expiryDate, $request, $schedule, $vendorId, $vendorName, $filePath, $status, $data, $actor) {
            $this->lockTenant($tenantId);
            $certificate = AssetMaintenanceCertificate::create([
                'tenant_id' => $tenantId,
                'asset_id' => $asset->id,
                'request_id' => $request?->id,
                'schedule_id' => $schedule?->id,
                'certificate_number' => $this->nextMaintenanceCertificateNumber($tenantId),
                'certificate_type' => $type,
                'title' => $title,
                'vendor_id' => $vendorId ?: null,
                'vendor_name' => $vendorName,
                'issued_date' => $issuedDate,
                'expiry_date' => $expiryDate,
                'certificate_file_path' => $filePath,
                'notes' => $this->assetCleanString($data['notes'] ?? null),
                'status' => $status,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $this->assetLogAudit($tenantId, $actor, $type === AssetMaintenanceCertificate::TYPE_WARRANTY_WORK ? 'asset_maintenance_warranty_work_recorded' : 'asset_maintenance_certificate_uploaded', 'asset_maintenance_certificate', $certificate->id, null, [
                'asset_id' => $asset->id,
                'request_id' => $request?->id,
                'certificate_number' => $certificate->certificate_number,
                'certificate_type' => $type,
                'title' => $title,
                'issued_date' => $issuedDate,
                'expiry_date' => $expiryDate,
                'vendor_name' => $vendorName,
            ]);

            return $certificate;
        });

        $certificate->load(['asset.category:id,name_en,code', 'request:id,request_number,issue_type,request_type,status', 'schedule:id,schedule_number,task_name', 'vendor:id,code,name,phone,email']);

        return $this->certificatePayload($certificate, true);
    }

    public function showCertificate(string $tenantId, string $id): array
    {
        $certificate = $this->findAssetMaintenanceCertificate($tenantId, $id);
        $certificate->load([
            'asset:id,asset_code,name_en,location,status,category_id,purchase_date',
            'asset.category:id,name_en,code',
            'request:id,request_number,issue_type,issue_description,request_type,status,request_date,completed_at,is_warranty_work,warranty_reference',
            'request.costRecord:id,request_id,cost_number,total_cost,status,payment_method,payment_date',
            'schedule:id,schedule_number,task_name,frequency,next_due_date,last_completed_date',
            'vendor:id,code,name,phone,email,address',
        ]);

        return $this->certificatePayload($certificate, true);
    }

    public function warrantyWork(string $tenantId, array $filters = [], int $perPage = 25): array
    {
        $query = AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->where(function ($q) {
                $q->where('is_warranty_work', true)
                    ->orWhereHas('certificates', fn ($cq) => $cq->where('certificate_type', AssetMaintenanceCertificate::TYPE_WARRANTY_WORK));
            })
            ->with([
                'asset:id,asset_code,name_en,location,status,category_id',
                'asset.category:id,name_en,code',
                'asset.warranty',
                'costRecord:id,request_id,cost_number,total_cost,status,payment_method,payment_date',
                'assignedVendor:id,code,name',
                'certificates' => fn ($q) => $q->where('certificate_type', AssetMaintenanceCertificate::TYPE_WARRANTY_WORK)->orderByDesc('issued_date'),
            ]);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('request_number', 'ilike', "%{$search}%")
                    ->orWhere('warranty_reference', 'ilike', "%{$search}%")
                    ->orWhere('issue_description', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search) {
                        $assetQuery->where('name_en', 'ilike', "%{$search}%")
                            ->orWhere('asset_code', 'ilike', "%{$search}%");
                    });
            });
        }
        foreach (['asset_id', 'status', 'request_type'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, (string) $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('request_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('request_date', '<=', (string) $filters['date_to']);
        }

        $paginator = $query->orderByDesc('request_date')->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(function (AssetMaintenanceRequest $r) {
            $asset = $r->relationLoaded('asset') ? $r->asset : null;
            $category = $asset && $asset->relationLoaded('category') ? $asset->category : null;
            $warranty = $asset && $asset->relationLoaded('warranty') ? $asset->warranty : null;

            return [
                'id' => $r->id,
                'request_number' => $r->request_number,
                'asset_id' => $r->asset_id,
                'asset_code' => $asset?->asset_code,
                'asset_name' => $asset?->name_en,
                'category_name' => $category?->name_en,
                'issue_type' => $r->issue_type,
                'issue_type_label' => AssetMaintenanceRequest::ISSUE_TYPES[$r->issue_type] ?? $r->issue_type,
                'issue_description' => $r->issue_description,
                'status' => $r->status,
                'status_label' => AssetMaintenanceRequest::STATUSES[$r->status] ?? $r->status,
                'is_warranty_work' => (bool) $r->is_warranty_work,
                'warranty_reference' => $r->warranty_reference,
                'request_date' => $r->request_date?->toDateString(),
                'completed_at' => $r->completed_at?->toIso8601String(),
                'assigned_name' => $r->assigned_name ?? ($r->relationLoaded('assignedVendor') ? $r->assignedVendor?->name : null),
                'cost' => $r->costRecord ? (float) $r->costRecord->total_cost : 0.0,
                'cost_number' => $r->costRecord?->cost_number,
                'asset_warranty' => $warranty ? [
                    'warranty_provider' => $warranty->warranty_provider_name ?? $warranty->warranty_provider ?? null,
                    'warranty_start_date' => $warranty->warranty_start_date ? $warranty->warranty_start_date->toDateString() : null,
                    'warranty_end_date' => $warranty->warranty_expiry_date ? $warranty->warranty_expiry_date->toDateString() : null,
                    'is_under_warranty' => $warranty->warranty_expiry_date ? $warranty->warranty_expiry_date->gte(now()->startOfDay()) : false,
                ] : null,
                'certificates' => $r->relationLoaded('certificates')
                    ? $r->certificates->map(fn (AssetMaintenanceCertificate $c) => $this->certificatePayload($c))->values()->all()
                    : [],
            ];
        });

        return [
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'warranty_requests' => (int) AssetMaintenanceRequest::where('tenant_id', $tenantId)->where('is_warranty_work', true)->count(),
                'warranty_certificates' => (int) AssetMaintenanceCertificate::where('tenant_id', $tenantId)->where('certificate_type', AssetMaintenanceCertificate::TYPE_WARRANTY_WORK)->count(),
                'warranty_cost' => round((float) AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
                    ->whereHas('request', fn ($q) => $q->where('is_warranty_work', true))
                    ->sum('total_cost'), 2),
            ],
        ];
    }

    public function performance(string $tenantId, string $assetId): array
    {
        $asset = $this->findAsset($tenantId, $assetId);
        $asset->load(['category:id,name_en,code', 'department:id,name_en,code']);

        return $this->performanceMetrics($tenantId, $asset, true);
    }

    public function performanceOverview(string $tenantId): array
    {
        $assets = Asset::where('tenant_id', $tenantId)
            ->with(['category:id,name_en,code'])
            ->orderBy('asset_code')
            ->get();

        $metrics = [];
        $totals = [
            'assets_count' => $assets->count(),
            'total_downtime_hours' => 0.0,
            'total_uptime_hours' => 0.0,
            'average_uptime_percent' => 0.0,
            'average_reliability_score' => 0.0,
            'replacement_candidates' => 0,
            'monitor_assets' => 0,
        ];
        $sumUptime = 0.0;
        $sumReliability = 0.0;
        $reliabilityCount = 0;
        foreach ($assets as $asset) {
            $item = $this->performanceMetrics($tenantId, $asset, false);
            $metrics[] = $item;
            $totals['total_downtime_hours'] += $item['downtime']['total_downtime_hours'];
            $totals['total_uptime_hours'] += $item['uptime']['uptime_hours'];
            $sumUptime += $item['uptime']['uptime_percent'];
            if ($item['reliability']['score'] !== null) {
                $sumReliability += $item['reliability']['score'];
                $reliabilityCount++;
            }
            if ($item['replacement_support']['recommendation'] === 'replace') {
                $totals['replacement_candidates']++;
            } elseif ($item['replacement_support']['recommendation'] === 'monitor') {
                $totals['monitor_assets']++;
            }
        }
        $totals['average_uptime_percent'] = $assets->count() > 0 ? round($sumUptime / $assets->count(), 2) : 0.0;
        $totals['average_reliability_score'] = $reliabilityCount > 0 ? round($sumReliability / $reliabilityCount, 2) : null;
        $totals['total_downtime_hours'] = round($totals['total_downtime_hours'], 2);
        $totals['total_uptime_hours'] = round($totals['total_uptime_hours'], 2);

        usort($metrics, fn ($a, $b) => ($a['reliability']['score'] ?? 101) <=> ($b['reliability']['score'] ?? 101));
        $replacementCandidates = array_values(array_filter($metrics, fn ($m) => $m['replacement_support']['recommendation'] === 'replace'));

        return [
            'as_of' => now()->toIso8601String(),
            'summary' => $totals,
            'assets' => $metrics,
            'lowest_reliability' => array_slice($metrics, 0, 10),
            'replacement_candidates' => $replacementCandidates,
        ];
    }

    protected function performanceMetrics(string $tenantId, Asset $asset, bool $detail = false): array
    {
        $downtimeRecords = AssetDowntimeRecord::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->orderByDesc('downtime_start')
            ->get();
        $totalDowntime = 0.0;
        $closedDowntime = 0.0;
        $openDowntime = 0.0;
        foreach ($downtimeRecords as $record) {
            $hours = $record->downtime_hours !== null
                ? (float) $record->downtime_hours
                : ($record->status === AssetDowntimeRecord::STATUS_OPEN && $record->downtime_start
                    ? max(0, $record->downtime_start->diffInMinutes(now()) / 60)
                    : 0.0);
            $hours = round($hours, 2);
            $totalDowntime += $hours;
            if ($record->status === AssetDowntimeRecord::STATUS_CLOSED) {
                $closedDowntime += $hours;
            } else {
                $openDowntime += $hours;
            }
        }
        $totalDowntime = round($totalDowntime, 2);

        $repairCount = (int) AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->where('request_type', AssetMaintenanceRequest::REQUEST_TYPE_REPAIR)
            ->count();
        $completedRepairs = (int) AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->where('request_type', AssetMaintenanceRequest::REQUEST_TYPE_REPAIR)
            ->whereIn('status', AssetMaintenanceRequest::DONE_STATUSES)
            ->count();
        $preventiveCount = (int) AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->where('request_type', AssetMaintenanceRequest::REQUEST_TYPE_PREVENTIVE)
            ->count();
        $openRequests = (int) AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->whereNotIn('status', [AssetMaintenanceRequest::STATUS_CLOSED])
            ->count();

        $firstFailureAt = AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->where('request_type', AssetMaintenanceRequest::REQUEST_TYPE_REPAIR)
            ->min('request_date');
        $periodStart = $asset->purchase_date
            ? $asset->purchase_date->copy()->startOfDay()
            : ($firstFailureAt ? Carbon::parse($firstFailureAt)->startOfDay() : now()->subDays(30)->startOfDay());
        if ($periodStart->gt(now())) {
            $periodStart = now()->subDays(30)->startOfDay();
        }
        $periodEnd = now();
        $periodHours = round(max(1, $periodStart->diffInMinutes($periodEnd) / 60), 2);
        $uptimeHours = round(max(0, $periodHours - $totalDowntime), 2);
        $uptimePercent = round(($uptimeHours / $periodHours) * 100, 2);

        $lifetimeCost = round((float) AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->sum('total_cost'), 2);
        $purchasePrice = (float) ($asset->purchase_price ?? 0);
        $currentBookValue = (float) ($asset->current_book_value ?? 0);
        $referenceValue = $purchasePrice > 0 ? $purchasePrice : $currentBookValue;
        $costToValuePercent = $referenceValue > 0 ? round(($lifetimeCost / $referenceValue) * 100, 2) : null;

        $mtbfHours = $repairCount > 0 ? round($uptimeHours / $repairCount, 2) : null;
        $mttrHours = $completedRepairs > 0 && $totalDowntime > 0 ? round($totalDowntime / $completedRepairs, 2) : ($repairCount > 0 && $totalDowntime > 0 ? round($totalDowntime / $repairCount, 2) : null);
        $failureRatePerYear = null;
        $years = $periodHours / (365 * 24);
        if ($years > 0.01) {
            $failureRatePerYear = round($repairCount / $years, 2);
        }

        $ageYears = $asset->purchase_date ? round(max(0, $asset->purchase_date->diffInDays(now()) / 365), 2) : null;
        $usefulLifeYears = isset($asset->useful_life_years) && $asset->useful_life_years !== null ? (float) $asset->useful_life_years : null;

        $reliabilityScore = null;
        if ($periodHours > 0) {
            $uptimeComponent = $uptimePercent;
            $costComponent = $costToValuePercent !== null ? max(0, 100 - $costToValuePercent) : 90;
            $failureComponent = $failureRatePerYear !== null ? max(0, 100 - min(100, $failureRatePerYear * 10)) : 100;
            $reliabilityScore = round(($uptimeComponent * 0.7) + ($costComponent * 0.15) + ($failureComponent * 0.15), 2);
        }

        $reasons = [];
        if ($costToValuePercent !== null && $costToValuePercent > 30) {
            $reasons[] = 'Lifetime maintenance cost is '.$costToValuePercent.'% of asset value (above 30% threshold).';
        }
        if ($reliabilityScore !== null && $reliabilityScore < 70) {
            $reasons[] = 'Reliability score '.$reliabilityScore.' is below 70.';
        }
        if ($usefulLifeYears !== null && $ageYears !== null && $usefulLifeYears > 0 && $ageYears >= $usefulLifeYears) {
            $reasons[] = 'Asset age '.$ageYears.' years has reached useful life of '.$usefulLifeYears.' years.';
        }
        if ($openDowntime > 0) {
            $reasons[] = 'Asset currently has '.$openDowntime.' open downtime hours.';
        }
        $recommendation = 'keep';
        if (($costToValuePercent !== null && $costToValuePercent > 30)
            || ($reliabilityScore !== null && $reliabilityScore < 55)
            || ($usefulLifeYears !== null && $ageYears !== null && $usefulLifeYears > 0 && $ageYears >= $usefulLifeYears && $lifetimeCost > 0)) {
            $recommendation = 'replace';
        } elseif (($reliabilityScore !== null && $reliabilityScore < 70) || $openDowntime > 0) {
            $recommendation = 'monitor';
        }

        $payload = [
            'asset' => [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'name_en' => $asset->name_en,
                'category_name' => $asset->relationLoaded('category') ? $asset->category?->name_en : null,
                'location' => $asset->location,
                'status' => $asset->status,
                'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                'purchase_date' => $asset->purchase_date?->toDateString(),
                'purchase_price' => $purchasePrice,
                'current_book_value' => $currentBookValue,
                'useful_life_years' => $usefulLifeYears,
                'age_years' => $ageYears,
                'lifetime_maintenance_cost' => $lifetimeCost,
                'cost_to_value_percent' => $costToValuePercent,
            ],
            'measurement_period' => [
                'start' => $periodStart->toDateString(),
                'end' => $periodEnd->toDateString(),
                'period_hours' => $periodHours,
            ],
            'uptime' => [
                'period_hours' => $periodHours,
                'uptime_hours' => $uptimeHours,
                'uptime_percent' => $uptimePercent,
            ],
            'downtime' => [
                'total_downtime_hours' => $totalDowntime,
                'closed_downtime_hours' => round($closedDowntime, 2),
                'open_downtime_hours' => round($openDowntime, 2),
                'downtime_percent' => round(100 - $uptimePercent, 2),
                'records_count' => $downtimeRecords->count(),
            ],
            'failures' => [
                'repair_requests' => $repairCount,
                'completed_repairs' => $completedRepairs,
                'preventive_services' => $preventiveCount,
                'open_requests' => $openRequests,
                'failure_rate_per_year' => $failureRatePerYear,
                'mtbf_hours' => $mtbfHours,
                'mttr_hours' => $mttrHours,
            ],
            'reliability' => [
                'score' => $reliabilityScore,
                'scale' => '0-100',
                'formula' => '70% uptime + 15% maintenance cost-to-value + 15% failure frequency',
                'rating' => $reliabilityScore === null ? 'unknown' : ($reliabilityScore >= 85 ? 'excellent' : ($reliabilityScore >= 70 ? 'good' : ($reliabilityScore >= 55 ? 'fair' : 'poor'))),
            ],
            'replacement_support' => [
                'recommendation' => $recommendation,
                'reasons' => $reasons,
                'high_maintenance_flag' => $costToValuePercent !== null && $costToValuePercent > 30,
            ],
        ];
        if ($detail) {
            $payload['downtime_records'] = $downtimeRecords->map(fn (AssetDowntimeRecord $r) => [
                'id' => $r->id,
                'request_id' => $r->request_id,
                'downtime_start' => $r->downtime_start?->toIso8601String(),
                'downtime_end' => $r->downtime_end?->toIso8601String(),
                'downtime_hours' => $r->downtime_hours !== null ? (float) $r->downtime_hours : null,
                'status' => $r->status,
                'status_label' => AssetDowntimeRecord::STATUSES[$r->status] ?? $r->status,
                'reason' => $r->reason,
            ])->values()->all();
        }

        return $payload;
    }

    public function certificatePayload(AssetMaintenanceCertificate $certificate, bool $detail = false): array
    {
        $asset = $certificate->relationLoaded('asset') ? $certificate->asset : null;
        $category = $asset && $asset->relationLoaded('category') ? $asset->category : null;
        $request = $certificate->relationLoaded('request') ? $certificate->request : null;
        $schedule = $certificate->relationLoaded('schedule') ? $certificate->schedule : null;
        $vendor = $certificate->relationLoaded('vendor') ? $certificate->vendor : null;
        $expiringSoon = $certificate->status === AssetMaintenanceCertificate::STATUS_ACTIVE
            && $certificate->expiry_date !== null
            && $certificate->expiry_date->gte(now()->startOfDay())
            && $certificate->expiry_date->lte(now()->addDays(30));
        $isExpired = $certificate->status === AssetMaintenanceCertificate::STATUS_EXPIRED
            || ($certificate->expiry_date !== null && $certificate->expiry_date->lt(now()->startOfDay()));

        $payload = [
            'id' => $certificate->id,
            'certificate_number' => $certificate->certificate_number,
            'asset_id' => $certificate->asset_id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'asset_location' => $asset?->location,
            'category_id' => $asset?->category_id,
            'category_name' => $category?->name_en,
            'request_id' => $certificate->request_id,
            'request_number' => $request?->request_number,
            'schedule_id' => $certificate->schedule_id,
            'schedule_number' => $schedule?->schedule_number,
            'task_name' => $schedule?->task_name,
            'certificate_type' => $certificate->certificate_type,
            'certificate_type_label' => AssetMaintenanceCertificate::TYPES[$certificate->certificate_type] ?? $certificate->certificate_type,
            'title' => $certificate->title,
            'vendor_id' => $certificate->vendor_id,
            'vendor_name' => $certificate->vendor_name ?? $vendor?->name,
            'issued_date' => $certificate->issued_date?->toDateString(),
            'expiry_date' => $certificate->expiry_date?->toDateString(),
            'certificate_file_path' => $certificate->certificate_file_path,
            'notes' => $certificate->notes,
            'status' => $isExpired ? AssetMaintenanceCertificate::STATUS_EXPIRED : $certificate->status,
            'status_label' => AssetMaintenanceCertificate::STATUSES[$isExpired ? AssetMaintenanceCertificate::STATUS_EXPIRED : $certificate->status] ?? $certificate->status,
            'is_expiring_soon' => $expiringSoon,
            'days_to_expiry' => $certificate->expiry_date !== null ? (int) now()->startOfDay()->diffInDays($certificate->expiry_date->copy()->startOfDay(), false) : null,
            'created_at' => $certificate->created_at?->toIso8601String(),
        ];
        if ($detail) {
            $payload['request'] = $request ? [
                'id' => $request->id,
                'request_number' => $request->request_number,
                'issue_type' => $request->issue_type,
                'issue_type_label' => AssetMaintenanceRequest::ISSUE_TYPES[$request->issue_type] ?? $request->issue_type,
                'issue_description' => $request->issue_description,
                'request_type' => $request->request_type,
                'request_type_label' => AssetMaintenanceRequest::REQUEST_TYPES[$request->request_type] ?? $request->request_type,
                'status' => $request->status,
                'status_label' => AssetMaintenanceRequest::STATUSES[$request->status] ?? $request->status,
                'request_date' => $request->request_date?->toDateString(),
                'completed_at' => $request->completed_at?->toIso8601String(),
                'is_warranty_work' => (bool) $request->is_warranty_work,
                'warranty_reference' => $request->warranty_reference,
                'cost' => $request->relationLoaded('costRecord') && $request->costRecord ? (float) $request->costRecord->total_cost : 0.0,
                'cost_number' => $request->relationLoaded('costRecord') ? $request->costRecord?->cost_number : null,
            ] : null;
            $payload['schedule'] = $schedule ? [
                'id' => $schedule->id,
                'schedule_number' => $schedule->schedule_number,
                'task_name' => $schedule->task_name,
                'frequency' => $schedule->frequency,
                'next_due_date' => $schedule->next_due_date?->toDateString(),
                'last_completed_date' => $schedule->last_completed_date?->toDateString(),
            ] : null;
            $payload['vendor'] = $vendor ? [
                'id' => $vendor->id,
                'code' => $vendor->code,
                'name' => $vendor->name,
                'phone' => $vendor->phone,
                'email' => $vendor->email,
                'address' => $vendor->address,
            ] : null;
        }

        return $payload;
    }
}
