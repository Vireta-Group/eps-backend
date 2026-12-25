<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthRestRecord extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'resting' => 'Resting',
        'discharged' => 'Discharged',
    ];

    protected $fillable = [
        'tenant_id',
        'visit_id',
        'bed_id',
        'bed_number',
        'patient_type',
        'patient_id',
        'patient_name',
        'class_name',
        'section_name',
        'department',
        'started_at',
        'expected_duration_minutes',
        'ended_at',
        'status',
        'discharge_notes',
        'discharged_by',
        'parent_notified_at',
        'teacher_notified_at',
        'notification_result',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'expected_duration_minutes' => 'integer',
            'ended_at' => 'datetime',
            'parent_notified_at' => 'datetime',
            'teacher_notified_at' => 'datetime',
            'notification_result' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(HealthVisit::class, 'visit_id');
    }

    public function bed(): BelongsTo
    {
        return $this->belongsTo(HealthRestBed::class, 'bed_id');
    }

    public function discharger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discharged_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
