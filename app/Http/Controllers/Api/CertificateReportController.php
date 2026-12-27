<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateIssuance;
use App\Models\CertificateVerificationLog;
use App\Services\Certificate\CertificateReportService;
use App\Services\Library\SpreadsheetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 4: Certificate Reports - issue report, verification report, official certificate register with CSV/XLSX/PDF export and bound-register print.', weight: 131)]
class CertificateReportController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateReportService $reports,
        protected SpreadsheetService $sheets
    ) {
    }

    protected function issueFilterRules(): array
    {
        return [
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'recipient_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssuance::RECIPIENT_TYPES))],
            'status' => ['sometimes', 'nullable', Rule::in(['issued', 'revoked'])],
        ];
    }

    protected function verificationFilterRules(): array
    {
        return [
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'result' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateVerificationLog::RESULTS))],
            'source' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateVerificationLog::SOURCES))],
            'method' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateVerificationLog::METHODS))],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    protected function registerFilterRules(bool $withPagination = false): array
    {
        $rules = [
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'recipient_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssuance::RECIPIENT_TYPES))],
            'status' => ['sometimes', 'nullable', Rule::in(['issued', 'revoked'])],
            'class_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'department' => ['sometimes', 'nullable', 'string', 'max:120'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
        ];
        if ($withPagination) {
            $rules['per_page'] = ['sometimes', 'integer', 'min:1', 'max:100'];
        }

        return $rules;
    }

    protected function exportFormatRules(): array
    {
        return ['format' => ['sometimes', 'nullable', Rule::in(['csv', 'xlsx', 'pdf'])]];
    }

    protected function binaryExport(string $basename, string $format, array $headers, array $rows)
    {
        $filename = $basename.'_'.now()->format('Ymd_His').'.'.$format;
        if ($format === 'xlsx') {
            $path = $this->sheets->buildXlsx($headers, $rows);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response($this->sheets->csvBytes($headers, $rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function issue(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->issueFilterRules());

        return $this->attempt(fn () => $this->reports->issueReport($request->user()->tenant_id, $validated));
    }

    public function issueExport(Request $request)
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->issueFilterRules() + $this->exportFormatRules());
        $format = $validated['format'] ?? 'csv';
        unset($validated['format']);
        $tenantId = $request->user()->tenant_id;
        $export = $this->reports->issueExportData($tenantId, $validated);
        if ($format === 'pdf') {
            $report = $this->reports->issueReport($tenantId, $validated);
            $printHtml = $this->reports->issuePrintHtml($tenantId, $report, $export);

            return response()->json([
                'status' => 'success',
                'data' => array_merge($export, [
                    'summary' => $report['summary'],
                    'filters' => $report['filters'],
                    'print_html' => $printHtml,
                    'generated_at' => now()->toIso8601String(),
                ]),
            ]);
        }

        return $this->binaryExport('certificate_issue_report', $format, $export['headers'], $export['rows']);
    }

    public function verification(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->verificationFilterRules());

        return $this->attempt(fn () => $this->reports->verificationReport($request->user()->tenant_id, $validated));
    }

    public function verificationExport(Request $request)
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->verificationFilterRules() + $this->exportFormatRules());
        $format = $validated['format'] ?? 'csv';
        unset($validated['format']);
        $tenantId = $request->user()->tenant_id;
        $export = $this->reports->verificationExportData($tenantId, $validated);
        if ($format === 'pdf') {
            $report = $this->reports->verificationReport($tenantId, $validated);
            $printHtml = $this->reports->verificationPrintHtml($tenantId, $report, $export);

            return response()->json([
                'status' => 'success',
                'data' => array_merge($export, [
                    'summary' => $report['summary'],
                    'filters' => $report['filters'],
                    'print_html' => $printHtml,
                    'generated_at' => now()->toIso8601String(),
                ]),
            ]);
        }

        return $this->binaryExport('certificate_verification_report', $format, $export['headers'], $export['rows']);
    }

    public function register(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->registerFilterRules(true));
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return $this->attempt(fn () => $this->reports->register($request->user()->tenant_id, $validated, $perPage));
    }

    public function registerExport(Request $request)
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->registerFilterRules() + $this->exportFormatRules());
        $format = $validated['format'] ?? 'csv';
        unset($validated['format']);
        $tenantId = $request->user()->tenant_id;
        $export = $this->reports->registerExportData($tenantId, $validated);
        if ($format === 'pdf') {
            $printHtml = $this->reports->registerPrintHtml($tenantId, $validated, $export);

            return response()->json([
                'status' => 'success',
                'data' => array_merge($export, [
                    'print_html' => $printHtml,
                    'generated_at' => now()->toIso8601String(),
                ]),
            ]);
        }

        return $this->binaryExport('official_certificate_register', $format, $export['headers'], $export['rows']);
    }

    public function registerPrint(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->registerFilterRules());
        $tenantId = $request->user()->tenant_id;
        $export = $this->reports->registerExportData($tenantId, $validated);
        $printHtml = $this->reports->registerPrintHtml($tenantId, $validated, $export);

        return $this->success([
            'headers' => $export['headers'],
            'rows' => $export['rows'],
            'total' => $export['total'],
            'filters' => $export['filters'],
            'print_html' => $printHtml,
            'generated_at' => now()->toIso8601String(),
        ]);
    }
}
