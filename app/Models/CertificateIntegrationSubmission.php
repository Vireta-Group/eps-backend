<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateIntegrationSubmission extends Model
{
    use HasUuids;

    protected $table = 'certificate_integration_submissions';

    public const STATUSES = [
        'pending' => 'Pending',
        'submitted' => 'Submitted',
        'accepted' => 'Accepted',
        'verified' => 'Verified',
        'failed' => 'Failed',
    ];

    protected $fillable = [
        'tenant_id',
        'integration_setting_id',
        'integration_type',
        'target_system',
        'certificate_issuance_id',
        'certificate_number',
        'status',
        'reference_number',
        'external_reference',
        'endpoint_url',
        'request_payload',
        'response_payload',
        'error_message',
        'retry_count',
        'submitted_at',
        'last_attempted_at',
        'submitted_by',
        'submitted_by_name',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'request_payload' => 'array',
            'response_payload' => 'array',
            'retry_count' => 'integer',
            'submitted_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function setting(): BelongsTo
    {
        return $this->belongsTo(CertificateIntegrationSetting::class, 'integration_setting_id');
    }

    public function issuance(): BelongsTo
    {
        return $this->belongsTo(CertificateIssuance::class, 'certificate_issuance_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
