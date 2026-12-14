<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelRoom extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_rooms';

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_OCCUPIED = 'occupied';

    public const STATUS_PARTIALLY_OCCUPIED = 'partially_occupied';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_UNDER_MAINTENANCE = 'under_maintenance';

    public const STATUS_INACTIVE = 'inactive';

    public const CONDITIONS = ['excellent', 'good', 'fair', 'poor', 'under_repair'];

    protected $fillable = [
        'tenant_id',
        'building_id',
        'floor_id',
        'room_type_id',
        'room_number',
        'floor_area_sqft',
        'max_capacity',
        'current_occupancy',
        'room_condition',
        'last_renovation_date',
        'photo_path',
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
            'floor_area_sqft' => 'decimal:2',
            'last_renovation_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(HostelBuilding::class, 'building_id');
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(HostelFloor::class, 'floor_id');
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(HostelRoomType::class, 'room_type_id');
    }

    public function beds(): HasMany
    {
        return $this->hasMany(HostelBed::class, 'room_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(HostelAllocation::class, 'room_id');
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(HostelRoomInspection::class, 'room_id');
    }
}
