<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateIssueApproval;
use App\Models\CertificateIssuance;
use App\Models\CertificateIssuanceSignature;
use App\Models\CertificateTemplate;
use App\Services\Certificate\CertificateIssueService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 2: Certificate Issue - individual certificate issue wizard (type, template, recipient search, dynamic/manual/custom fields, preview, issue date with backdate/future scheduling, authority snapshot), issue approval workflow (principal/academic committee/configured approvers with approve/reject reasons and notifications), multi-signature support, number lookup, print payload and issuance listing.')]
class CertificateIssueController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateIssueService $issues
    ) {
    }

    protected function issueRules(): array
    {
        return [
            'certificate_type_id' => ['required', 'uuid'],
            'template_id' => ['sometimes', 'nullable', 'uuid'],
            'recipient_type' => ['sometimes', Rule::in(array_keys(CertificateIssuance::RECIPIENT_TYPES))],
            'recipient_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'recipient_code' => ['sometimes', 'nullable', 'string', 'max:100'],
            'recipient_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recipient_name_en' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recipient_name_bn' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recipient_email' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recipient_mobile' => ['sometimes', 'nullable', 'string', 'max:50'],
            'recipient_class' => ['sometimes', 'nullable', 'string', 'max:100'],
            'recipient_section' => ['sometimes', 'nullable', 'string', 'max:80'],
            'recipient_roll' => ['sometimes', 'nullable', 'string', 'max:50'],
            'recipient_designation' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recipient_department' => ['sometimes', 'nullable', 'string', 'max:150'],
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'email' => ['sometimes', 'nullable', 'string', 'max:150'],
            'mobile' => ['sometimes', 'nullable', 'string', 'max:50'],
            'class_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'section_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'roll_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'field_values' => ['sometimes', 'nullable', 'array'],
            'common_fields' => ['sometimes', 'nullable', 'array'],
            'language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'date_format' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssuance::DATE_FORMATS))],
            'issue_date' => ['sometimes', 'nullable', 'date'],
            'backdate_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }

    protected function canAccessApprovals(Request $request): bool
    {
        $user = $request->user();
        if ($this->canManageCertificates($user)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'principal',
            'vice_principal',
            'academic_coordinator',
            'academic_committee',
            'school_admin',
            'admin',
            'super_admin',
            'tenant_admin',
        ]);
    }

    protected function denyUnlessCertificateApprover(Request $request, string $message = 'You are not allowed to approve certificates.'): ?JsonResponse
    {
        if (! $this->canAccessApprovals($request)) {
            return $this->certificateError($message, 403);
        }

        return null;
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->issues->meta($request->user()->tenant_id));
    }

    public function recipientsSearch(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'q' => ['sometimes', 'nullable', 'string', 'max:150'],
            'type' => ['sometimes', 'nullable', Rule::in(['all', 'student', 'staff'])],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->issues->recipientsSearch($request->user()->tenant_id, $validated));
    }

    public function preview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->issueRules());

        return $this->attempt(
            fn () => $this->issues->preview($request->user()->tenant_id, $validated, $request->user(), 'individual')
        );
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->issueRules());

        return $this->attempt(
            fn () => $this->issues->issuancePayload(
                $this->issues->createIssuance($request->user()->tenant_id, $validated, $request->user(), 'individual'),
                false
            ),
            'Certificate issue request processed.',
            201
        );
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssuance::STATUSES))],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'source' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssuance::SOURCES))],
            'recipient_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssuance::RECIPIENT_TYPES))],
            'batch_id' => ['sometimes', 'nullable', 'uuid'],
            'request_id' => ['sometimes', 'nullable', 'uuid'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->issues->listIssuances(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function byNumber(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'number' => ['required', 'string', 'max:120'],
        ]);

        return $this->success($this->issues->findByNumber($request->user()->tenant_id, $validated['number']));
    }

    public function show(Request $request, string $issuance): JsonResponse
    {
        $this->ensureCertificateTenant($request, $request->user()->tenant_id);

        return $this->attempt(
            fn () => $this->issues->showIssuance($request->user()->tenant_id, $issuance, $request->user(), true)
        );
    }

    public function print(Request $request, string $issuance): JsonResponse
    {
        $this->ensureCertificateTenant($request, $request->user()->tenant_id);

        return $this->attempt(
            fn () => $this->issues->printIssuance($request->user()->tenant_id, $issuance, $request->user())
        );
    }

    public function signatureStore(Request $request, string $issuance): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'signer_type' => ['sometimes', Rule::in(array_keys(CertificateIssuanceSignature::SIGNER_TYPES))],
            'signer_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:150'],
            'organization' => ['sometimes', 'nullable', 'string', 'max:150'],
            'signature_image_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'certificate_signature_id' => ['sometimes', 'nullable', 'uuid'],
            'user_id' => ['sometimes', 'nullable', 'uuid'],
            'sequence' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'is_primary' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ]);

        return $this->attempt(
            fn () => $this->issues->addSignature($request->user()->tenant_id, $issuance, $validated, $request->user()),
            'Certificate signature added.',
            201
        );
    }

    public function signatureDestroy(Request $request, string $issuance, string $signature): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->issues->removeSignature($request->user()->tenant_id, $issuance, $signature, $request->user()),
            'Certificate signature removed.'
        );
    }

    public function approvalsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateApprover($request, 'You are not allowed to view certificate approvals.')) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssueApproval::STATUSES))],
            'certificate_issuance_id' => ['sometimes', 'nullable', 'uuid'],
            'mine' => ['sometimes', 'nullable', 'boolean'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->issues->listApprovals(
            $request->user()->tenant_id,
            $validated,
            $request->user(),
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function approve(Request $request, string $approval): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateApprover($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'comments' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'decision_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->issues->approve($request->user()->tenant_id, $approval, $validated, $request->user()),
            'Certificate approved.'
        );
    }

    public function reject(Request $request, string $approval): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateApprover($request, 'You are not allowed to reject certificates.')) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'comments' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'decision_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->issues->reject($request->user()->tenant_id, $approval, $validated, $request->user()),
            'Certificate rejected.'
        );
    }
}
