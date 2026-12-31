<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetMaintenanceCertificate;
use App\Models\AssetMaintenanceRequest;
use App\Services\Asset\AssetMaintenanceReportService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 3: Maintenance Reports - complete service history per asset (total cost, last service, next due), service certificate / warranty work / compliance / annual inspection certificate uploads, warranty work records, and performance tracking (uptime, downtime, MTBF, reliability score, replacement decision support).', weight: 180)]
class AssetMaintenanceReportController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetMaintenanceReportService $reports
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reports->meta($request->user()->tenant_id));
    }

    public function serviceHistory(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'request_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::REQUEST_TYPES))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::STATUSES))],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->reports->serviceHistory(
            $request->user()->tenant_id,
            $asset,
            $request->only(['request_type', 'status', 'date_from', 'date_to'])
        ));
    }

    public function certificatesMeta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reports->certificatesMeta($request->user()->tenant_id));
    }

    public function certificatesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'certificate_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCertificate::TYPES))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCertificate::STATUSES))],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'request_id' => ['sometimes', 'nullable', 'uuid'],
            'schedule_id' => ['sometimes', 'nullable', 'uuid'],
            'vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'expiring_soon' => ['sometimes', 'nullable', 'boolean'],
            'expired' => ['sometimes', 'nullable', 'boolean'],
        ]);

        return $this->attempt(fn () => $this->reports->certificatesIndex(
            $request->user()->tenant_id,
            $request->only([
                'search', 'certificate_type', 'status', 'asset_id', 'request_id', 'schedule_id',
                'vendor_id', 'date_from', 'date_to', 'expiring_soon', 'expired',
            ]),
            $this->perPage($request)
        ));
    }

    public function storeCertificate(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'asset_id' => ['required', 'uuid'],
            'certificate_type' => ['required', Rule::in(array_keys(AssetMaintenanceCertificate::TYPES))],
            'title' => ['required', 'string', 'max:200'],
            'vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'vendor_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'issued_date' => ['sometimes', 'nullable', 'date'],
            'expiry_date' => ['sometimes', 'nullable', 'date'],
            'request_id' => ['sometimes', 'nullable', 'uuid'],
            'schedule_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'certificate_file' => ['sometimes', 'nullable', 'array'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'allow_without_file' => ['sometimes', 'boolean'],
        ]);

        return $this->attempt(fn () => $this->reports->storeCertificate(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Maintenance certificate saved successfully.', 201);
    }

    public function showCertificate(Request $request, string $certificate): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reports->showCertificate($request->user()->tenant_id, $certificate));
    }

    public function warrantyWork(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::STATUSES))],
            'request_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::REQUEST_TYPES))],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->reports->warrantyWork(
            $request->user()->tenant_id,
            $request->only(['search', 'asset_id', 'status', 'request_type', 'date_from', 'date_to']),
            $this->perPage($request)
        ));
    }

    public function performanceOverview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reports->performanceOverview($request->user()->tenant_id));
    }

    public function performance(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reports->performance($request->user()->tenant_id, $asset));
    }
}
