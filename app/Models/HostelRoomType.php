<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelRoomType extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_room_types';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'tenant_id',
        'type_name',
        'description',
        'max_occupancy',
        'has_attached_bathroom',
        'has_ac',
        'has_fan',
        'study_tables',
        'wardrobes',
        'has_balcony',
        'has_tv',
        'has_wifi',
        'custom_amenity',
        'monthly_fee',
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
            'has_attached_bathroom' => 'boolean',
            'has_ac' => 'boolean',
            'has_fan' => 'boolean',
            'has_balcony' => 'boolean',
            'has_tv' => 'boolean',
            'has_wifi' => 'boolean',
            'monthly_fee' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(HostelRoom::class, 'room_type_id');
    }
}
