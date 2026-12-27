<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateDistribution;
use App\Models\CertificateIssueBatch;
use App\Models\CertificateIssueBatchItem;
use App\Models\CertificateIssuance;
use App\Models\CertificateTemplate;
use App\Services\Certificate\CertificateBulkService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 2: Bulk Certificate Issue - recipient groups (class/section, event participants, Excel/CSV import, manual select, custom group), common and variable field mapping, sample/all preview, batch creation and background-friendly chunk processing with progress bar, failed item list and retry, batch tracking and bulk distribution (ZIP download as print-ready HTML files, single combined print HTML, per-recipient email, app notifications).')]
class CertificateBulkController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateBulkService $bulk
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->bulk->meta($request->user()->tenant_id));
    }

    public function recipientsPreview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'source_type' => ['sometimes', Rule::in(array_keys(CertificateIssueBatch::SOURCE_TYPES))],
            'school_class_id' => ['sometimes', 'nullable', 'uuid'],
            'class_id' => ['sometimes', 'nullable', 'uuid'],
            'school_section_id' => ['sometimes', 'nullable', 'uuid'],
            'section_id' => ['sometimes', 'nullable', 'uuid'],
            'event_id' => ['sometimes', 'nullable', 'uuid'],
            'participant_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'recipients' => ['sometimes', 'nullable', 'array'],
            'recipients.*' => ['array'],
            'student_ids' => ['sometimes', 'nullable'],
            'file' => ['sometimes', 'nullable', 'file', 'max:20480'],
        ]);
        $file = $request->file('file');
        unset($validated['file']);

        return $this->attempt(
            fn () => $this->bulk->recipientsPreview($request->user()->tenant_id, $validated, $file)
        );
    }

    public function importTemplate(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->bulk->importTemplate());
    }

    public function importPreview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:20480'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $file = $request->file('file');

        return $this->attempt(
            fn () => $this->bulk->importPreview(
                $request->user()->tenant_id,
                $file,
                $validated['certificate_type_id'] ?? null
            )
        );
    }

    protected function previewRules(): array
    {
        return [
            'certificate_type_id' => ['required', 'uuid'],
            'template_id' => ['sometimes', 'nullable', 'uuid'],
            'source_type' => ['sometimes', Rule::in(array_keys(CertificateIssueBatch::SOURCE_TYPES))],
            'school_class_id' => ['sometimes', 'nullable', 'uuid'],
            'class_id' => ['sometimes', 'nullable', 'uuid'],
            'school_section_id' => ['sometimes', 'nullable', 'uuid'],
            'section_id' => ['sometimes', 'nullable', 'uuid'],
            'event_id' => ['sometimes', 'nullable', 'uuid'],
            'participant_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'recipients' => ['sometimes', 'nullable', 'array'],
            'recipients.*' => ['array'],
            'student_ids' => ['sometimes', 'nullable'],
            'common_fields' => ['sometimes', 'nullable', 'array'],
            'language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'date_format' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssuance::DATE_FORMATS))],
            'issue_date' => ['sometimes', 'nullable', 'date'],
            'backdate_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'mode' => ['sometimes', Rule::in(['sample', 'all'])],
            'sample_size' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function preview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->previewRules());

        return $this->attempt(
            fn () => $this->bulk->preview($request->user()->tenant_id, $validated, $request->user())
        );
    }

    public function batchesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssueBatch::STATUSES))],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'source_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssueBatch::SOURCE_TYPES))],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->bulk->listBatches(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function batchStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'certificate_type_id' => ['required', 'uuid'],
            'template_id' => ['sometimes', 'nullable', 'uuid'],
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'source_type' => ['required', Rule::in(array_keys(CertificateIssueBatch::SOURCE_TYPES))],
            'source_reference' => ['sometimes', 'nullable', 'array'],
            'recipients' => ['required', 'array', 'min:1'],
            'recipients.*' => ['array'],
            'common_fields' => ['sometimes', 'nullable', 'array'],
            'language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'date_format' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssuance::DATE_FORMATS))],
            'issue_date' => ['sometimes', 'nullable', 'date'],
            'backdate_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'file_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        return $this->attempt(
            fn () => $this->bulk->createBatch($request->user()->tenant_id, $validated, $request->user()),
            'Bulk certificate batch created.',
            201
        );
    }

    public function batchShow(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->bulk->showBatch($request->user()->tenant_id, $batch));
    }

    public function batchItems(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssueBatchItem::STATUSES))],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return $this->success($this->bulk->listBatchItems(
            $request->user()->tenant_id,
            $batch,
            $validated,
            (int) ($validated['per_page'] ?? 50)
        ));
    }

    public function batchProcess(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->attempt(
            fn () => $this->bulk->processBatch(
                $request->user()->tenant_id,
                $batch,
                (int) ($validated['limit'] ?? 25),
                $request->user()
            )
        );
    }

    public function batchProgress(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->bulk->batchProgress($request->user()->tenant_id, $batch));
    }

    public function batchFailedItems(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->bulk->failedItems($request->user()->tenant_id, $batch));
    }

    public function batchRetry(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        return $this->attempt(
            fn () => $this->bulk->retryFailed(
                $request->user()->tenant_id,
                $batch,
                (int) ($validated['limit'] ?? 100),
                $request->user()
            ),
            'Failed batch items retried.'
        );
    }

    public function batchCancel(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->attempt(
            fn () => $this->bulk->cancelBatch(
                $request->user()->tenant_id,
                $batch,
                $request->user(),
                $validated['reason'] ?? null
            ),
            'Bulk certificate batch cancelled.'
        );
    }

    public function distributeZip(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->bulk->distributeZip($request->user()->tenant_id, $batch, $request->user()),
            'Batch certificate ZIP package generated.'
        );
    }

    public function distributeSinglePdf(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->bulk->distributeSinglePdf($request->user()->tenant_id, $batch, $request->user()),
            'Combined print-ready certificate document generated.'
        );
    }

    public function distributeEmail(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->bulk->distributeEmail($request->user()->tenant_id, $batch, $request->user()),
            'Batch email distribution processed.'
        );
    }

    public function distributeApp(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->bulk->distributeApp($request->user()->tenant_id, $batch, $request->user()),
            'Batch app notification distribution processed.'
        );
    }

    public function distributionsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'batch_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_issuance_id' => ['sometimes', 'nullable', 'uuid'],
            'distribution_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateDistribution::TYPES))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateDistribution::STATUSES))],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->bulk->listDistributions(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function distributionShow(Request $request, string $distribution): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->bulk->showDistribution($request->user()->tenant_id, $distribution));
    }
}
