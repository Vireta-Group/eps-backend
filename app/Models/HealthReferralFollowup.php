<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthReferralFollowup extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'referral_id',
        'appointment_date',
        'doctor_findings',
        'external_diagnosis',
        'treatment_plan',
        'followup_instructions',
        'next_appointment_date',
        'report_uploads',
        'parent_reminder_sent_at',
        'reminder_result',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'appointment_date' => 'date:Y-m-d',
            'next_appointment_date' => 'date:Y-m-d',
            'report_uploads' => 'array',
            'parent_reminder_sent_at' => 'datetime',
            'reminder_result' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(HealthReferral::class, 'referral_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
