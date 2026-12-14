<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelRule extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_rules';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const CATEGORIES = [
        'curfew_violation', 'unauthorized_absence', 'substance_abuse', 'noise_disturbance',
        'property_damage', 'unauthorized_visitor', 'prohibited_items', 'food_policy',
        'cleanliness_violation', 'bullying', 'theft', 'custom',
    ];

    public const SEVERITIES = ['minor', 'moderate', 'serious', 'critical'];

    protected $fillable = [
        'tenant_id',
        'rule_name',
        'category',
        'custom_category',
        'description',
        'default_severity',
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

    public function violations(): HasMany
    {
        return $this->hasMany(HostelViolation::class, 'rule_id');
    }
}
