<?php

namespace App\Services\Certificate;

use App\Models\CertificateHolderAlert;
use App\Models\CertificateIssuance;
use App\Models\CertificateRevocation;
use App\Models\CertificateVerificationLog;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateVerificationHelpers;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class CertificateRevocationService
{
    use CertificateVerificationHelpers;

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    public function revocationsIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateRevocation::where('tenant_id', $tenantId)
            ->with(['issuance:id,certificate_number,recipient_name,certificate_type_id,status,issue_date']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['reason_category'])) {
            $query->where('reason_category', $filters['reason_category']);
        }
        if (! empty($filters['certificate_number'])) {
            $query->where('certificate_number', 'ilike', '%'.trim((string) $filters['certificate_number']).'%');
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('revoked_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('revoked_at', '<=', $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $pattern = '%'.trim((string) $filters['search']).'%';
            $query->where(function ($where) use ($pattern) {
                $where->where('certificate_number', 'ilike', $pattern)
                    ->orWhere('revocation_certificate_number', 'ilike', $pattern)
                    ->orWhere('reason', 'ilike', $pattern);
            });
        }
        $query->orderByDesc('revoked_at')->orderByDesc('id');

        return $query->paginate($perPage)->through(fn (CertificateRevocation $revocation) => $this->revocationPayload($revocation, false));
    }

    public function findRevocation(string $tenantId, string $id): CertificateRevocation
    {
        if (! \Illuminate\Support\Str::isUuid($id)) {
            abort(404);
        }
        $revocation = CertificateRevocation::where('tenant_id', $tenantId)->find($id);
        if (! $revocation) {
            abort(404);
        }

        return $revocation;
    }

    public function revocationPayload(CertificateRevocation $revocation, bool $withHtml = true): array
    {
        $revocation->loadMissing('issuance:id,certificate_number,recipient_name,certificate_type_id,status,issue_date');
        $data = [
            'id' => $revocation->id,
            'tenant_id' => $revocation->tenant_id,
            'certificate_issuance_id' => $revocation->certificate_issuance_id,
            'certificate_number' => $revocation->certificate_number,
            'revocation_certificate_number' => $revocation->revocation_certificate_number,
            'reason_category' => $revocation->reason_category,
            'reason_category_label' => CertificateRevocation::REASON_CATEGORIES[$revocation->reason_category] ?? $revocation->reason_category,
            'reason' => $revocation->reason,
            'status' => $revocation->status,
            'status_label' => CertificateRevocation::STATUSES[$revocation->status] ?? $revocation->status,
            'effective_date' => $revocation->effective_date?->format('Y-m-d'),
            'snapshot' => $revocation->snapshot,
            'revoked_by' => $revocation->revoked_by,
            'revoked_by_name' => $revocation->revoked_by_name,
            'revoked_at' => $revocation->revoked_at?->toIso8601String(),
            'reinstated_by' => $revocation->reinstated_by,
            'reinstated_by_name' => $revocation->reinstated_by_name,
            'reinstated_at' => $revocation->reinstated_at?->toIso8601String(),
            'reinstate_reason' => $revocation->reinstate_reason,
            'has_official_record' => $revocation->official_record_html !== null,
            'issuance' => $revocation->issuance ? [
                'id' => $revocation->issuance->id,
                'certificate_number' => $revocation->issuance->certificate_number,
                'recipient_name' => $revocation->issuance->recipient_name,
                'status' => $revocation->issuance->status,
                'status_label' => CertificateIssuance::STATUSES[$revocation->issuance->status] ?? $revocation->issuance->status,
                'issue_date' => $revocation->issuance->issue_date?->format('Y-m-d'),
            ] : null,
            'metadata' => $revocation->metadata,
            'created_at' => $revocation->created_at?->toIso8601String(),
            'updated_at' => $revocation->updated_at?->toIso8601String(),
        ];
        if ($withHtml) {
            $data['official_record_html'] = $revocation->official_record_html;
        }

        return $data;
    }

    public function revocationShow(string $tenantId, string $id): array
    {
        $revocation = $this->findRevocation($tenantId, $id);
        $history = CertificateRevocation::where('tenant_id', $tenantId)
            ->where('certificate_issuance_id', $revocation->certificate_issuance_id)
            ->orderByDesc('revoked_at')
            ->get()
            ->map(fn (CertificateRevocation $row) => $this->revocationPayload($row, false))
            ->values()
            ->all();

        return $this->revocationPayload($revocation, true) + ['history' => $history];
    }

    public function revoke(string $tenantId, string $issuanceId, array $data, User $actor): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $issuanceId);
        $issuance->loadMissing(['certificateType', 'template']);
        $category = (string) ($data['reason_category'] ?? '');
        if (! array_key_exists($category, CertificateRevocation::REASON_CATEGORIES)) {
            $this->fail('reason_category', 'Please select a valid revocation reason.');
        }
        if ($issuance->status === 'revoked') {
            $this->fail('status', 'This certificate is already revoked.');
        }
        if ($issuance->status !== 'issued') {
            $this->fail('status', 'Only issued certificates can be revoked.');
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($category === 'other' && $reason === '') {
            $this->fail('reason', 'Reason is required when selecting Other.');
        }
        $effectiveDate = ! empty($data['effective_date']) ? Carbon::parse($data['effective_date']) : now();
        $snapshot = $this->buildSnapshot($issuance);
        $revokedAt = now();
        $actorName = $this->certificateDisplayName($actor);

        $revocation = DB::transaction(function () use ($tenantId, $issuance, $category, $reason, $effectiveDate, $revokedAt, $snapshot, $actor, $actorName) {
            $number = $this->generateRevocationNumber($tenantId, $revokedAt);
            $revocation = CertificateRevocation::create([
                'tenant_id' => $tenantId,
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => (string) $issuance->certificate_number,
                'reason_category' => $category,
                'reason' => $reason !== '' ? $reason : null,
                'status' => 'active',
                'revocation_certificate_number' => $number,
                'snapshot' => $snapshot,
                'effective_date' => $effectiveDate->format('Y-m-d'),
                'revoked_by' => $actor->id,
                'revoked_by_name' => $actorName,
                'revoked_at' => $revokedAt,
                'metadata' => [
                    'reason_label' => CertificateRevocation::REASON_CATEGORIES[$category] ?? $category,
                    'issuance_status_before' => $issuance->status,
                ],
            ]);
            $html = $this->buildOfficialRecordHtml($revocation);
            $revocation->update(['official_record_html' => $html]);

            $metadata = is_array($issuance->metadata) ? $issuance->metadata : [];
            $metadata['revocation'] = [
                'revocation_id' => $revocation->id,
                'revocation_certificate_number' => $number,
                'reason_category' => $category,
                'reason' => $reason !== '' ? $reason : null,
                'effective_date' => $effectiveDate->format('Y-m-d'),
                'revoked_by' => $actor->id,
                'revoked_by_name' => $actorName,
                'revoked_at' => $revokedAt->toIso8601String(),
                'status' => 'active',
            ];
            $issuance->update([
                'status' => 'revoked',
                'metadata' => $metadata,
                'updated_by' => $actor->id,
            ]);

            return $revocation->fresh();
        });

        $this->notifyRevocation($issuance->fresh(), $revocation, $actor);
        $this->createHolderAlert($issuance->fresh(), 'revoked', 'Certificate Revoked', 'আপনার Certificate ('.$issuance->certificate_number.') Revocation করা হয়েছে। কারণ: '.$revocation->reason_category_label.'.');

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'certificate_revoked',
            'certificate_revocation',
            $revocation->id,
            ['status' => 'issued'],
            [
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'revocation_certificate_number' => $revocation->revocation_certificate_number,
                'reason_category' => $category,
                'reason_category_label' => CertificateRevocation::REASON_CATEGORIES[$category] ?? $category,
                'reason' => $reason !== '' ? $reason : (CertificateRevocation::REASON_CATEGORIES[$category] ?? 'Certificate revoked.'),
                'effective_date' => $effectiveDate->format('Y-m-d'),
                'revoked_by_name' => $actorName,
                'status' => 'revoked',
            ]
        );

        return $this->revocationPayload($revocation, true) + ['issuance' => $this->issuanceStatusSummary($issuance->fresh())];
    }

    public function reinstate(string $tenantId, string $issuanceId, array $data, User $actor): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $issuanceId);
        $reason = trim((string) ($data['reason'] ?? $data['reinstate_reason'] ?? ''));
        if ($reason === '') {
            $this->fail('reason', 'Reinstatement reason is required.');
        }
        if ($issuance->status !== 'revoked') {
            $this->fail('status', 'Only revoked certificates can be reinstated.');
        }
        $revocation = CertificateRevocation::where('tenant_id', $tenantId)
            ->where('certificate_issuance_id', $issuance->id)
            ->where('status', 'active')
            ->orderByDesc('revoked_at')
            ->first();
        if (! $revocation) {
            $this->fail('status', 'No active revocation record found for this certificate.');
        }
        $actorName = $this->certificateDisplayName($actor);
        $reinstatedAt = now();

        DB::transaction(function () use ($tenantId, $issuance, $revocation, $reason, $actor, $actorName, $reinstatedAt) {
            $revocation->update([
                'status' => 'reinstated',
                'reinstated_by' => $actor->id,
                'reinstated_by_name' => $actorName,
                'reinstated_at' => $reinstatedAt,
                'reinstate_reason' => $reason,
            ]);
            $metadata = is_array($issuance->metadata) ? $issuance->metadata : [];
            $metadata['revocation'] = array_merge((array) ($metadata['revocation'] ?? []), [
                'status' => 'reinstated',
                'reinstated_by' => $actor->id,
                'reinstated_by_name' => $actorName,
                'reinstated_at' => $reinstatedAt->toIso8601String(),
                'reinstate_reason' => $reason,
            ]);
            $issuance->update([
                'status' => 'issued',
                'metadata' => $metadata,
                'updated_by' => $actor->id,
            ]);
            if ($revocation->official_record_html) {
                $revocation->update(['official_record_html' => $this->buildOfficialRecordHtml($revocation->fresh())]);
            }
        });

        $freshIssuance = $issuance->fresh();
        $this->createHolderAlert($freshIssuance, 'reinstated', 'Certificate Reinstated', 'আপনার Certificate ('.$freshIssuance->certificate_number.') পুনরায় সক্রিয় (Reinstate) করা হয়েছে।');

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'certificate_reinstated',
            'certificate_revocation',
            $revocation->id,
            ['status' => 'revoked'],
            [
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $freshIssuance->certificate_number,
                'revocation_certificate_number' => $revocation->revocation_certificate_number,
                'reason' => $reason,
                'reinstated_by_name' => $actorName,
                'status' => 'issued',
                'reinstated_at' => $reinstatedAt->toIso8601String(),
            ]
        );

        return $this->revocationPayload($revocation->fresh(), true) + [
            'issuance' => $this->issuanceStatusSummary($freshIssuance),
            'history' => $this->issuanceHistory($tenantId, $issuance->id)['history'],
        ];
    }

    public function issuanceHistory(string $tenantId, string $issuanceId): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $issuanceId);
        $history = CertificateRevocation::where('tenant_id', $tenantId)
            ->where('certificate_issuance_id', $issuance->id)
            ->orderByDesc('revoked_at')
            ->get()
            ->map(fn (CertificateRevocation $row) => $this->revocationPayload($row, false))
            ->values()
            ->all();
        $active = CertificateRevocation::where('tenant_id', $tenantId)
            ->where('certificate_issuance_id', $issuance->id)
            ->where('status', 'active')
            ->orderByDesc('revoked_at')
            ->first();
        $verificationCounts = CertificateVerificationLog::where('tenant_id', $tenantId)
            ->where('certificate_issuance_id', $issuance->id)
            ->selectRaw('result, count(*) as total')
            ->groupBy('result')
            ->pluck('total', 'result');

        return [
            'issuance' => $this->issuanceStatusSummary($issuance) + [
                'recipient_name' => $issuance->recipient_name,
                'certificate_type' => $issuance->certificateType?->name,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'expiry_date' => $this->verificationResolveExpiryDate($issuance),
                'verify_url' => $issuance->verify_url,
            ],
            'status' => $issuance->status,
            'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
            'is_revoked' => $issuance->status === 'revoked',
            'active_revocation' => $active ? $this->revocationPayload($active, false) : null,
            'history' => $history,
            'verification_summary' => [
                'total' => (int) $verificationCounts->sum(),
                'authentic' => (int) ($verificationCounts['authentic'] ?? 0),
                'invalid' => (int) ($verificationCounts['invalid'] ?? 0),
                'revoked' => (int) ($verificationCounts['revoked'] ?? 0),
                'expired' => (int) ($verificationCounts['expired'] ?? 0),
            ],
        ];
    }

    public function certificate(string $tenantId, string $id): array
    {
        $revocation = $this->findRevocation($tenantId, $id);

        return $this->revocationPayload($revocation, true) + [
            'official_record_html' => $revocation->official_record_html,
            'print_ready' => true,
        ];
    }

    public function printRevocationCertificate(string $tenantId, string $id): array
    {
        $revocation = $this->findRevocation($tenantId, $id);
        $filename = 'revocation-record-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $revocation->revocation_certificate_number).'.html';

        return [
            'revocation' => $this->revocationPayload($revocation, true),
            'revocation_certificate_number' => $revocation->revocation_certificate_number,
            'certificate_number' => $revocation->certificate_number,
            'status' => $revocation->status,
            'print_format' => 'html',
            'mime_type' => 'text/html',
            'filename' => $filename,
            'html' => $revocation->official_record_html,
            'official_record_html' => $revocation->official_record_html,
            'print_ready' => true,
            'printed_at' => now()->toIso8601String(),
        ];
    }

    protected function buildSnapshot(CertificateIssuance $issuance): array
    {
        $authority = (array) ($issuance->authority_snapshot ?? []);
        $templateSnapshot = is_array($issuance->template_snapshot) ? $issuance->template_snapshot : [];

        return [
            'certificate_issuance_id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'certificate_type_id' => $issuance->certificate_type_id,
            'certificate_type_name' => $issuance->certificateType?->name,
            'certificate_type_code' => $issuance->certificateType?->code,
            'template_name' => $templateSnapshot['name'] ?? $issuance->template?->name,
            'recipient_type' => $issuance->recipient_type,
            'recipient_id' => $issuance->recipient_id,
            'recipient_code' => $issuance->recipient_code,
            'recipient_name' => $issuance->recipient_name,
            'recipient_name_en' => $issuance->recipient_name_en,
            'recipient_name_bn' => $issuance->recipient_name_bn,
            'recipient_class' => $issuance->recipient_class,
            'recipient_section' => $issuance->recipient_section,
            'recipient_roll' => $issuance->recipient_roll,
            'recipient_email' => $issuance->recipient_email,
            'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            'expiry_date' => $this->verificationResolveExpiryDate($issuance),
            'issued_at' => optional($issuance->issued_at)->toIso8601String(),
            'issued_by_name' => $issuance->issued_by_name,
            'verify_url' => $issuance->verify_url,
            'tamper_hash' => $issuance->tamper_hash,
            'authority_snapshot' => $authority,
            'school_name' => $authority['school_name'] ?? $this->certificateNotificationSchoolName($issuance->tenant_id),
            'reissued' => false,
        ];
    }

    protected function issuanceStatusSummary(CertificateIssuance $issuance): array
    {
        return [
            'id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'status' => $issuance->status,
            'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
            'verify_url' => $issuance->verify_url,
            'is_revoked' => $issuance->status === 'revoked',
        ];
    }

    protected function generateRevocationNumber(string $tenantId, Carbon $date): string
    {
        $prefix = 'REV-'.$date->format('Y').'-';
        $existing = CertificateRevocation::where('tenant_id', $tenantId)
            ->where('revocation_certificate_number', 'like', $prefix.'%')
            ->pluck('revocation_certificate_number');
        $max = 0;
        foreach ($existing as $number) {
            $suffix = substr((string) $number, strlen($prefix));
            if (ctype_digit($suffix)) {
                $max = max($max, (int) $suffix);
            }
        }
        $next = $max + 1;
        do {
            $candidate = $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $exists = CertificateRevocation::where('tenant_id', $tenantId)
                ->where('revocation_certificate_number', $candidate)
                ->exists();
            if (! $exists) {
                return $candidate;
            }
            $next++;
        } while (true);
    }

    protected function buildOfficialRecordHtml(CertificateRevocation $revocation): string
    {
        $snapshot = is_array($revocation->snapshot) ? $revocation->snapshot : [];
        $authority = (array) ($snapshot['authority_snapshot'] ?? []);
        $school = (string) ($snapshot['school_name'] ?? $authority['school_name'] ?? 'School');
        $eiin = (string) ($authority['eiin_number'] ?? $authority['school_eiin'] ?? '');
        $statusLabel = CertificateRevocation::STATUSES[$revocation->status] ?? $revocation->status;
        $reasonLabel = CertificateRevocation::REASON_CATEGORIES[$revocation->reason_category] ?? $revocation->reason_category;
        $row = function (string $label, string $value): string {
            return '<tr><th>'.e($label).'</th><td>'.($value !== '' ? nl2br(e($value)) : '-').'</td></tr>';
        };
        $rows = $row('Revocation Certificate No', (string) $revocation->revocation_certificate_number)
            .$row('Original Certificate No', (string) $revocation->certificate_number)
            .$row('Certificate Type', (string) ($snapshot['certificate_type_name'] ?? ''))
            .$row('Recipient Name', (string) ($snapshot['recipient_name'] ?? ''))
            .$row('Recipient Code', (string) ($snapshot['recipient_code'] ?? ''))
            .$row('Issue Date', (string) ($snapshot['issue_date'] ?? ''))
            .$row('Expiry Date', (string) ($snapshot['expiry_date'] ?? ''))
            .$row('Revocation Reason Category', $reasonLabel)
            .$row('Revocation Reason', (string) ($revocation->reason ?? ''))
            .$row('Effective Date', $revocation->effective_date?->format('Y-m-d') ?? '')
            .$row('Revoked By', (string) ($revocation->revoked_by_name ?? ''))
            .$row('Revoked At', $revocation->revoked_at?->format('Y-m-d H:i:s') ?? '')
            .$row('Current Status', $statusLabel);
        if ($revocation->status === 'reinstated') {
            $rows .= $row('Reinstated By', (string) ($revocation->reinstated_by_name ?? ''))
                .$row('Reinstated At', $revocation->reinstated_at?->format('Y-m-d H:i:s') ?? '')
                .$row('Reinstatement Reason', (string) ($revocation->reinstate_reason ?? ''));
        }

        return '<!DOCTYPE html><html lang="bn"><head><meta charset="utf-8">'
            .'<title>Certificate Revocation Record - '.e((string) $revocation->revocation_certificate_number).'</title>'
            .'<style>body{font-family:"Noto Sans Bengali",Arial,sans-serif;color:#0f172a;margin:0;padding:32px;background:#f8fafc}'
            .'.sheet{max-width:820px;margin:0 auto;background:#fff;border:2px solid #b91c1c;padding:36px;border-radius:8px}'
            .'h1{text-align:center;font-size:24px;margin:0 0 4px;color:#991b1b}h2{text-align:center;font-size:15px;font-weight:500;margin:0 0 6px;color:#334155}'
            .'.school{text-align:center;font-size:17px;font-weight:700;margin:18px 0 4px}.meta{text-align:center;font-size:12px;color:#64748b;margin-bottom:22px}'
            .'table{width:100%;border-collapse:collapse;margin-top:12px}th,td{border:1px solid #cbd5e1;padding:9px 12px;text-align:left;font-size:13px;vertical-align:top}'
            .'th{width:36%;background:#f1f5f9;font-weight:600}.footer{margin-top:28px;display:flex;justify-content:space-between;font-size:12px;color:#475569}'
            .'.stamp{text-align:center;margin-top:22px;font-weight:700;color:#991b1b;letter-spacing:1px}'
            .'@media print{body{background:#fff;padding:0}.sheet{border-width:2px}}</style></head><body><div class="sheet">'
            .'<h1>Certificate Revocation Record</h1><h2>সনদ বাতিলের অফিসিয়াল রেকর্ড</h2>'
            .'<div class="school">'.e($school).'</div>'
            .($eiin !== '' ? '<div class="meta">EIIN: '.e($eiin).'</div>' : '<div class="meta">&nbsp;</div>')
            .'<table>'.$rows.'</table>'
            .'<div class="stamp">'.($revocation->status === 'reinstated' ? 'REINSTATED' : 'REVOKED').'</div>'
            .'<div class="footer"><div>Verification URL: '.e((string) ($snapshot['verify_url'] ?? '')).'</div><div>Generated: '.e(now()->format('Y-m-d H:i:s')).'</div></div>'
            .'</div></body></html>';
    }

    protected function notifyRevocation(CertificateIssuance $issuance, CertificateRevocation $revocation, User $actor): void
    {
        $settings = $this->verificationSettings($issuance->tenant_id, false);
        if ($settings && ! $settings->notify_holder_on_revocation) {
            return;
        }
        $type = $issuance->certificateType;
        $targets = $this->certificateRecipientUserIds($issuance);
        if ($targets === []) {
            return;
        }
        $variables = $this->verificationNotificationVariables($issuance->tenant_id, [
            'action' => 'revoked',
            'status' => 'revoked',
            'status_label' => 'Revoked',
            'certificate_type' => $type?->name ?? '',
            'certificate_type_code' => $type?->code ?? '',
            'certificate_number' => $issuance->certificate_number,
            'recipient_name' => $issuance->recipient_name,
            'issue_date' => $issuance->issue_date?->format('Y-m-d') ?? '',
            'expiry_date' => $this->verificationResolveExpiryDate($issuance) ?? '',
            'authority_name' => is_array($issuance->authority_snapshot) ? (string) ($issuance->authority_snapshot['principal_name'] ?? '') : '',
            'issued_by' => $this->certificateDisplayName($actor),
            'reason' => (string) ($revocation->reason ?? ''),
            'revocation_certificate_number' => $revocation->revocation_certificate_number,
            'revocation_date' => $revocation->revoked_at?->format('Y-m-d') ?? '',
            'revoked_by' => $revocation->revoked_by_name ?? '',
            'message' => 'আপনার Certificate ('.$issuance->certificate_number.') Revocation করা হয়েছে। কারণ: '.$revocation->reason_category_label.'.',
        ]);
        $this->verificationNotifyRevoked($issuance->tenant_id, $variables, $targets);
    }

    protected function createHolderAlert(CertificateIssuance $issuance, string $type, string $title, string $message): void
    {
        $targets = $this->certificateRecipientUserIds($issuance);
        foreach ($targets as $userId) {
            CertificateHolderAlert::create([
                'tenant_id' => $issuance->tenant_id,
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'recipient_user_id' => $userId,
                'alert_type' => $type,
                'title' => $title,
                'message' => $message,
                'is_read' => false,
            ]);
        }
    }
}
