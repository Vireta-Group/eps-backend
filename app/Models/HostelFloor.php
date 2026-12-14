<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelFloor extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_floors';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'tenant_id',
        'building_id',
        'floor_name',
        'floor_code',
        'supervisor_name',
        'has_common_room',
        'bathroom_count',
        'toilet_count',
        'total_rooms',
        'total_capacity',
        'status',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'has_common_room' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(HostelBuilding::class, 'building_id');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(HostelRoom::class, 'floor_id');
    }
}
