<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateSignature extends Model
{
    use HasFactory, HasUuids;

    public const SIGNATURE_TYPES = [
        'scanned' => 'Scanned Signature Image',
        'digital_drawn' => 'Digital Drawn Signature',
    ];

    protected $fillable = [
        'tenant_id',
        'signatory_name',
        'designation',
        'signature_type',
        'image_url',
        'signature_data_encrypted',
        'integrity_hash',
        'is_encrypted',
        'metadata',
        'is_default',
        'is_active',
        'authorized_user_id',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'signature_data_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'is_encrypted' => 'boolean',
            'metadata' => 'array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function authorizedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
