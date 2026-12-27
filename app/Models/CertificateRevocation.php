<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateRevocation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'certificate_revocations';

    public const REASON_CATEGORIES = [
        'error_in_data' => 'Error in Certificate Data',
        'misconduct' => 'Recipient Misconduct',
        'fraudulent_request' => 'Fraudulent Request',
        'administrative_error' => 'Administrative Error',
        'other' => 'Other',
    ];

    public const STATUSES = [
        'active' => 'Revoked',
        'reinstated' => 'Reinstated',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'certificate_number',
        'reason_category',
        'reason',
        'status',
        'revocation_certificate_number',
        'snapshot',
        'official_record_html',
        'effective_date',
        'revoked_by',
        'revoked_by_name',
        'revoked_at',
        'reinstated_by',
        'reinstated_by_name',
        'reinstated_at',
        'reinstate_reason',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'effective_date' => 'date:Y-m-d',
            'revoked_at' => 'datetime',
            'reinstated_at' => 'datetime',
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

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function reinstateBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reinstated_by');
    }
}
