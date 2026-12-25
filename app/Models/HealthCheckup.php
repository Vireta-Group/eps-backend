<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthCheckup extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'student_id',
        'checkup_date',
        'checkup_type',
        'doctor_name',
        'findings',
        'recommendations',
        'follow_up_date',
        'report_url',
        'schedule_id',
        'status',
        'findings_level',
        'referral_required',
        'parent_notified',
        'parent_notified_at',
        'notification_result',
        'status_reason',
        'consent_required',
        'consent_given',
        'consent_by',
        'consent_at',
        'examiner_id',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'checkup_date' => 'date:Y-m-d',
            'follow_up_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
            'referral_required' => 'boolean',
            'parent_notified' => 'boolean',
            'parent_notified_at' => 'datetime',
            'notification_result' => 'array',
            'consent_required' => 'boolean',
            'consent_given' => 'boolean',
            'consent_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(HealthCheckupSchedule::class, 'schedule_id');
    }

    public function examiner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'examiner_id');
    }
}
