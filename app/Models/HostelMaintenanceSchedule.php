<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelMaintenanceSchedule extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_maintenance_schedules';

    public const SCHEDULE_TYPES = ['daily', 'weekly', 'monthly', 'quarterly', 'annual'];

    protected $fillable = [
        'tenant_id',
        'building_id',
        'schedule_type',
        'title',
        'checklist',
        'completion_rate',
        'last_completed_date',
        'is_active',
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
            'checklist' => 'array',
            'last_completed_date' => 'date:Y-m-d',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(HostelBuilding::class, 'building_id');
    }
}
