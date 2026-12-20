<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryCardTemplate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_card_templates';

    public const CARD_WIDTH_MM = 85.6;

    public const CARD_HEIGHT_MM = 54;

    protected $fillable = [
        'tenant_id',
        'name',
        'front_layout',
        'back_layout',
        'signature_path',
        'is_default',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'front_layout' => 'array',
            'back_layout' => 'array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function cards(): HasMany
    {
        return $this->hasMany(LibraryCard::class, 'template_id');
    }
}
