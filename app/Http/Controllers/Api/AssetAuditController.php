<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAuditAdjustment;
use App\Models\AssetAuditCampaign;
use App\Models\AssetAuditItem;
use App\Services\Asset\AssetAuditService;
use App\Services\Library\SpreadsheetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[Group('Asset Management', description: 'Module 20 Phase 4: Physical Asset Audit - annual audit campaign schedule with scoped asset list, asset list download, physical location visit, QR/barcode scan verification, result status (verified, present but damaged, missing, extra), discrepancy report, adjustment request/review/apply with history and audit certificate via print HTML.', weight: 184)]
class AssetAuditController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetAuditService $audits,
        protected SpreadsheetService $sheets
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->audits->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditCampaign::STATUSES))],
            'audit_year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->audits->index(
            $request->user()->tenant_id,
            $request->only(['search', 'status', 'audit_year', 'date_from', 'date_to']),
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->campaignRules(true));

        return $this->attempt(fn () => $this->audits->schedule(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Annual asset audit campaign scheduled successfully.', 201);
    }

    public function show(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->audits->show($request->user()->tenant_id, $campaign));
    }

    public function update(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->campaignRules(false));

        return $this->attempt(fn () => $this->audits->updateCampaign(
            $request->user()->tenant_id,
            $campaign,
            $validated,
            $request->user()
        ), 'Asset audit campaign updated successfully.');
    }

    public function generateAssetList(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->audits->generateAssetList(
            $request->user()->tenant_id,
            $campaign,
            $request->user()
        ), 'Audit asset list generated successfully.');
    }

    public function assetList(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->audits->assetList($request->user()->tenant_id, $campaign));
    }

    public function downloadAssetList(Request $request, string $campaign): Response|JsonResponse|BinaryFileResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'format' => ['sometimes', Rule::in(['xlsx', 'csv', 'json'])],
        ]);
        $format = $validated['format'] ?? 'xlsx';
        try {
            $list = $this->audits->assetList($request->user()->tenant_id, $campaign);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->validationFailure($e);
        }
        if ($format === 'json') {
            return $this->success($list);
        }
        $filename = 'asset_audit_list_'.($list['campaign']['audit_number'] ?? 'campaign').'_'.now()->format('Ymd_His');
        if ($format === 'xlsx') {
            $path = $this->sheets->buildXlsx($list['headers'], $list['rows']);

            return response()->download($path, $filename.'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response($this->sheets->csvBytes($list['headers'], $list['rows']), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.csv"',
        ]);
    }

    public function physicalVisit(Request $request, string $campaign, string $item): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->visitRules());

        return $this->attempt(fn () => $this->audits->physicalVisit(
            $request->user()->tenant_id,
            $campaign,
            $item,
            $validated,
            $request->user()
        ), 'Physical visit recorded successfully.');
    }

    public function scan(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->scanRules());

        return $this->attempt(fn () => $this->audits->scan(
            $request->user()->tenant_id,
            $campaign,
            $validated,
            $request->user()
        ), 'Asset verification scan processed successfully.');
    }

    public function updateResult(Request $request, string $campaign, string $item): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(AssetAuditItem::STATUSES))],
            'verification_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditItem::VERIFICATION_METHODS))],
            'physical_location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'physical_condition' => ['sometimes', 'nullable', 'string', 'max:100'],
            'scanned_code' => ['sometimes', 'nullable', 'string', 'max:255'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'photos' => ['sometimes', 'nullable', 'array', 'max:20'],
        ]);

        return $this->attempt(fn () => $this->audits->updateResult(
            $request->user()->tenant_id,
            $campaign,
            $item,
            $validated,
            $request->user()
        ), 'Audit verification result updated successfully.');
    }

    public function discrepancyReport(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->audits->discrepancyReport($request->user()->tenant_id, $campaign));
    }

    public function adjustments(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'campaign_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditAdjustment::STATUSES))],
            'adjustment_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditAdjustment::TYPES))],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        return $this->attempt(fn () => $this->audits->adjustments(
            $request->user()->tenant_id,
            $request->only(['campaign_id', 'status', 'adjustment_type', 'search']),
            $this->perPage($request)
        ));
    }

    public function requestAdjustment(Request $request, string $campaign, string $item): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'adjustment_type' => ['required', Rule::in(array_keys(AssetAuditAdjustment::TYPES))],
            'reason' => ['required', 'string', 'max:2000'],
            'proposed_values' => ['sometimes', 'nullable', 'array'],
        ]);

        return $this->attempt(fn () => $this->audits->requestAdjustment(
            $request->user()->tenant_id,
            $campaign,
            $item,
            $validated,
            $request->user()
        ), 'Audit adjustment requested successfully.', 201);
    }

    public function reviewAdjustment(Request $request, string $adjustment): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'review_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(fn () => $this->audits->reviewAdjustment(
            $request->user()->tenant_id,
            $adjustment,
            $validated,
            $request->user()
        ), 'Audit adjustment reviewed successfully.');
    }

    public function applyAdjustment(Request $request, string $adjustment): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'application_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(fn () => $this->audits->applyAdjustment(
            $request->user()->tenant_id,
            $adjustment,
            $validated,
            $request->user()
        ), 'Audit adjustment applied successfully.');
    }

    public function generateCertificate(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'certificate_issued_date' => ['sometimes', 'nullable', 'date'],
            'certificate_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->attempt(fn () => $this->audits->generateCertificate(
            $request->user()->tenant_id,
            $campaign,
            $validated,
            $request->user()
        ), 'Audit certificate generated successfully.');
    }

    protected function campaignRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $rules = [
            'title' => [$required, 'string', 'max:200'],
            'audit_year' => [$required, 'integer', 'min:2000', 'max:2100'],
            'start_date' => [$required, 'date'],
            'end_date' => [$required, 'date', 'after_or_equal:start_date'],
            'scope_filters' => ['sometimes', 'nullable', 'array'],
            'scope_filters.category_id' => ['sometimes', 'nullable', 'uuid'],
            'scope_filters.department_id' => ['sometimes', 'nullable', 'uuid'],
            'scope_filters.location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'scope_filters.status' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::STATUSES))],
            'scope_filters.condition' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::CONDITIONS))],
            'scope_filters.purchase_date_from' => ['sometimes', 'nullable', 'date'],
            'scope_filters.purchase_date_to' => ['sometimes', 'nullable', 'date'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditCampaign::STATUSES))],
        ];

        return $rules;
    }

    protected function visitRules(): array
    {
        return [
            'physical_location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'physical_condition' => ['sometimes', 'nullable', 'string', 'max:100'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'physical_visit_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditItem::STATUSES))],
            'verification_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditItem::VERIFICATION_METHODS))],
            'photos' => ['sometimes', 'nullable', 'array', 'max:20'],
        ];
    }

    protected function scanRules(): array
    {
        return [
            'code' => ['required', 'string', 'max:255'],
            'method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditItem::VERIFICATION_METHODS))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditItem::STATUSES))],
            'result' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAuditItem::STATUSES))],
            'physical_location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'physical_condition' => ['sometimes', 'nullable', 'string', 'max:100'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'photos' => ['sometimes', 'nullable', 'array', 'max:20'],
        ];
    }
}
