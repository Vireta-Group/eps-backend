<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetMaintenanceAssignmentRule extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_assignment_rules';

    public const ASSIGNMENT_INTERNAL = 'internal_staff';

    public const ASSIGNMENT_EXTERNAL = 'external_vendor';

    public const ASSIGNMENT_TYPES = [
        self::ASSIGNMENT_INTERNAL => 'Internal Maintenance Staff',
        self::ASSIGNMENT_EXTERNAL => 'External Vendor',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_category_id',
        'rule_name',
        'priority',
        'assignment_type',
        'assigned_user_id',
        'assigned_vendor_id',
        'assigned_name',
        'is_active',
        'sort_order',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function assignedVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'assigned_vendor_id');
    }
}
