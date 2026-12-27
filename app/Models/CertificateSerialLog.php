<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateSerialLog extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'used' => 'Used',
        'cancelled' => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_number',
        'format_id',
        'certificate_type_id',
        'certificate_issuance_id',
        'sequence_number',
        'year',
        'scope_key',
        'prefix',
        'status',
        'issued_at',
        'issued_by',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'sequence_number' => 'integer',
            'year' => 'integer',
            'issued_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function format(): BelongsTo
    {
        return $this->belongsTo(CertificateNumberFormat::class, 'format_id');
    }

    public function certificateType(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }

    public function issuance(): BelongsTo
    {
        return $this->belongsTo(CertificateIssuance::class, 'certificate_issuance_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
