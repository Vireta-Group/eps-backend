<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CertificateIssuance extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'pending_approval' => 'Pending Approval',
        'scheduled' => 'Scheduled',
        'issued' => 'Issued',
        'rejected' => 'Rejected',
        'revoked' => 'Revoked',
    ];

    public const SOURCES = [
        'individual' => 'Individual Issue',
        'bulk' => 'Bulk Issue',
        'request' => 'Request System',
    ];

    public const RECIPIENT_TYPES = [
        'student' => 'Student',
        'staff' => 'Staff',
        'other' => 'Other',
    ];

    public const DATE_FORMATS = [
        'bn' => 'বাংলা (১ জানুয়ারি ২০২৫)',
        'en' => 'English (January 1, 2025)',
        'short' => 'Short (01/01/2025)',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_type_id',
        'template_id',
        'template_version',
        'template_snapshot',
        'certificate_number',
        'status',
        'source',
        'batch_id',
        'request_id',
        'recipient_type',
        'recipient_id',
        'recipient_code',
        'recipient_name',
        'recipient_name_en',
        'recipient_name_bn',
        'recipient_class',
        'recipient_section',
        'recipient_roll',
        'recipient_designation',
        'recipient_department',
        'recipient_mobile',
        'recipient_email',
        'recipient_photo',
        'recipient_snapshot',
        'field_values',
        'resolution_data',
        'language',
        'date_format',
        'issue_date',
        'expiry_date',
        'issue_date_text',
        'is_backdated',
        'backdate_reason',
        'backdated_by',
        'authority_snapshot',
        'verify_url',
        'tamper_hash',
        'rendered_html',
        'issued_at',
        'issued_by',
        'issued_by_name',
        'rejection_reason',
        'rejected_by',
        'rejected_at',
        'notes',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'template_version' => 'integer',
            'template_snapshot' => 'array',
            'recipient_snapshot' => 'array',
            'field_values' => 'array',
            'resolution_data' => 'array',
            'issue_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'is_backdated' => 'boolean',
            'authority_snapshot' => 'array',
            'issued_at' => 'datetime',
            'rejected_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function certificateType(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(CertificateTemplate::class, 'template_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CertificateIssueBatch::class, 'batch_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CertificateRequest::class, 'request_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function backdater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'backdated_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(CertificateIssueApproval::class, 'certificate_issuance_id');
    }

    public function signatures(): HasMany
    {
        return $this->hasMany(CertificateIssuanceSignature::class, 'certificate_issuance_id')->orderBy('sequence');
    }

    public function distributions(): HasMany
    {
        return $this->hasMany(CertificateDistribution::class, 'certificate_issuance_id');
    }

    public function serialLog(): HasOne
    {
        return $this->hasOne(CertificateSerialLog::class, 'certificate_issuance_id');
    }

    public function batchItem(): HasOne
    {
        return $this->hasOne(CertificateIssueBatchItem::class, 'certificate_issuance_id');
    }

    public function qrCode(): HasOne
    {
        return $this->hasOne(CertificateQrCode::class, 'certificate_issuance_id');
    }

    public function revocations(): HasMany
    {
        return $this->hasMany(CertificateRevocation::class, 'certificate_issuance_id')->orderByDesc('revoked_at');
    }

    public function verificationLogs(): HasMany
    {
        return $this->hasMany(CertificateVerificationLog::class, 'certificate_issuance_id')->orderByDesc('verified_at');
    }

    public function holderAlerts(): HasMany
    {
        return $this->hasMany(CertificateHolderAlert::class, 'certificate_issuance_id');
    }

    public function suspiciousReports(): HasMany
    {
        return $this->hasMany(CertificateSuspiciousReport::class, 'certificate_issuance_id');
    }
}
