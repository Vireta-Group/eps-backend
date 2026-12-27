<?php

namespace App\Services\Certificate;

use App\Models\CertificateIssueApproval;
use App\Models\CertificateIssuance;
use App\Models\CertificateIssuanceSignature;
use App\Models\CertificateRequest;
use App\Models\CertificateSignature;
use App\Models\CertificateTemplate;
use App\Models\CertificateType;
use App\Models\Student;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateIssueHelpers;
use App\Services\Notifications\NotificationEngine;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CertificateIssueService
{
    use CertificateIssueHelpers;

    public function __construct(
        protected CertificateTemplateService $templates,
        protected CertificateTypeService $types,
        protected CertificateNumberService $numbers,
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher,
        protected CertificateQrService $qr
    ) {
    }

    public function meta(string $tenantId): array
    {
        $this->types->ensureDefaultTypes($tenantId);
        $defaultFormat = $this->numbers->ensureDefaultFormat($tenantId);
        $certificateTypes = CertificateType::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (CertificateType $type) => [
                'id' => $type->id,
                'name' => $type->name,
                'code' => $type->code,
                'system_key' => $type->system_key,
                'approval_required' => (bool) $type->approval_required,
                'approver_roles' => $this->certificateApprovalRoles($type),
                'fee_required' => (bool) $type->fee_required,
                'fee_amount' => $type->fee_amount !== null ? (float) $type->fee_amount : null,
                'default_template_id' => $type->default_template_id,
            ])->values()->all();
        $templates = CertificateTemplate::where('tenant_id', $tenantId)
            ->where('status', 'published')
            ->orderBy('name')
            ->get(['id', 'name', 'certificate_type_id', 'canvas_size', 'version', 'default_language'])
            ->map(fn (CertificateTemplate $template) => [
                'id' => $template->id,
                'name' => $template->name,
                'certificate_type_id' => $template->certificate_type_id,
                'canvas_size' => $template->canvas_size,
                'version' => (int) $template->version,
                'default_language' => $template->default_language,
            ])->values()->all();

        return [
            'recipient_types' => CertificateIssuance::RECIPIENT_TYPES,
            'sources' => CertificateIssuance::SOURCES,
            'statuses' => CertificateIssuance::STATUSES,
            'date_formats' => CertificateIssuance::DATE_FORMATS,
            'languages' => CertificateTemplate::LANGUAGES,
            'signer_types' => CertificateIssuanceSignature::SIGNER_TYPES,
            'approval_statuses' => CertificateIssueApproval::STATUSES,
            'certificate_types' => $certificateTypes,
            'templates' => $templates,
            'default_number_format' => [
                'id' => $defaultFormat->id,
                'name' => $defaultFormat->name,
                'format_type' => $defaultFormat->format_type,
                'prefix' => $defaultFormat->prefix,
                'padding' => (int) $defaultFormat->padding,
            ],
        ];
    }

    public function recipientsSearch(string $tenantId, array $filters = []): array
    {
        $search = trim((string) ($filters['search'] ?? $filters['q'] ?? ''));
        $type = in_array($filters['type'] ?? 'all', ['all', 'student', 'staff'], true) ? $filters['type'] : 'all';
        $limit = (int) ($filters['limit'] ?? 25);

        return $this->certificateSearchRecipients($tenantId, $search, $type, $limit);
    }

    public function resolveIssueContext(string $tenantId, array $input, User $actor, string $source = 'individual'): array
    {
        $this->types->ensureDefaultTypes($tenantId);
        $type = $this->findCertificateType($tenantId, (string) ($input['certificate_type_id'] ?? ''));
        if (! $type->is_active) {
            $this->fail('certificate_type_id', 'Selected certificate type is inactive.');
        }
        $this->certificateAssertCanIssue($type, $actor);

        $template = $this->certificateResolveTemplate($tenantId, $type, $input['template_id'] ?? null);
        $language = $this->certificateNormalizeLanguage($input['language'] ?? null, $template?->default_language ?: 'bn');
        $dateFormat = (string) ($input['date_format'] ?? 'bn');
        if (! array_key_exists($dateFormat, CertificateIssuance::DATE_FORMATS)) {
            $dateFormat = 'bn';
        }

        $today = now()->startOfDay();
        $issueDateRaw = $input['issue_date'] ?? null;
        if ($issueDateRaw === null || trim((string) $issueDateRaw) === '') {
            $issueDate = $today->copy();
        } else {
            try {
                $issueDate = Carbon::parse((string) $issueDateRaw)->startOfDay();
            } catch (\Throwable $e) {
                $this->fail('issue_date', 'Issue date must be a valid date.');
            }
        }
        $isBackdated = $issueDate->lt($today);
        $isFuture = $issueDate->gt($today);
        $backdateReason = trim((string) ($input['backdate_reason'] ?? ''));
        if ($isBackdated) {
            if (! $this->certificateIsAdmin($actor)) {
                $this->fail('issue_date', 'Only administrators have permission to issue backdated certificates.');
            }
            if ($backdateReason === '') {
                $this->fail('backdate_reason', 'A reason is required when issuing a backdated certificate.');
            }
        } else {
            $backdateReason = '';
        }

        $recipientType = (string) ($input['recipient_type'] ?? 'student');
        if (! array_key_exists($recipientType, CertificateIssuance::RECIPIENT_TYPES)) {
            $this->fail('recipient_type', 'Invalid recipient type selected.');
        }
        $override = array_merge($input, [
            'recipient_name' => $input['recipient_name'] ?? ($input['name'] ?? null),
            'recipient_email' => $input['recipient_email'] ?? ($input['email'] ?? null),
            'recipient_mobile' => $input['recipient_mobile'] ?? ($input['mobile'] ?? null),
            'recipient_class' => $input['recipient_class'] ?? ($input['class_name'] ?? null),
            'recipient_section' => $input['recipient_section'] ?? ($input['section_name'] ?? null),
            'recipient_roll' => $input['recipient_roll'] ?? ($input['roll_number'] ?? null),
        ]);
        $recipient = $this->certificateResolveRecipient(
            $tenantId,
            $recipientType,
            isset($input['recipient_id']) ? (string) $input['recipient_id'] : null,
            isset($input['recipient_code']) ? (string) $input['recipient_code'] : null,
            $override
        );

        $auto = $this->certificateAutoFieldValues($recipient);
        $inputFields = is_array($input['field_values'] ?? null) ? $input['field_values'] : [];
        if (is_array($input['common_fields'] ?? null)) {
            $inputFields = array_merge($input['common_fields'], $inputFields);
        }
        $fieldValues = $this->certificateNormalizeFieldValues($type, $inputFields, $auto);
        $authority = $this->certificateAuthoritySnapshot($tenantId, $type);
        $approvalRequired = (bool) $type->approval_required;
        $approverRoles = $approvalRequired ? $this->certificateApprovalRoles($type) : [];

        return [
            'type' => $type,
            'template' => $template,
            'template_snapshot' => $this->certificateTemplateSnapshot($template),
            'language' => $language,
            'date_format' => $dateFormat,
            'issue_date' => $issueDate,
            'issue_date_text' => $this->certificateFormatDate($issueDate, $dateFormat),
            'is_backdated' => $isBackdated,
            'is_future' => $isFuture,
            'backdate_reason' => $backdateReason,
            'recipient' => $recipient,
            'field_values' => $fieldValues,
            'authority' => $authority,
            'approval_required' => $approvalRequired,
            'approver_roles' => $approverRoles,
            'source' => $source,
            'batch_id' => $input['batch_id'] ?? null,
            'request_id' => $input['request_id'] ?? null,
            'notes' => $input['notes'] ?? null,
            'metadata' => is_array($input['metadata'] ?? null) ? $input['metadata'] : [],
        ];
    }

    public function preview(string $tenantId, array $input, User $actor, string $source = 'individual'): array
    {
        $ctx = $this->resolveIssueContext($tenantId, $input, $actor, $source);
        $type = $ctx['type'];
        $language = $ctx['language'];
        $template = $this->certificateTemplateFromSnapshot($tenantId, $type, $ctx['template'], $ctx['template_snapshot'], $language);
        $issueDateText = $ctx['issue_date_text'];
        $previewNumber = 'PREVIEW-'.$ctx['issue_date']->year.'-0001';
        $variables = $this->certificateBuildVariables(
            $tenantId,
            $type,
            $template,
            $ctx['recipient'],
            $ctx['field_values'],
            $ctx['authority'],
            $language,
            $ctx['issue_date']->format('Y-m-d'),
            $ctx['date_format'],
            $issueDateText,
            null,
            $this->certificateVerifyUrl($previewNumber)
        );
        $variables['certificate_number'] = $previewNumber;
        $html = $this->templates->renderTemplateHtml($template, $variables, $language);

        return [
            'certificate_type' => [
                'id' => $type->id,
                'name' => $type->name,
                'code' => $type->code,
                'system_key' => $type->system_key,
            ],
            'template' => [
                'id' => $ctx['template']?->id,
                'name' => $template->name,
                'version' => (int) ($ctx['template']?->version ?: 1),
                'canvas_size' => $template->canvas_size,
                'width_mm' => (float) $template->width_mm,
                'height_mm' => (float) $template->height_mm,
                'language' => $language,
            ],
            'recipient' => $ctx['recipient'],
            'field_values' => $ctx['field_values'],
            'language' => $language,
            'date_format' => $ctx['date_format'],
            'date_format_label' => CertificateIssuance::DATE_FORMATS[$ctx['date_format']] ?? $ctx['date_format'],
            'issue_date' => $ctx['issue_date']->format('Y-m-d'),
            'issue_date_text' => $issueDateText,
            'is_backdated' => $ctx['is_backdated'],
            'is_future' => $ctx['is_future'],
            'approval_required' => $ctx['approval_required'],
            'approver_roles' => $ctx['approver_roles'],
            'authority' => $ctx['authority'],
            'variables' => $variables,
            'html' => $html,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function createIssuance(
        string $tenantId,
        array $input,
        User $actor,
        string $source = 'individual',
        ?string $batchId = null,
        ?string $requestId = null
    ): CertificateIssuance {
        if (! array_key_exists($source, CertificateIssuance::SOURCES)) {
            $source = 'individual';
        }
        if ($batchId !== null) {
            $input['batch_id'] = $batchId;
        }
        if ($requestId !== null) {
            $input['request_id'] = $requestId;
        }
        $ctx = $this->resolveIssueContext($tenantId, $input, $actor, $source);
        $type = $ctx['type'];
        $recipient = $ctx['recipient'];
        $initialStatus = $ctx['approval_required'] ? 'pending_approval' : ($ctx['is_future'] ? 'scheduled' : 'scheduled');

        $issuance = DB::transaction(function () use ($tenantId, $ctx, $type, $recipient, $actor, $source, $input, $initialStatus) {
            $issuance = CertificateIssuance::create([
                'tenant_id' => $tenantId,
                'certificate_type_id' => $type->id,
                'template_id' => $ctx['template']?->id,
                'template_version' => $ctx['template']?->version,
                'template_snapshot' => $ctx['template_snapshot'],
                'status' => $initialStatus,
                'source' => $source,
                'batch_id' => $ctx['batch_id'] ?? null,
                'request_id' => $ctx['request_id'] ?? null,
                'recipient_type' => $recipient['recipient_type'],
                'recipient_id' => $recipient['recipient_id'] ?? null,
                'recipient_code' => $recipient['recipient_code'] ?? null,
                'recipient_name' => $recipient['recipient_name'],
                'recipient_name_en' => $recipient['recipient_name_en'] ?? null,
                'recipient_name_bn' => $recipient['recipient_name_bn'] ?? null,
                'recipient_class' => $recipient['recipient_class'] ?? null,
                'recipient_section' => $recipient['recipient_section'] ?? null,
                'recipient_roll' => $recipient['recipient_roll'] !== null ? (string) $recipient['recipient_roll'] : null,
                'recipient_designation' => $recipient['recipient_designation'] ?? null,
                'recipient_department' => $recipient['recipient_department'] ?? null,
                'recipient_mobile' => $recipient['recipient_mobile'] ?? null,
                'recipient_email' => $recipient['recipient_email'] ?? null,
                'recipient_photo' => $recipient['recipient_photo'] ?? null,
                'recipient_snapshot' => $recipient['recipient_snapshot'] ?? null,
                'field_values' => $ctx['field_values'],
                'resolution_data' => [
                    'template_id' => $ctx['template']?->id,
                    'template_name' => $ctx['template']?->name,
                    'authority_captured_at' => $ctx['authority']['captured_at'] ?? null,
                    'recipient_type' => $recipient['recipient_type'],
                    'issue_date_raw' => $input['issue_date'] ?? null,
                ],
                'language' => $ctx['language'],
                'date_format' => $ctx['date_format'],
                'issue_date' => $ctx['issue_date']->format('Y-m-d'),
                'issue_date_text' => $ctx['issue_date_text'],
                'is_backdated' => $ctx['is_backdated'],
                'backdate_reason' => $ctx['is_backdated'] ? ($ctx['backdate_reason'] ?: null) : null,
                'backdated_by' => $ctx['is_backdated'] ? $actor->id : null,
                'authority_snapshot' => $ctx['authority'],
                'notes' => $ctx['notes'],
                'metadata' => $ctx['metadata'] ?? [],
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            if ($ctx['approval_required']) {
                $roles = $ctx['approver_roles'];
                $approval = CertificateIssueApproval::create([
                    'tenant_id' => $tenantId,
                    'certificate_issuance_id' => $issuance->id,
                    'step_order' => 1,
                    'approver_roles' => $roles,
                    'approver_role' => $roles[0] ?? 'principal',
                    'status' => 'pending',
                    'metadata' => ['requested_by' => $actor->id, 'requested_by_name' => $this->certificateDisplayName($actor)],
                ]);
                $this->syncLinkedRequestFromIssuance($issuance, 'pending_approval', $actor);
                $this->notifyApprovalRequested($issuance, $type, $approval, $actor);
            } elseif ($ctx['is_future']) {
                $this->syncLinkedRequestFromIssuance($issuance, 'scheduled', $actor);
            } else {
                $this->performIssue($issuance, $actor);
            }

            return $issuance->fresh();
        });

        $auditAction = $issuance->status === 'pending_approval'
            ? 'issue_requested'
            : ($issuance->status === 'scheduled' ? 'issue_scheduled' : null);
        if ($auditAction !== null) {
            $this->certificateLogAudit(
                $tenantId,
                $actor,
                $auditAction,
                'certificate_issuance',
                $issuance->id,
                null,
                [
                    'certificate_number' => $issuance->certificate_number,
                    'certificate_type_id' => $type->id,
                    'certificate_type' => $type->name,
                    'recipient_name' => $issuance->recipient_name,
                    'recipient_type' => $issuance->recipient_type,
                    'status' => $issuance->status,
                    'issue_date' => $issuance->issue_date?->format('Y-m-d') ?? (string) $issuance->issue_date,
                    'source' => $source,
                    'reason' => $auditAction === 'issue_requested' ? 'Approval required before issuance.' : 'Scheduled for future issue date.',
                ]
            );
        }

        return $issuance;
    }

    public function showIssuance(string $tenantId, string $id, ?User $viewer = null, bool $withHtml = true): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $id);
        if ($viewer) {
            $this->authorizeIssuanceView($issuance, $viewer);
        }
        $issuance->load([
            'certificateType:id,name,code',
            'template:id,name,version,canvas_size',
            'batch:id,batch_number,title',
            'request:id,request_number,status',
            'approvals',
            'signatures',
            'serialLog',
        ]);

        return $this->issuancePayload($issuance, $withHtml);
    }

    public function listIssuances(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateIssuance::where('tenant_id', $tenantId)
            ->with([
                'certificateType:id,name,code',
                'template:id,name,version,canvas_size',
                'batch:id,batch_number,title',
                'request:id,request_number,status',
            ]);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (! empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }
        if (! empty($filters['recipient_type'])) {
            $query->where('recipient_type', $filters['recipient_type']);
        }
        if (! empty($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }
        if (! empty($filters['request_id'])) {
            $query->where('request_id', $filters['request_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('issue_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('issue_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $pattern = '%'.$search.'%';
            $query->where(function ($where) use ($pattern) {
                $where->where('certificate_number', 'ilike', $pattern)
                    ->orWhere('recipient_name', 'ilike', $pattern)
                    ->orWhere('recipient_code', 'ilike', $pattern)
                    ->orWhere('recipient_email', 'ilike', $pattern);
            });
        }
        $query->orderByDesc('created_at')->orderByDesc('id');

        return $query->paginate($perPage)->through(fn (CertificateIssuance $issuance) => $this->issuancePayload($issuance, false));
    }

    public function findByNumber(string $tenantId, string $number): array
    {
        $lookup = $this->numbers->lookupNumber($tenantId, $number);
        if (! ($lookup['found'] ?? false) || empty($lookup['issuance']['id'])) {
            return [
                'found' => false,
                'certificate_number' => $lookup['certificate_number'] ?? $number,
                'issuance' => null,
                'serial_log' => $lookup['serial_log'] ?? null,
            ];
        }
        $issuance = CertificateIssuance::where('tenant_id', $tenantId)
            ->with([
                'certificateType:id,name,code',
                'template:id,name,version,canvas_size',
                'batch:id,batch_number,title',
                'request:id,request_number,status',
                'approvals',
                'signatures',
                'serialLog',
            ])
            ->find($lookup['issuance']['id']);

        return [
            'found' => $issuance !== null,
            'certificate_number' => $lookup['certificate_number'],
            'issuance' => $issuance ? $this->issuancePayload($issuance, true) : null,
            'serial_log' => $lookup['serial_log'] ?? null,
        ];
    }

    public function printIssuance(string $tenantId, string $id, ?User $viewer = null): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $id);
        if ($viewer) {
            $this->authorizeIssuanceView($issuance, $viewer);
        }
        if ($issuance->status !== 'issued') {
            $this->fail('issuance', 'Only issued certificates can be printed.');
        }
        $issuance->load(['certificateType:id,name,code', 'template:id,name,version,canvas_size', 'signatures']);

        return $this->printPayload($issuance);
    }

    public function addSignature(string $tenantId, string $issuanceId, array $data, User $actor): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $issuanceId);
        if (in_array($issuance->status, ['issued', 'rejected'], true)) {
            $this->fail('issuance', 'Signatures cannot be modified after the certificate is issued or rejected.');
        }
        $signerType = (string) ($data['signer_type'] ?? 'internal');
        if (! array_key_exists($signerType, CertificateIssuanceSignature::SIGNER_TYPES)) {
            $this->fail('signer_type', 'Invalid signer type selected.');
        }
        $signatureModel = null;
        if (! empty($data['certificate_signature_id'])) {
            $signatureModel = CertificateSignature::where('tenant_id', $tenantId)->find($data['certificate_signature_id']);
            if (! $signatureModel) {
                $this->fail('certificate_signature_id', 'Certificate signature asset not found in this school.');
            }
        }
        $userId = ! empty($data['user_id']) ? (string) $data['user_id'] : null;
        $user = null;
        if ($userId) {
            $user = User::where('tenant_id', $tenantId)->find($userId);
            if (! $user) {
                $this->fail('user_id', 'Signature user not found in this school.');
            }
        }
        $signerName = trim((string) ($data['signer_name'] ?? ($signatureModel?->signatory_name ?: ($user ? $this->certificateDisplayName($user) : ''))));
        if ($signerName === '') {
            $this->fail('signer_name', 'Signer name is required.');
        }
        $isPrimary = (bool) ($data['is_primary'] ?? false);
        $sequence = isset($data['sequence']) && $data['sequence'] !== null
            ? max(1, (int) $data['sequence'])
            : ((int) CertificateIssuanceSignature::where('tenant_id', $tenantId)
                ->where('certificate_issuance_id', $issuance->id)
                ->max('sequence')) + 1;

        $signature = DB::transaction(function () use ($tenantId, $issuance, $signerType, $signerName, $data, $signatureModel, $user, $sequence, $isPrimary, $actor) {
            if ($isPrimary) {
                CertificateIssuanceSignature::where('tenant_id', $tenantId)
                    ->where('certificate_issuance_id', $issuance->id)
                    ->update(['is_primary' => false]);
            }

            return CertificateIssuanceSignature::create([
                'tenant_id' => $tenantId,
                'certificate_issuance_id' => $issuance->id,
                'signer_type' => $signerType,
                'signer_name' => $signerName,
                'designation' => $data['designation'] ?? $signatureModel?->designation,
                'organization' => $data['organization'] ?? null,
                'signature_image_url' => $data['signature_image_url'] ?? $signatureModel?->image_url,
                'certificate_signature_id' => $signatureModel?->id,
                'user_id' => $user?->id,
                'sequence' => $sequence,
                'is_primary' => $isPrimary,
                'metadata' => array_merge(is_array($data['metadata'] ?? null) ? $data['metadata'] : [], [
                    'added_by' => $actor->id,
                    'added_by_name' => $this->certificateDisplayName($actor),
                ]),
            ]);
        });
        $issuance->update(['updated_by' => $actor->id]);

        return $this->signaturePayload($signature->fresh());
    }

    public function removeSignature(string $tenantId, string $issuanceId, string $signatureId, User $actor): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $issuanceId);
        if (in_array($issuance->status, ['issued', 'rejected'], true)) {
            $this->fail('issuance', 'Signatures cannot be modified after the certificate is issued or rejected.');
        }
        if (! Str::isUuid($signatureId)) {
            abort(404);
        }
        $signature = CertificateIssuanceSignature::where('tenant_id', $tenantId)
            ->where('certificate_issuance_id', $issuance->id)
            ->find($signatureId);
        if (! $signature) {
            abort(404);
        }
        $signature->delete();
        $issuance->update(['updated_by' => $actor->id]);

        return ['deleted' => true, 'id' => $signatureId];
    }

    public function listApprovals(string $tenantId, array $filters = [], ?User $actor = null, int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateIssueApproval::where('tenant_id', $tenantId)
            ->with([
                'issuance.certificateType:id,name,code',
                'decider:id,name_en,name_bn,email',
            ]);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['certificate_issuance_id'])) {
            $query->where('certificate_issuance_id', $filters['certificate_issuance_id']);
        }
        $mine = filter_var($filters['mine'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($mine && $actor) {
            $approvalList = $query->orderByDesc('created_at')->get()
                ->filter(fn (CertificateIssueApproval $approval) => $this->certificateUserCanApprove((array) ($approval->approver_roles ?? []), $actor))
                ->values()
                ->all();

            return $this->certificatePaginateCollection(
                array_map(fn (CertificateIssueApproval $approval) => $this->approvalPayload($approval), $approvalList),
                $perPage,
                (int) ($filters['page'] ?? 1)
            );
        }
        $query->orderByDesc('created_at');

        return $query->paginate($perPage)->through(fn (CertificateIssueApproval $approval) => $this->approvalPayload($approval));
    }

    public function approve(string $tenantId, string $id, array $data, User $actor): array
    {
        $approval = $this->findCertificateIssueApproval($tenantId, $id);
        if ($approval->status !== 'pending') {
            $this->fail('approval', 'This approval request has already been decided.');
        }
        if (! $this->certificateUserCanApprove((array) ($approval->approver_roles ?? []), $actor)) {
            $this->fail('permission', 'You do not have permission to approve this certificate.');
        }
        $comments = trim((string) ($data['comments'] ?? ($data['decision_reason'] ?? ($data['reason'] ?? ''))));
        $approval->loadMissing('issuance');
        $issuance = $approval->issuance;
        if (! $issuance) {
            abort(404);
        }
        $issuance->loadMissing('certificateType');

        $result = DB::transaction(function () use ($tenantId, $approval, $issuance, $actor, $comments) {
            $approval->update([
                'status' => 'approved',
                'decided_by' => $actor->id,
                'decided_by_name' => $this->certificateDisplayName($actor),
                'decision_reason' => $comments !== '' ? $comments : null,
                'decided_at' => now(),
            ]);
            $updated = $issuance;
            if (in_array($issuance->status, ['pending_approval', 'scheduled'], true)) {
                $updated = $this->scheduleOrIssue($issuance, $actor);
            } else {
                $updated = $issuance->fresh();
            }
            $this->notifyApprovalApproved($updated, $approval, $actor, $comments);

            return $updated;
        });

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'issue_approved',
            'certificate_issuance',
            $result->id,
            null,
            [
                'approval_id' => $approval->id,
                'certificate_number' => $result->certificate_number,
                'certificate_type_id' => $approval->issuance?->certificate_type_id,
                'recipient_name' => $result->recipient_name,
                'status' => $result->status,
                'decision' => 'approved',
                'reason' => $comments !== '' ? $comments : null,
            ]
        );

        return [
            'approval' => $this->approvalPayload($approval->fresh(['decider:id,name_en,name_bn,email', 'issuance.certificateType:id,name,code'])),
            'issuance' => $this->issuancePayload($result->fresh(['certificateType:id,name,code', 'template:id,name,version,canvas_size', 'approvals', 'signatures']), false),
        ];
    }

    public function reject(string $tenantId, string $id, array $data, User $actor): array
    {
        $approval = $this->findCertificateIssueApproval($tenantId, $id);
        if ($approval->status !== 'pending') {
            $this->fail('approval', 'This approval request has already been decided.');
        }
        if (! $this->certificateUserCanApprove((array) ($approval->approver_roles ?? []), $actor)) {
            $this->fail('permission', 'You do not have permission to reject this certificate.');
        }
        $reason = trim((string) ($data['reason'] ?? ($data['comments'] ?? ($data['decision_reason'] ?? ''))));
        if ($reason === '') {
            $this->fail('reason', 'Rejection reason is required.');
        }
        $approval->loadMissing('issuance');
        $issuance = $approval->issuance;
        if (! $issuance) {
            abort(404);
        }
        $issuance->loadMissing('certificateType');

        $result = DB::transaction(function () use ($tenantId, $approval, $issuance, $actor, $reason) {
            $approval->update([
                'status' => 'rejected',
                'decided_by' => $actor->id,
                'decided_by_name' => $this->certificateDisplayName($actor),
                'decision_reason' => $reason,
                'decided_at' => now(),
            ]);
            $issuance->update([
                'status' => 'rejected',
                'rejection_reason' => $reason,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'updated_by' => $actor->id,
            ]);
            $this->syncCertificateBatchItem($issuance, 'failed', $reason);
            $this->syncLinkedRequestFromIssuance($issuance, 'rejected', $actor, $reason);
            $this->notifyApprovalRejected($issuance, $approval, $actor, $reason);

            return $issuance->fresh();
        });

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'issue_rejected',
            'certificate_issuance',
            $result->id,
            null,
            [
                'approval_id' => $approval->id,
                'certificate_number' => $result->certificate_number,
                'recipient_name' => $result->recipient_name,
                'status' => $result->status,
                'decision' => 'rejected',
                'reason' => $reason,
            ]
        );

        return [
            'approval' => $this->approvalPayload($approval->fresh(['decider:id,name_en,name_bn,email', 'issuance.certificateType:id,name,code'])),
            'issuance' => $this->issuancePayload($result->fresh(['certificateType:id,name,code', 'template:id,name,version,canvas_size', 'approvals', 'signatures']), false),
        ];
    }

    public function processScheduled(?string $tenantId = null): array
    {
        $query = CertificateIssuance::where('status', 'scheduled')
            ->whereDate('issue_date', '<=', now()->toDateString())
            ->orderBy('issue_date');
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }
        $issuances = $query->get();
        $processed = 0;
        $failed = 0;
        $errors = [];
        foreach ($issuances as $issuance) {
            $processed++;
            try {
                $actor = $issuance->created_by ? User::find($issuance->created_by) : null;
                $this->performIssue($issuance, $actor);
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = [
                    'issuance_id' => $issuance->id,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return [
            'processed' => $processed,
            'issued' => $processed - $failed,
            'failed' => $failed,
            'errors' => array_slice($errors, 0, 50),
        ];
    }

    public function scheduleOrIssue(CertificateIssuance $issuance, ?User $actor = null): CertificateIssuance
    {
        $issueDate = $issuance->issue_date ? Carbon::parse($issuance->issue_date)->startOfDay() : now()->startOfDay();
        if ($issueDate->gt(now()->startOfDay())) {
            $issuance->update([
                'status' => 'scheduled',
                'updated_by' => $actor?->id,
            ]);
            $this->syncCertificateBatchItem($issuance, 'scheduled');
            $this->syncLinkedRequestFromIssuance($issuance, 'scheduled', $actor);
            $this->certificateLogAudit(
                $issuance->tenant_id,
                $actor,
                'issue_scheduled',
                'certificate_issuance',
                $issuance->id,
                null,
                [
                    'certificate_number' => $issuance->certificate_number,
                    'certificate_type_id' => $issuance->certificate_type_id,
                    'recipient_name' => $issuance->recipient_name,
                    'status' => 'scheduled',
                    'issue_date' => $issueDate->format('Y-m-d'),
                    'reason' => 'Scheduled for future issue date.',
                ]
            );

            return $issuance->fresh();
        }

        return $this->performIssue($issuance, $actor);
    }

    public function performIssue(CertificateIssuance $issuance, ?User $actor = null): CertificateIssuance
    {
        if ($issuance->status === 'issued' && $issuance->certificate_number) {
            return $issuance;
        }
        $issuance->loadMissing(['certificateType', 'template']);
        $type = $issuance->certificateType ?: CertificateType::where('tenant_id', $issuance->tenant_id)->find($issuance->certificate_type_id);
        if (! $type) {
            $this->fail('certificate_type_id', 'Certificate type not found in this school.');
        }

        $numberData = $this->numbers->generateNumber($issuance->tenant_id, $type, $actor);
        $authority = $this->certificateAuthoritySnapshot($issuance->tenant_id, $type);
        $language = $this->certificateNormalizeLanguage($issuance->language, 'bn');
        $template = $this->certificateTemplateFromSnapshot(
            $issuance->tenant_id,
            $type,
            $issuance->template,
            $issuance->template_snapshot,
            $language
        );
        $dateFormat = array_key_exists((string) $issuance->date_format, CertificateIssuance::DATE_FORMATS)
            ? (string) $issuance->date_format
            : 'bn';
        $issueDate = $issuance->issue_date ? Carbon::parse($issuance->issue_date) : now();
        $issueDateText = $this->certificateFormatDate($issueDate, $dateFormat);
        $number = $numberData['certificate_number'];
        $verifyUrl = $this->certificateVerifyUrl($number);
        $recipient = $this->recipientFromIssuance($issuance);
        $fieldValues = is_array($issuance->field_values) ? $issuance->field_values : [];

        $tamperPayload = $this->certificateTamperPayload(
            $issuance->tenant_id,
            $number,
            $type,
            $recipient,
            $issueDate->format('Y-m-d'),
            $verifyUrl,
            (string) ($template->name ?? '')
        );
        $tamperHash = $this->certificateTamperHashFromPayload($tamperPayload);
        $validityDays = (int) ($type->validity_period_days ?? 0);
        $expiryDate = $validityDays > 0 ? $issueDate->copy()->addDays($validityDays)->format('Y-m-d') : null;

        $variables = $this->certificateBuildVariables(
            $issuance->tenant_id,
            $type,
            $template,
            $recipient,
            $fieldValues,
            $authority,
            $language,
            $issueDate->format('Y-m-d'),
            $dateFormat,
            $issueDateText,
            $number,
            $verifyUrl
        );

        // Phase 3: QR payload includes certificate number, type, hashed recipient name,
        // issue/expiry date, issuing school, verification URL and tamper hash.
        $issuance->certificate_number = $number;
        $issuance->issue_date = $issueDate->format('Y-m-d');
        $issuance->expiry_date = $expiryDate;
        $issuance->verify_url = $verifyUrl;
        $issuance->tamper_hash = $tamperHash;
        $qrPayload = $this->qr->payloadStringForIssuance($issuance);
        $variables['qr_data'] = $qrPayload;
        $html = $this->templates->renderTemplateHtml($template, $variables, $language);

        $issuedBy = $actor ? $this->certificateDisplayName($actor) : ($issuance->issued_by_name ?: 'System');
        $metadata = is_array($issuance->metadata) ? $issuance->metadata : [];
        $metadata['number_generation'] = [
            'format_id' => $numberData['format_id'] ?? null,
            'format_name' => $numberData['format_name'] ?? null,
            'sequence_number' => $numberData['sequence_number'] ?? null,
            'year' => $numberData['year'] ?? null,
            'scope_key' => $numberData['scope_key'] ?? null,
            'reset_occurred' => $numberData['reset_occurred'] ?? false,
        ];
        $metadata['tamper_payload'] = $tamperPayload;

        $issuance->update([
            'certificate_number' => $number,
            'status' => 'issued',
            'issue_date' => $issueDate->format('Y-m-d'),
            'expiry_date' => $expiryDate,
            'issue_date_text' => $issueDateText,
            'authority_snapshot' => $authority,
            'verify_url' => $verifyUrl,
            'tamper_hash' => $tamperHash,
            'rendered_html' => $html,
            'issued_at' => now(),
            'issued_by' => $actor?->id ?: $issuance->issued_by,
            'issued_by_name' => $issuedBy,
            'metadata' => $metadata,
            'updated_by' => $actor?->id ?: $issuance->updated_by,
        ]);

        $this->numbers->recordSerialLog(
            $issuance->tenant_id,
            $numberData,
            $type,
            $issuance->id,
            $actor,
            now()
        );
        $freshIssuance = $issuance->fresh();
        try {
            $this->qr->generateForIssuance($freshIssuance, $actor);
        } catch (\Throwable $e) {
            // QR generation must not roll back an issued certificate.
        }
        $this->syncCertificateBatchItem($freshIssuance, 'issued');
        $this->syncLinkedRequestFromIssuance($freshIssuance, 'issued', $actor);
        $this->notifyIssued($freshIssuance, $type, $actor);

        $this->certificateLogAudit(
            $issuance->tenant_id,
            $actor,
            'issued',
            'certificate_issuance',
            $freshIssuance->id,
            null,
            [
                'certificate_number' => $freshIssuance->certificate_number,
                'certificate_type_id' => $type->id,
                'certificate_type' => $type->name,
                'recipient_type' => $freshIssuance->recipient_type,
                'recipient_name' => $freshIssuance->recipient_name,
                'issue_date' => $freshIssuance->issue_date?->format('Y-m-d') ?? (string) $freshIssuance->issue_date,
                'expiry_date' => $freshIssuance->expiry_date?->format('Y-m-d') ?? ($freshIssuance->expiry_date ? (string) $freshIssuance->expiry_date : null),
                'issued_by_name' => $freshIssuance->issued_by_name,
                'status' => 'issued',
                'verify_url' => $freshIssuance->verify_url,
                'tamper_hash' => $freshIssuance->tamper_hash,
                'source' => $freshIssuance->source,
                'reason' => $issuance->is_backdated ? ($issuance->backdate_reason ?: 'Backdated issuance.') : null,
            ]
        );

        if ($freshIssuance->tenant_id) {
            try {
                app(\App\Services\Certificate\CertificateBlockchainService::class)->autoAnchor(
                    (string) $freshIssuance->tenant_id,
                    $freshIssuance->id,
                    $actor
                );
            } catch (\Throwable) {
                // Optional blockchain auto-anchor must never break certificate issuance.
            }
        }

        return $freshIssuance;
    }

    // ===== Payloads =====

    public function issuancePayload(CertificateIssuance $issuance, bool $withHtml = false): array
    {
        $issuance->loadMissing(['certificateType:id,name,code,system_key', 'template:id,name,version,canvas_size', 'batch:id,batch_number,title', 'request:id,request_number,status']);
        $approvals = $issuance->relationLoaded('approvals')
            ? $issuance->approvals->map(fn (CertificateIssueApproval $approval) => $this->approvalPayload($approval))->values()->all()
            : null;
        $signatures = $issuance->relationLoaded('signatures')
            ? $issuance->signatures->map(fn (CertificateIssuanceSignature $signature) => $this->signaturePayload($signature))->values()->all()
            : null;

        $data = [
            'id' => $issuance->id,
            'tenant_id' => $issuance->tenant_id,
            'certificate_type_id' => $issuance->certificate_type_id,
            'certificate_type' => $issuance->certificateType ? [
                'id' => $issuance->certificateType->id,
                'name' => $issuance->certificateType->name,
                'code' => $issuance->certificateType->code,
                'system_key' => $issuance->certificateType->system_key,
            ] : null,
            'template_id' => $issuance->template_id,
            'template_version' => $issuance->template_version !== null ? (int) $issuance->template_version : null,
            'template' => $issuance->template ? [
                'id' => $issuance->template->id,
                'name' => $issuance->template->name,
                'version' => (int) $issuance->template->version,
                'canvas_size' => $issuance->template->canvas_size,
            ] : null,
            'certificate_number' => $issuance->certificate_number,
            'status' => $issuance->status,
            'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
            'source' => $issuance->source,
            'source_label' => CertificateIssuance::SOURCES[$issuance->source] ?? $issuance->source,
            'batch_id' => $issuance->batch_id,
            'batch_number' => $issuance->batch?->batch_number,
            'batch_title' => $issuance->batch?->title,
            'request_id' => $issuance->request_id,
            'request_number' => $issuance->request?->request_number,
            'recipient_type' => $issuance->recipient_type,
            'recipient_type_label' => CertificateIssuance::RECIPIENT_TYPES[$issuance->recipient_type] ?? $issuance->recipient_type,
            'recipient_id' => $issuance->recipient_id,
            'recipient_code' => $issuance->recipient_code,
            'recipient_name' => $issuance->recipient_name,
            'recipient_name_en' => $issuance->recipient_name_en,
            'recipient_name_bn' => $issuance->recipient_name_bn,
            'recipient_class' => $issuance->recipient_class,
            'recipient_section' => $issuance->recipient_section,
            'recipient_roll' => $issuance->recipient_roll,
            'recipient_designation' => $issuance->recipient_designation,
            'recipient_department' => $issuance->recipient_department,
            'recipient_mobile' => $issuance->recipient_mobile,
            'recipient_email' => $issuance->recipient_email,
            'recipient_photo' => $issuance->recipient_photo,
            'recipient_snapshot' => $issuance->recipient_snapshot,
            'field_values' => $issuance->field_values ?? [],
            'resolution_data' => $issuance->resolution_data,
            'language' => $issuance->language,
            'date_format' => $issuance->date_format,
            'date_format_label' => CertificateIssuance::DATE_FORMATS[$issuance->date_format] ?? $issuance->date_format,
            'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            'expiry_date' => $issuance->expiry_date?->format('Y-m-d'),
            'issue_date_text' => $issuance->issue_date_text,
            'is_backdated' => (bool) $issuance->is_backdated,
            'backdate_reason' => $issuance->backdate_reason,
            'backdated_by' => $issuance->backdated_by,
            'authority_snapshot' => $issuance->authority_snapshot,
            'verify_url' => $issuance->verify_url,
            'tamper_hash' => $issuance->tamper_hash,
            'print_ready' => $issuance->status === 'issued' && $issuance->rendered_html !== null,
            'issued_at' => $issuance->issued_at?->toIso8601String(),
            'issued_by' => $issuance->issued_by,
            'issued_by_name' => $issuance->issued_by_name,
            'rejection_reason' => $issuance->rejection_reason,
            'rejected_by' => $issuance->rejected_by,
            'rejected_at' => $issuance->rejected_at?->toIso8601String(),
            'notes' => $issuance->notes,
            'metadata' => $issuance->metadata,
            'serial_log' => $issuance->relationLoaded('serialLog') && $issuance->serialLog ? [
                'id' => $issuance->serialLog->id,
                'certificate_number' => $issuance->serialLog->certificate_number,
                'sequence_number' => $issuance->serialLog->sequence_number,
                'year' => $issuance->serialLog->year,
                'scope_key' => $issuance->serialLog->scope_key,
                'status' => $issuance->serialLog->status,
                'issued_at' => $issuance->serialLog->issued_at?->toIso8601String(),
            ] : null,
            'created_by' => $issuance->created_by,
            'updated_by' => $issuance->updated_by,
            'created_at' => $issuance->created_at?->toIso8601String(),
            'updated_at' => $issuance->updated_at?->toIso8601String(),
        ];
        if ($withHtml) {
            $data['rendered_html'] = $issuance->rendered_html;
        }
        if ($approvals !== null) {
            $data['approvals'] = $approvals;
        }
        if ($signatures !== null) {
            $data['signatures'] = $signatures;
        }

        return $data;
    }

    public function approvalPayload(CertificateIssueApproval $approval): array
    {
        $issuance = $approval->relationLoaded('issuance') ? $approval->issuance : null;
        if ($issuance) {
            $issuance->loadMissing('certificateType:id,name,code');
        }

        return [
            'id' => $approval->id,
            'certificate_issuance_id' => $approval->certificate_issuance_id,
            'step_order' => (int) $approval->step_order,
            'approver_roles' => array_values((array) ($approval->approver_roles ?? [])),
            'approver_role' => $approval->approver_role,
            'status' => $approval->status,
            'status_label' => CertificateIssueApproval::STATUSES[$approval->status] ?? $approval->status,
            'decided_by' => $approval->decided_by,
            'decided_by_name' => $approval->decided_by_name,
            'decision_reason' => $approval->decision_reason,
            'decided_at' => $approval->decided_at?->toIso8601String(),
            'notified_at' => $approval->notified_at?->toIso8601String(),
            'metadata' => $approval->metadata,
            'created_at' => $approval->created_at?->toIso8601String(),
            'issuance' => $issuance ? [
                'id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'certificate_type_id' => $issuance->certificate_type_id,
                'certificate_type_name' => $issuance->certificateType?->name,
                'certificate_type_code' => $issuance->certificateType?->code,
                'recipient_type' => $issuance->recipient_type,
                'recipient_id' => $issuance->recipient_id,
                'recipient_code' => $issuance->recipient_code,
                'recipient_name' => $issuance->recipient_name,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'status' => $issuance->status,
                'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
                'source' => $issuance->source,
                'request_id' => $issuance->request_id,
                'batch_id' => $issuance->batch_id,
            ] : null,
        ];
    }

    public function signaturePayload(CertificateIssuanceSignature $signature): array
    {
        return [
            'id' => $signature->id,
            'certificate_issuance_id' => $signature->certificate_issuance_id,
            'signer_type' => $signature->signer_type,
            'signer_type_label' => CertificateIssuanceSignature::SIGNER_TYPES[$signature->signer_type] ?? $signature->signer_type,
            'signer_name' => $signature->signer_name,
            'designation' => $signature->designation,
            'organization' => $signature->organization,
            'signature_image_url' => $signature->signature_image_url,
            'certificate_signature_id' => $signature->certificate_signature_id,
            'user_id' => $signature->user_id,
            'sequence' => (int) $signature->sequence,
            'is_primary' => (bool) $signature->is_primary,
            'metadata' => $signature->metadata,
            'created_at' => $signature->created_at?->toIso8601String(),
        ];
    }

    protected function printPayload(CertificateIssuance $issuance): array
    {
        $snapshot = is_array($issuance->template_snapshot) ? $issuance->template_snapshot : [];
        $canvasSize = $snapshot['canvas_size'] ?? $issuance->template?->canvas_size ?? 'a4_landscape';
        $size = CertificateTemplate::CANVAS_SIZES[$canvasSize] ?? CertificateTemplate::CANVAS_SIZES['a4_landscape'];
        $signatures = $issuance->relationLoaded('signatures')
            ? $issuance->signatures->map(fn (CertificateIssuanceSignature $signature) => $this->signaturePayload($signature))->values()->all()
            : [];

        return [
            'id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'certificate_type_id' => $issuance->certificate_type_id,
            'certificate_type_name' => $issuance->certificateType?->name,
            'certificate_type_code' => $issuance->certificateType?->code,
            'template_id' => $issuance->template_id,
            'template_name' => $issuance->template?->name ?? ($snapshot['name'] ?? null),
            'template_version' => $issuance->template_version !== null ? (int) $issuance->template_version : null,
            'language' => $issuance->language,
            'date_format' => $issuance->date_format,
            'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            'expiry_date' => $issuance->expiry_date?->format('Y-m-d'),
            'issue_date_text' => $issuance->issue_date_text,
            'recipient_name' => $issuance->recipient_name,
            'recipient_type' => $issuance->recipient_type,
            'status' => $issuance->status,
            'verify_url' => $issuance->verify_url,
            'tamper_hash' => $issuance->tamper_hash,
            'canvas_size' => $canvasSize,
            'width_mm' => (float) ($snapshot['width_mm'] ?? $size['width_mm']),
            'height_mm' => (float) ($snapshot['height_mm'] ?? $size['height_mm']),
            'signatures' => $signatures,
            'authority_snapshot' => $issuance->authority_snapshot,
            'html' => $issuance->rendered_html,
            'print_ready' => true,
            'issued_at' => $issuance->issued_at?->toIso8601String(),
        ];
    }

    // ===== Internal helpers =====

    protected function authorizeIssuanceView(CertificateIssuance $issuance, User $viewer): void
    {
        if ($this->certificateCanManage($viewer) || $this->certificateIsAdmin($viewer)) {
            return;
        }
        if ($issuance->request_id) {
            $request = CertificateRequest::where('tenant_id', $issuance->tenant_id)->find($issuance->request_id);
            if ($request && $request->requester_user_id === $viewer->id) {
                return;
            }
        }
        if ($issuance->recipient_type === 'student' && $issuance->recipient_id) {
            $student = Student::where('tenant_id', $issuance->tenant_id)->find($issuance->recipient_id);
            if ($student && $this->certificateIsLinkedToStudent($viewer, $student)) {
                return;
            }
        }
        if ($issuance->recipient_type === 'staff' && $issuance->recipient_id) {
            $snapshot = (array) ($issuance->recipient_snapshot ?? []);
            if (($snapshot['user_id'] ?? null) === $viewer->id) {
                return;
            }
        }
        $this->fail('permission', 'You are not allowed to view this certificate.');
    }

    protected function recipientFromIssuance(CertificateIssuance $issuance): array
    {
        return [
            'recipient_type' => $issuance->recipient_type,
            'recipient_id' => $issuance->recipient_id,
            'recipient_code' => $issuance->recipient_code,
            'recipient_name' => $issuance->recipient_name,
            'recipient_name_en' => $issuance->recipient_name_en,
            'recipient_name_bn' => $issuance->recipient_name_bn,
            'recipient_class' => $issuance->recipient_class,
            'recipient_class_bn' => $issuance->recipient_class,
            'recipient_section' => $issuance->recipient_section,
            'recipient_roll' => $issuance->recipient_roll,
            'recipient_designation' => $issuance->recipient_designation,
            'recipient_department' => $issuance->recipient_department,
            'recipient_mobile' => $issuance->recipient_mobile,
            'recipient_email' => $issuance->recipient_email,
            'recipient_photo' => $issuance->recipient_photo,
        ];
    }

    protected function syncLinkedRequestFromIssuance(
        CertificateIssuance $issuance,
        string $state,
        ?User $actor = null,
        string $rejectionReason = ''
    ): void {
        if (! $issuance->request_id) {
            return;
        }
        $request = CertificateRequest::where('tenant_id', $issuance->tenant_id)->find($issuance->request_id);
        if (! $request) {
            return;
        }
        $current = (string) $request->status;
        $updates = [];
        if ($state === 'pending_approval' && in_array($current, ['submitted', 'under_review'], true)) {
            $updates = [
                'status' => 'processing',
                'processed_by' => $request->processed_by ?: $actor?->id,
                'processed_at' => $request->processed_at ?: now(),
            ];
        } elseif ($state === 'scheduled' && in_array($current, ['submitted', 'under_review', 'processing'], true)) {
            $updates = [
                'status' => 'approved',
                'approved_by' => $request->approved_by ?: $actor?->id,
                'approved_at' => $request->approved_at ?: now(),
            ];
        } elseif ($state === 'issued' && in_array($current, ['submitted', 'under_review', 'processing', 'approved', 'ready'], true)) {
            $updates = [
                'status' => 'ready',
                'ready_at' => $request->ready_at ?: now(),
                'certificate_issuance_id' => $issuance->id,
                'processed_by' => $request->processed_by ?: $actor?->id,
                'processed_at' => $request->processed_at ?: now(),
            ];
        } elseif ($state === 'rejected' && ! in_array($current, ['delivered', 'cancelled', 'rejected'], true)) {
            $updates = [
                'status' => 'rejected',
                'rejection_reason' => $rejectionReason !== '' ? $rejectionReason : $request->rejection_reason,
                'reviewed_by' => $request->reviewed_by ?: $actor?->id,
                'reviewed_at' => $request->reviewed_at ?: now(),
            ];
        }
        if ($updates === []) {
            return;
        }
        if ($actor) {
            $updates['updated_by'] = $actor->id;
        }
        $request->update($updates);
        $fresh = $request->fresh();
        $this->notifyRequestStatusFromIssuance($fresh, (string) $updates['status'], $actor);
    }

    protected function notifyRequestStatusFromIssuance(CertificateRequest $request, string $status, ?User $actor = null): void
    {
        if (! $request->requester_user_id) {
            return;
        }
        $request->loadMissing('certificateType');
        $statusLabel = CertificateRequest::STATUSES[$status] ?? $status;
        $variables = $this->baseNotificationVariables($request->tenant_id, [
            'action' => $status,
            'status' => $status,
            'status_label' => $statusLabel,
            'certificate_type' => $request->certificateType?->name,
            'certificate_type_code' => $request->certificateType?->code,
            'certificate_number' => $request->certificateIssuance?->certificate_number,
            'recipient_name' => $request->student_name,
            'student_name' => $request->student_name,
            'student_code' => $request->student_code,
            'class_name' => $request->class_name,
            'section_name' => $request->section_name,
            'request_number' => $request->request_number,
            'purpose' => $request->purpose,
            'fee_amount' => number_format((float) $request->fee_amount, 2, '.', ''),
            'payment_status_label' => CertificateRequest::PAYMENT_STATUSES[$request->payment_status] ?? $request->payment_status,
            'estimated_delivery_date' => $request->estimated_delivery_date?->format('Y-m-d'),
            'rejection_reason' => $request->rejection_reason,
            'comments' => $request->review_notes,
            'message' => 'Your certificate request '.$request->request_number.' is now '.$statusLabel.'.',
        ]);
        $this->notifyCertificateRequestStatus($request->tenant_id, $variables, [$request->requester_user_id]);
    }

    protected function baseNotificationVariables(string $tenantId, array $values = []): array
    {
        $now = now();

        return array_merge([
            'message' => '',
            'school_name' => $this->certificateNotificationSchoolName($tenantId),
            'date' => $now->format('Y-m-d'),
            'time' => $now->format('H:i'),
            'subject' => '',
            'action' => '',
            'status' => '',
            'status_label' => '',
            'certificate_type' => '',
            'certificate_type_code' => '',
            'certificate_number' => '',
            'recipient_name' => '',
            'student_name' => '',
            'student_code' => '',
            'class_name' => '',
            'section_name' => '',
            'issue_date' => '',
            'authority_name' => '',
            'issued_by' => '',
            'request_number' => '',
            'purpose' => '',
            'fee_amount' => '',
            'payment_status_label' => '',
            'estimated_delivery_date' => '',
            'batch_number' => '',
            'batch_title' => '',
            'total_items' => '',
            'issued_items' => '',
            'pending_approval_items' => '',
            'scheduled_items' => '',
            'failed_items' => '',
            'reason' => '',
            'rejection_reason' => '',
            'approver_role' => '',
            'approver_roles' => '',
            'comments' => '',
            'distribution_type' => '',
            'delivered_count' => '',
            'failed_count' => '',
        ], $values);
    }

    protected function issuanceNotificationVariables(CertificateIssuance $issuance, array $values = []): array
    {
        $issuance->loadMissing(['certificateType', 'batch', 'request']);
        $status = (string) $issuance->status;
        $authority = (array) ($issuance->authority_snapshot ?? []);
        $isStudent = $issuance->recipient_type === 'student';

        return $this->baseNotificationVariables($issuance->tenant_id, array_merge([
            'action' => $status,
            'status' => $status,
            'status_label' => CertificateIssuance::STATUSES[$status] ?? $status,
            'certificate_type' => $issuance->certificateType?->name,
            'certificate_type_code' => $issuance->certificateType?->code,
            'certificate_number' => $issuance->certificate_number,
            'recipient_name' => $issuance->recipient_name,
            'student_name' => $isStudent ? $issuance->recipient_name : '',
            'student_code' => $isStudent ? $issuance->recipient_code : '',
            'class_name' => $issuance->recipient_class,
            'section_name' => $issuance->recipient_section,
            'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            'authority_name' => $authority['principal_name'] ?? '',
            'issued_by' => $issuance->issued_by_name,
            'request_number' => $issuance->request?->request_number,
            'batch_number' => $issuance->batch?->batch_number,
            'batch_title' => $issuance->batch?->title,
        ], $values));
    }

    protected function notifyApprovalRequested(
        CertificateIssuance $issuance,
        CertificateType $type,
        CertificateIssueApproval $approval,
        User $actor
    ): array {
        $roles = array_values((array) ($approval->approver_roles ?? []));
        $approverIds = $this->certificateApproverUserIds($issuance->tenant_id, $roles);
        $variables = $this->issuanceNotificationVariables($issuance, [
            'action' => 'requested',
            'status' => 'pending_approval',
            'status_label' => CertificateIssuance::STATUSES['pending_approval'],
            'approver_role' => $approval->approver_role,
            'approver_roles' => implode(', ', $roles),
            'issued_by' => $this->certificateDisplayName($actor),
            'message' => 'Approval requested for '.$type->name.' for '.$issuance->recipient_name.'.',
        ]);
        $result = $this->notifyCertificateApprovalRequested($issuance->tenant_id, $variables, array_values(array_diff($approverIds, [$actor->id])));
        $approval->update(['notified_at' => now()]);

        return $result;
    }

    protected function notifyApprovalApproved(
        CertificateIssuance $issuance,
        CertificateIssueApproval $approval,
        User $actor,
        string $comments
    ): array {
        $roles = array_values((array) ($approval->approver_roles ?? []));
        $request = $issuance->request_id
            ? CertificateRequest::where('tenant_id', $issuance->tenant_id)->find($issuance->request_id)
            : null;
        $targets = array_values(array_unique(array_filter([
            $issuance->created_by,
            $request?->requester_user_id,
        ])));
        $variables = $this->issuanceNotificationVariables($issuance, [
            'action' => 'approved',
            'status' => $issuance->status,
            'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
            'approver_role' => $approval->approver_role,
            'approver_roles' => implode(', ', $roles),
            'comments' => $comments,
            'issued_by' => $this->certificateDisplayName($actor),
            'message' => 'Certificate request for '.$issuance->recipient_name.' has been approved.',
        ]);

        return $this->notifyCertificateApprovalApproved($issuance->tenant_id, $variables, $targets);
    }

    protected function notifyApprovalRejected(
        CertificateIssuance $issuance,
        CertificateIssueApproval $approval,
        User $actor,
        string $reason
    ): array {
        $roles = array_values((array) ($approval->approver_roles ?? []));
        $request = $issuance->request_id
            ? CertificateRequest::where('tenant_id', $issuance->tenant_id)->find($issuance->request_id)
            : null;
        $targets = array_values(array_unique(array_filter([
            $issuance->created_by,
            $request?->requester_user_id,
        ])));
        $variables = $this->issuanceNotificationVariables($issuance, [
            'action' => 'rejected',
            'status' => 'rejected',
            'status_label' => CertificateIssuance::STATUSES['rejected'] ?? 'Rejected',
            'approver_role' => $approval->approver_role,
            'approver_roles' => implode(', ', $roles),
            'reason' => $reason,
            'rejection_reason' => $reason,
            'comments' => $reason,
            'issued_by' => $this->certificateDisplayName($actor),
            'message' => 'Certificate request for '.$issuance->recipient_name.' has been rejected.',
        ]);

        return $this->notifyCertificateApprovalRejected($issuance->tenant_id, $variables, $targets);
    }

    protected function notifyIssued(CertificateIssuance $issuance, CertificateType $type, ?User $actor = null): array
    {
        $targets = array_values(array_unique(array_filter(array_merge(
            $this->certificateRecipientUserIds($issuance),
            [$issuance->created_by]
        ))));
        $variables = $this->issuanceNotificationVariables($issuance, [
            'action' => 'issued',
            'status' => 'issued',
            'status_label' => CertificateIssuance::STATUSES['issued'],
            'issued_by' => $issuance->issued_by_name ?: ($actor ? $this->certificateDisplayName($actor) : ''),
            'message' => $type->name.' '.($issuance->certificate_number ?: '').' has been issued to '.$issuance->recipient_name.'.',
        ]);

        return $this->notifyCertificateIssued($issuance->tenant_id, $variables, $targets);
    }
}
