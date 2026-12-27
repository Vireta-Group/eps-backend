<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateQrCode extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'certificate_qr_codes';

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'certificate_type_id',
        'certificate_number',
        'qr_payload',
        'svg',
        'qr_version',
        'svg_size',
        'error_correction',
        'foreground_color',
        'background_color',
        'quiet_zone',
        'border_width',
        'logo_enabled',
        'logo_url',
        'payload_hash',
        'tamper_hash',
        'is_active',
        'generated_at',
        'generated_by',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'qr_version' => 'integer',
            'svg_size' => 'integer',
            'quiet_zone' => 'integer',
            'border_width' => 'integer',
            'logo_enabled' => 'boolean',
            'is_active' => 'boolean',
            'generated_at' => 'datetime',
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

    public function certificateType(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }
}
