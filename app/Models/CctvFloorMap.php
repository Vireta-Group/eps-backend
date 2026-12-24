<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CctvFloorMap extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_floor_maps';

    protected $fillable = [
        'tenant_id',
        'name',
        'building',
        'floor',
        'image_url',
        'map_width',
        'map_height',
        'notes',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'map_width' => 'integer',
            'map_height' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function cameras(): HasMany
    {
        return $this->hasMany(CctvCamera::class, 'floor_map_id');
    }

    public function blindSpots(): HasMany
    {
        return $this->hasMany(CctvBlindSpot::class, 'floor_map_id');
    }
}
