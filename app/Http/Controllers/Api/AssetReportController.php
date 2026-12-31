<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAuditCampaign;
use App\Models\AssetDisposal;
use App\Services\Asset\AssetReportService;
use App\Services\Library\SpreadsheetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[Group('Asset Management', description: 'Module 20 Phase 4: Asset Reports - asset register (active assets, filters, Excel/CSV export and official print), depreciation (monthly statement, annual summary, category-wise and asset-wise schedules), maintenance (upcoming 30 days, overdue, cost, high-maintenance, reliability), disposal (list, value vs book, P&L, category-wise) and audit (checklist, verification status, missing, unverified assets) reports with export and print HTML.', weight: 183)]
class AssetReportController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetReportService $reports,
        protected SpreadsheetService $sheets
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reports->meta($request->user()->tenant_id));
    }

    public function assetRegister(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules());

        return $this->attempt(fn () => $this->reports->assetRegister(
            $request->user()->tenant_id,
            $request->only(['search', 'category_id', 'status', 'condition', 'department_id', 'location'])
        ));
    }

    public function assetRegisterExport(Request $request): Response|JsonResponse|BinaryFileResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules() + ['format' => ['sometimes', Rule::in(['xlsx', 'csv', 'pdf', 'print', 'json'])]]);
        $format = $validated['format'] ?? 'xlsx';
        $filters = $request->only(['search', 'category_id', 'status', 'condition', 'department_id', 'location']);
        if (in_array($format, ['pdf', 'print'], true)) {
            $report = $this->reports->assetRegister($request->user()->tenant_id, $filters);

            return $this->success([
                'report_type' => 'asset_register',
                'filters' => $report['filters'],
                'summary' => $report['summary'],
                'print_html' => $report['print_html'],
                'generated_at' => $report['generated_at'],
            ]);
        }

        return $this->attemptExport(fn () => $this->reports->assetRegisterExport($request->user()->tenant_id, $filters), 'asset_register', $format);
    }

    public function depreciation(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules());

        return $this->attempt(fn () => $this->reports->depreciationReport(
            $request->user()->tenant_id,
            $request->only(['year', 'month', 'asset_id', 'category_id'])
        ));
    }

    public function depreciationExport(Request $request): Response|JsonResponse|BinaryFileResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules() + ['format' => ['sometimes', Rule::in(['xlsx', 'csv', 'pdf', 'print', 'json'])]]);
        $format = $validated['format'] ?? 'xlsx';
        $filters = $request->only(['year', 'month', 'asset_id', 'category_id']);
        if (in_array($format, ['pdf', 'print'], true)) {
            $report = $this->reports->depreciationReport($request->user()->tenant_id, $filters);

            return $this->success([
                'report_type' => 'depreciation',
                'filters' => $report['filters'],
                'annual_summary' => $report['annual_summary'],
                'print_html' => $report['print_html'],
                'generated_at' => $report['generated_at'],
            ]);
        }

        return $this->attemptExport(fn () => $this->reports->depreciationExport($request->user()->tenant_id, $filters), 'depreciation_report', $format);
    }

    public function maintenance(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules());

        return $this->attempt(fn () => $this->reports->maintenanceReport(
            $request->user()->tenant_id,
            $request->only(['asset_id', 'category_id', 'location', 'date_from', 'date_to'])
        ));
    }

    public function maintenanceExport(Request $request): Response|JsonResponse|BinaryFileResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules() + ['format' => ['sometimes', Rule::in(['xlsx', 'csv', 'pdf', 'print', 'json'])]]);
        $format = $validated['format'] ?? 'xlsx';
        $filters = $request->only(['asset_id', 'category_id', 'location', 'date_from', 'date_to']);
        if (in_array($format, ['pdf', 'print'], true)) {
            $report = $this->reports->maintenanceReport($request->user()->tenant_id, $filters);

            return $this->success([
                'report_type' => 'maintenance',
                'filters' => $report['filters'],
                'print_html' => $report['print_html'],
                'generated_at' => $report['generated_at'],
            ]);
        }

        return $this->attemptExport(fn () => $this->reports->maintenanceExport($request->user()->tenant_id, $filters), 'maintenance_report', $format);
    }

    public function disposal(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules());

        return $this->attempt(fn () => $this->reports->disposalReport(
            $request->user()->tenant_id,
            $request->only(['year', 'date_from', 'date_to', 'disposal_type', 'disposal_method', 'category_id'])
        ));
    }

    public function disposalExport(Request $request): Response|JsonResponse|BinaryFileResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules() + ['format' => ['sometimes', Rule::in(['xlsx', 'csv', 'pdf', 'print', 'json'])]]);
        $format = $validated['format'] ?? 'xlsx';
        $filters = $request->only(['year', 'date_from', 'date_to', 'disposal_type', 'disposal_method', 'category_id']);
        if (in_array($format, ['pdf', 'print'], true)) {
            $report = $this->reports->disposalReport($request->user()->tenant_id, $filters);

            return $this->success([
                'report_type' => 'disposal',
                'filters' => $report['filters'],
                'annual_summary' => $report['annual_summary'],
                'print_html' => $report['print_html'],
                'generated_at' => $report['generated_at'],
            ]);
        }

        return $this->attemptExport(fn () => $this->reports->disposalExport($request->user()->tenant_id, $filters), 'disposal_report', $format);
    }

    public function audit(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules());

        return $this->attempt(fn () => $this->reports->auditReport(
            $request->user()->tenant_id,
            $request->only(['campaign_id', 'status', 'category_id'])
        ));
    }

    public function auditExport(Request $request): Response|JsonResponse|BinaryFileResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules() + ['format' => ['sometimes', Rule::in(['xlsx', 'csv', 'pdf', 'print', 'json'])]]);
        $format = $validated['format'] ?? 'xlsx';
        $filters = $request->only(['campaign_id', 'status', 'category_id']);
        if (in_array($format, ['pdf', 'print'], true)) {
            $report = $this->reports->auditReport($request->user()->tenant_id, $filters);

            return $this->success([
                'report_type' => 'audit',
                'filters' => $report['filters'],
                'audit_checklist' => $report['audit_checklist'],
                'physical_verification_status' => $report['physical_verification_status'],
                'print_html' => $report['print_html'],
                'generated_at' => $report['generated_at'],
            ]);
        }

        return $this->attemptExport(fn () => $this->reports->auditExport($request->user()->tenant_id, $filters), 'audit_report', $format);
    }

    protected function filterRules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::STATUSES))],
            'condition' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::CONDITIONS))],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12'],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'disposal_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposal::TYPES))],
            'disposal_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposal::METHODS))],
            'campaign_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    protected function attemptExport(callable $callback, string $filenameBase, string $format): Response|JsonResponse|BinaryFileResponse
    {
        try {
            $export = $callback();
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->validationFailure($e);
        }
        if ($format === 'json') {
            return $this->success([
                'filename' => $export['filename'],
                'headers' => $export['headers'],
                'rows' => $export['rows'],
                'total' => count($export['rows']),
                'generated_at' => now()->toIso8601String(),
            ]);
        }

        return $this->binaryExport($filenameBase, $format, $export['headers'], $export['rows']);
    }

    protected function binaryExport(string $baseName, string $format, array $headers, array $rows): Response|BinaryFileResponse
    {
        $filename = $baseName.'_'.now()->format('Ymd_His');
        if ($format === 'xlsx') {
            $path = $this->sheets->buildXlsx($headers, $rows);

            return response()->download($path, $filename.'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response($this->sheets->csvBytes($headers, $rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.csv"',
        ]);
    }
}
