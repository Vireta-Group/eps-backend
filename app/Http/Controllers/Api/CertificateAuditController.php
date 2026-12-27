<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Services\Certificate\CertificateAuditService;
use App\Services\Library\SpreadsheetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 4: Certificate Audit Trail - immutable append-only certificate action log, who issued/approved/revoked/modified templates, reasons, audit report, export and chain verification.', weight: 132)]
class CertificateAuditController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateAuditService $audit,
        protected SpreadsheetService $sheets
    ) {
    }

    protected function filterRules(bool $withPagination = false): array
    {
        $rules = [
            'action' => ['sometimes', 'nullable', 'string', 'max:100'],
            'action_group' => ['sometimes', 'nullable', 'string', 'max:50'],
            'entity_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'entity_id' => ['sometimes', 'nullable', 'uuid'],
            'user_id' => ['sometimes', 'nullable', 'uuid'],
            'success' => ['sometimes', 'nullable'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
        ];
        if ($withPagination) {
            $rules['per_page'] = ['sometimes', 'integer', 'min:1', 'max:100'];
        }

        return $rules;
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->audit->meta());
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules(true));
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return $this->attempt(fn () => $this->audit->trail(
            $request->user()->tenant_id,
            $validated,
            $perPage
        ));
    }

    public function show(Request $request, string $audit): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->audit->show($request->user()->tenant_id, $audit));
    }

    public function report(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules());

        return $this->attempt(function () use ($request, $validated) {
            $tenantId = $request->user()->tenant_id;
            $report = $this->audit->report($tenantId, $validated);
            $this->audit->recordAction($tenantId, $request->user(), 'audit_report_generated', 'audit_report', null, null, [
                'date_from' => $report['filters']['date_from'] ?? null,
                'date_to' => $report['filters']['date_to'] ?? null,
                'total_actions' => $report['summary']['total_actions'] ?? 0,
                'reason' => 'Certificate audit report generated.',
            ]);

            return $report;
        });
    }

    public function export(Request $request)
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules() + [
            'format' => ['sometimes', 'nullable', Rule::in(['csv', 'xlsx', 'pdf'])],
        ]);
        $format = $validated['format'] ?? 'csv';
        unset($validated['format']);
        $tenantId = $request->user()->tenant_id;
        $report = $this->audit->report($tenantId, $validated);
        $export = $this->audit->reportExportData($report);
        $this->audit->recordAction($tenantId, $request->user(), 'audit_exported', 'audit_report', null, null, [
            'date_from' => $report['filters']['date_from'] ?? null,
            'date_to' => $report['filters']['date_to'] ?? null,
            'format' => $format,
            'total_actions' => $report['summary']['total_actions'] ?? 0,
            'reason' => 'Certificate audit trail exported as '.$format.'.',
        ]);

        if ($format === 'pdf') {
            return response()->json([
                'status' => 'success',
                'data' => array_merge($report, [
                    'headers' => $export['headers'],
                    'rows' => $export['rows'],
                    'print_html' => $this->audit->auditPrintHtml($report),
                    'generated_at' => now()->toIso8601String(),
                ]),
            ]);
        }

        $filename = 'certificate_audit_trail_'.now()->format('Ymd_His').'.'.$format;
        if ($format === 'xlsx') {
            $path = $this->sheets->buildXlsx($export['headers'], $export['rows']);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response($this->sheets->csvBytes($export['headers'], $export['rows']), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->audit->verifyChain($request->user()->tenant_id));
    }
}
