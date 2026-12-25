<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthReferral extends Model
{
    use HasFactory, HasUuids;

    public const REFERRED_TO_TYPES = [
        'external_doctor' => 'External Doctor',
        'hospital_clinic' => 'Nearby Hospital/Clinic',
        'emergency_hospital' => 'Emergency Hospital',
        'specialist' => 'Specialist',
    ];

    public const URGENCIES = [
        'routine' => 'Routine (today or tomorrow)',
        'urgent' => 'Urgent (today)',
        'emergency' => 'Emergency (immediately)',
    ];

    public const STATUSES = [
        'pending' => 'Pending',
        'completed' => 'Completed',
        'follow_up' => 'Follow-up Required',
        'cancelled' => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'visit_id',
        'referral_code',
        'patient_type',
        'patient_id',
        'patient_name',
        'referral_date',
        'referral_time',
        'referring_staff_id',
        'referring_name',
        'referred_to_type',
        'referred_to_name',
        'specialty',
        'destination_address',
        'referral_reason',
        'urgency',
        'referral_note',
        'documents_sent',
        'transport_arranged',
        'accompanied_by',
        'accompanying_staff_id',
        'is_emergency',
        'ambulance_called_at',
        'ambulance_contact_number',
        'ambulance_call_notes',
        'hospital_contact_name',
        'hospital_contact_phone',
        'status',
        'parent_notification_result',
        'admin_notification_result',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'referral_date' => 'date:Y-m-d',
            'documents_sent' => 'array',
            'transport_arranged' => 'boolean',
            'is_emergency' => 'boolean',
            'ambulance_called_at' => 'datetime',
            'parent_notification_result' => 'array',
            'admin_notification_result' => 'array',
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

    public function referringStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referring_staff_id');
    }

    public function accompanyingStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accompanying_staff_id');
    }

    public function followups(): HasMany
    {
        return $this->hasMany(HealthReferralFollowup::class, 'referral_id');
    }
}
