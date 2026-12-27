<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateVerificationLog extends Model
{
    use HasUuids;

    protected $table = 'certificate_verification_logs';

    public const UPDATED_AT = null;

    public const METHODS = [
        'qr_scan' => 'QR Scan',
        'manual_number' => 'Manual Number',
        'combined' => 'Name + Number',
        'api' => 'Third-party API',
        'offline' => 'Offline',
    ];

    public const SOURCES = [
        'public' => 'Public Portal',
        'api' => 'Third-party API',
        'holder' => 'Certificate Holder',
        'admin' => 'Admin',
        'offline' => 'Offline',
    ];

    public const RESULTS = [
        'authentic' => 'Authentic',
        'invalid' => 'Invalid',
        'revoked' => 'Revoked',
        'expired' => 'Expired',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'certificate_number',
        'method',
        'source',
        'result',
        'reason',
        'verified_at',
        'ip_address',
        'country',
        'city',
        'location_label',
        'device_type',
        'browser',
        'app_name',
        'user_agent',
        'referral_source',
        'api_key_id',
        'verifier_user_id',
        'is_suspicious',
        'log_hash',
        'previous_hash',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'is_suspicious' => 'boolean',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Verification logs are append-only: they cannot be edited or deleted.
        static::updating(function () {
            return false;
        });
        static::deleting(function () {
            return false;
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function issuance(): BelongsTo
    {
        return $this->belongsTo(CertificateIssuance::class, 'certificate_issuance_id');
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class, 'api_key_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verifier_user_id');
    }
}
