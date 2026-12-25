<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VaccinationRecord extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'student_id',
        'vaccine_name',
        'dose_number',
        'vaccination_date',
        'next_due_date',
        'healthcare_provider',
        'certificate_url',
        'notes',
        'vaccine_code',
        'brand_name',
        'given_by_type',
        'given_by_name',
        'location_type',
        'location_name',
        'batch_number',
        'verified',
        'verified_by',
        'verified_by_name',
        'verified_at',
        'campaign_id',
        'reminder_sent_at',
        'reminder_result',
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
            'vaccination_date' => 'date:Y-m-d',
            'next_due_date' => 'date:Y-m-d',
            'verified' => 'boolean',
            'verified_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'reminder_result' => 'array',
            'is_demo' => 'boolean',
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

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(HealthVaccinationCampaign::class, 'campaign_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
