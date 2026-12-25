<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthAppointment extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'booked' => 'Booked',
        'checked_in' => 'Checked In',
        'in_progress' => 'In Progress',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'no_show' => 'No Show',
    ];

    public const BOOKING_SOURCES = [
        'online' => 'Online (Student/Parent App)',
        'walk_in' => 'Walk-in',
        'phone' => 'Phone',
        'front_desk' => 'Front Desk',
    ];

    protected $fillable = [
        'tenant_id',
        'schedule_id',
        'doctor_id',
        'appointment_code',
        'patient_type',
        'patient_id',
        'patient_name',
        'patient_code',
        'class_name',
        'section_name',
        'department',
        'booked_by',
        'booking_source',
        'appointment_date',
        'appointment_time',
        'token_number',
        'token_code',
        'status',
        'checked_in_at',
        'started_at',
        'completed_at',
        'chief_complaint',
        'notes',
        'visit_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'appointment_date' => 'date:Y-m-d',
            'token_number' => 'integer',
            'checked_in_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(HealthDoctorSchedule::class, 'schedule_id');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(HealthDoctor::class, 'doctor_id');
    }

    public function booker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(HealthVisit::class, 'visit_id');
    }
}
