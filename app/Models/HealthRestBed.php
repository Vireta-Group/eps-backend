<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthRestBed extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'available' => 'Available',
        'occupied' => 'Occupied',
        'maintenance' => 'Maintenance',
    ];

    public const TYPES = [
        'general' => 'General Bed',
        'observation' => 'Observation Bed',
        'recovery' => 'Recovery Bed',
        'isolation' => 'Isolation Bed',
    ];

    protected $fillable = [
        'tenant_id',
        'bed_number',
        'room_name',
        'bed_type',
        'status',
        'notes',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function restRecords(): HasMany
    {
        return $this->hasMany(HealthRestRecord::class, 'bed_id');
    }

    public function activeRestRecord()
    {
        return $this->hasOne(HealthRestRecord::class, 'bed_id')->where('status', 'resting');
    }
}
