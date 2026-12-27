<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateFakeAttempt extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'certificate_fake_attempts';

    public const TYPES = [
        'not_found' => 'Certificate Not Found',
        'tampered_hash' => 'Tampered Hash / QR Mismatch',
        'name_mismatch' => 'Recipient Name Mismatch',
        'school_inactive' => 'Issuing School Inactive',
        'format_invalid' => 'Invalid Number Format',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'certificate_number',
        'attempt_type',
        'ip_address',
        'country',
        'city',
        'location_label',
        'device_type',
        'browser',
        'user_agent',
        'referral_source',
        'verification_log_id',
        'attempt_count',
        'repeated_alert_sent',
        'alerted_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'attempt_count' => 'integer',
            'repeated_alert_sent' => 'boolean',
            'alerted_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function issuance(): BelongsTo
    {
        return $this->belongsTo(CertificateIssuance::class, 'certificate_issuance_id');
    }

    public function verificationLog(): BelongsTo
    {
        return $this->belongsTo(CertificateVerificationLog::class, 'verification_log_id');
    }
}
