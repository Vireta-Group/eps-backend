<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateSeal extends Model
{
    use HasFactory, HasUuids;

    public const SEAL_TYPES = [
        'school_seal' => 'School Seal',
        'official_stamp' => 'Official Stamp',
        'principal_seal' => 'Principal Seal',
        'custom' => 'Custom',
    ];

    protected $fillable = [
        'tenant_id',
        'name',
        'seal_type',
        'image_url',
        'integrity_hash',
        'default_position',
        'rotation',
        'transparency',
        'embossed',
        'is_default',
        'is_active',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'default_position' => 'array',
            'rotation' => 'decimal:2',
            'transparency' => 'decimal:2',
            'embossed' => 'boolean',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
