<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthTreatment extends Model
{
    use HasFactory, HasUuids;

    public const TYPES = [
        'first_aid' => 'First Aid',
        'rest' => 'Rest',
        'medication' => 'Medication',
        'dressing' => 'Dressing/Wound Care',
        'ice_pack_heat' => 'Ice Pack/Heat Therapy',
        'observation' => 'Observation Only',
        'counseling' => 'Counseling',
        'combination' => 'Combination',
    ];

    public const PROCEDURES = [
        'wound_cleaning_dressing' => 'Wound Cleaning & Dressing',
        'bandaging' => 'Bandaging',
        'splinting' => 'Splinting',
        'cpr' => 'CPR (Emergency)',
        'injection' => 'Injection',
        'nebulization' => 'Nebulization',
        'custom' => 'Custom Procedure',
    ];

    protected $fillable = [
        'tenant_id',
        'visit_id',
        'treatment_plan',
        'treatment_type',
        'procedure_type',
        'procedure_name',
        'treatment_notes',
        'response_to_treatment',
        'follow_up_required',
        'follow_up_date',
        'rest_duration_minutes',
        'treated_by',
    ];

    protected function casts(): array
    {
        return [
            'follow_up_required' => 'boolean',
            'follow_up_date' => 'date:Y-m-d',
            'rest_duration_minutes' => 'integer',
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

    public function treater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'treated_by');
    }
}
