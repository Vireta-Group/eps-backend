<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelBuilding extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_buildings';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const BUILDING_TYPES = ['boys_hostel', 'girls_hostel', 'mixed', 'staff_quarters', 'guest_house'];

    protected $fillable = [
        'tenant_id',
        'building_name',
        'building_code',
        'building_type',
        'total_floors',
        'construction_year',
        'total_capacity',
        'warden_name',
        'warden_phone',
        'location_description',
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
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function floors(): HasMany
    {
        return $this->hasMany(HostelFloor::class, 'building_id');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(HostelRoom::class, 'building_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(HostelAllocation::class, 'building_id');
    }
}
