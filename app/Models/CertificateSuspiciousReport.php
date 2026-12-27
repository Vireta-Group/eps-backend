<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateSuspiciousReport extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'certificate_suspicious_reports';

    public const REASONS = [
        'fake_certificate' => 'Fake Certificate',
        'tampered_data' => 'Tampered Data',
        'wrong_information' => 'Wrong Information',
        'revoked_still_used' => 'Revoked Certificate Still In Use',
        'other' => 'Other',
    ];

    public const STATUSES = [
        'open' => 'Open',
        'under_investigation' => 'Under Investigation',
        'resolved' => 'Resolved',
        'dismissed' => 'Dismissed',
    ];

    public const OUTCOMES = [
        'confirmed_fake' => 'Confirmed Fake',
        'legitimate' => 'Legitimate',
        'dismissed' => 'Dismissed',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'certificate_number',
        'reason',
        'description',
        'reporter_name',
        'reporter_email',
        'reporter_phone',
        'reporter_user_id',
        'ip_address',
        'source',
        'status',
        'investigation_notes',
        'outcome',
        'investigated_by',
        'investigated_at',
        'resolved_by',
        'resolved_at',
        'admin_notified_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'investigated_at' => 'datetime',
            'resolved_at' => 'datetime',
            'admin_notified_at' => 'datetime',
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

    public function investigator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'investigated_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
