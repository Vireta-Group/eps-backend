<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateTypeField extends Model
{
    use HasFactory, HasUuids;

    public const FIELD_TYPES = [
        'text' => 'Text',
        'multi_line' => 'Multi-line Text',
        'date' => 'Date',
        'number' => 'Number',
        'dropdown' => 'Dropdown',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_type_id',
        'field_key',
        'label',
        'field_type',
        'options',
        'default_value',
        'placeholder',
        'help_text',
        'is_required',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'is_required' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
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
}
