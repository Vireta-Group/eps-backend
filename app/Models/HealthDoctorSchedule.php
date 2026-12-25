<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthDoctorSchedule extends Model
{
    use HasFactory, HasUuids;

    public const PURPOSES = [
        'general_consultation' => 'General Consultation',
        'health_checkup_day' => 'Health Checkup Day',
        'vaccination_day' => 'Vaccination Day',
        'specialist_visit' => 'Specialist Visit',
        'custom' => 'Custom',
    ];

    public const STATUSES = [
        'draft' => 'Draft',
        'published' => 'Published',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'doctor_id',
        'visit_date',
        'start_time',
        'end_time',
        'duration_minutes',
        'purpose',
        'purpose_notes',
        'location',
        'max_patients',
        'status',
        'published_at',
        'reminder_sent_at',
        'notification_result',
        'reminder_result',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'visit_date' => 'date:Y-m-d',
            'duration_minutes' => 'integer',
            'max_patients' => 'integer',
            'published_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'notification_result' => 'array',
            'reminder_result' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(HealthDoctor::class, 'doctor_id');
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(HealthAppointment::class, 'schedule_id');
    }
}
