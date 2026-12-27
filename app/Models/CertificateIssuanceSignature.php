<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateIssuanceSignature extends Model
{
    use HasFactory, HasUuids;

    public const SIGNER_TYPES = [
        'internal' => 'Internal Authority',
        'external' => 'External Authority',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'signer_type',
        'signer_name',
        'designation',
        'organization',
        'signature_image_url',
        'certificate_signature_id',
        'user_id',
        'sequence',
        'is_primary',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'is_primary' => 'boolean',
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

    public function certificateSignature(): BelongsTo
    {
        return $this->belongsTo(CertificateSignature::class, 'certificate_signature_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
