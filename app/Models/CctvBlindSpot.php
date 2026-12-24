<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvBlindSpot extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_blind_spots';

    public const STATUSES = ['open', 'monitored', 'resolved'];

    protected $fillable = [
        'tenant_id',
        'floor_map_id',
        'camera_id',
        'label',
        'description',
        'map_x',
        'map_y',
        'area_radius',
        'status',
        'identified_by',
        'resolved_by',
        'resolved_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'map_x' => 'decimal:2',
            'map_y' => 'decimal:2',
            'area_radius' => 'decimal:2',
            'resolved_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function floorMap(): BelongsTo
    {
        return $this->belongsTo(CctvFloorMap::class, 'floor_map_id');
    }

    public function camera(): BelongsTo
    {
        return $this->belongsTo(CctvCamera::class, 'camera_id');
    }

    public function identifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'identified_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
