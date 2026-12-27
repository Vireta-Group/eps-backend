<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateHolderAlert extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'certificate_holder_alerts';

    public const TYPES = [
        'new_location' => 'New Verification Location',
        'revoked' => 'Certificate Revoked',
        'reinstated' => 'Certificate Reinstated',
        'suspicious_activity' => 'Suspicious Activity',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'certificate_number',
        'recipient_user_id',
        'alert_type',
        'title',
        'message',
        'verification_log_id',
        'country',
        'city',
        'location_label',
        'is_read',
        'read_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_read' => 'boolean',
            'read_at' => 'datetime',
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

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function verificationLog(): BelongsTo
    {
        return $this->belongsTo(CertificateVerificationLog::class, 'verification_log_id');
    }
}
