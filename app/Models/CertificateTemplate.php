<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CertificateTemplate extends Model
{
    use HasFactory, HasUuids;

    public const CANVAS_SIZES = [
        'a4_portrait' => ['label' => 'A4 Portrait (210 x 297 mm)', 'width_mm' => 210, 'height_mm' => 297],
        'a4_landscape' => ['label' => 'A4 Landscape (297 x 210 mm)', 'width_mm' => 297, 'height_mm' => 210],
        'a5_portrait' => ['label' => 'A5 Portrait (148 x 210 mm)', 'width_mm' => 148, 'height_mm' => 210],
        'a5_landscape' => ['label' => 'A5 Landscape (210 x 148 mm)', 'width_mm' => 210, 'height_mm' => 148],
        'custom' => ['label' => 'Custom Size', 'width_mm' => null, 'height_mm' => null],
    ];

    public const BACKGROUND_TYPES = [
        'solid' => 'Solid Color',
        'gradient' => 'Gradient',
        'pattern' => 'Pattern',
        'image' => 'Image',
    ];

    public const ELEMENT_TYPES = [
        'text' => 'Text Block',
        'image' => 'Image Block',
        'shape' => 'Shape',
        'signature' => 'Signature Block',
        'qr_code' => 'QR Code Block',
        'barcode' => 'Barcode Block',
        'table' => 'Table',
        'decoration' => 'Decoration',
    ];

    public const LAYERS = [
        'background' => 'Background Layer',
        'content' => 'Content Layer',
        'foreground' => 'Foreground Layer',
    ];

    public const LANGUAGES = [
        'bn' => 'Bangla',
        'en' => 'English',
        'ar' => 'Arabic',
    ];

    public const FONTS = [
        'bn' => ['Kalpurush', 'Siyam Rupali', 'Nikosh', 'Hind Siliguri'],
        'en' => ['Times New Roman', 'Arial', 'Calibri', 'Garamond'],
        'ar' => ['Noto Naskh Arabic', 'Amiri'],
    ];

    public const STATUSES = [
        'draft' => 'Draft',
        'published' => 'Published',
        'archived' => 'Archived',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_type_id',
        'name',
        'description',
        'canvas_size',
        'width_mm',
        'height_mm',
        'background_type',
        'background_color',
        'background_gradient',
        'background_pattern',
        'background_image_url',
        'background_opacity',
        'default_language',
        'languages',
        'is_bilingual',
        'bilingual_layout',
        'settings',
        'elements',
        'status',
        'version',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'width_mm' => 'decimal:2',
            'height_mm' => 'decimal:2',
            'background_gradient' => 'array',
            'background_opacity' => 'decimal:2',
            'languages' => 'array',
            'is_bilingual' => 'boolean',
            'bilingual_layout' => 'array',
            'settings' => 'array',
            'elements' => 'array',
            'version' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function certificateType(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(CertificateTemplateVersion::class, 'template_id')->orderByDesc('version');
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
