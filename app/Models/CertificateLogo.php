<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateLogo extends Model
{
    use HasFactory, HasUuids;

    public const LOGO_TYPES = [
        'main' => 'Main Logo (Color)',
        'mono' => 'Mono Logo (Black & White)',
        'emblem' => 'Emblem',
        'seal' => 'Seal',
        'co_branded' => 'Co-branded Logo',
        'custom' => 'Custom',
    ];

    public const POSITIONS = [
        'top_left' => 'Top Left',
        'top_center' => 'Top Center',
        'top_right' => 'Top Right',
        'custom' => 'Custom Position',
    ];

    protected $fillable = [
        'tenant_id',
        'name',
        'logo_type',
        'image_url',
        'alt_text',
        'width_mm',
        'height_mm',
        'position',
        'custom_position',
        'transparency',
        'metadata',
        'is_default',
        'is_active',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'width_mm' => 'decimal:2',
            'height_mm' => 'decimal:2',
            'custom_position' => 'array',
            'transparency' => 'decimal:2',
            'metadata' => 'array',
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
