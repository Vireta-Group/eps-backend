<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthDiagnosis extends Model
{
    use HasFactory, HasUuids;

    public const CATEGORIES = [
        'fever_infection' => 'Fever/Infection',
        'headache_migraine' => 'Headache/Migraine',
        'stomach_pain_gi' => 'Stomach Pain/GI Issue',
        'injury_wound' => 'Injury/Wound',
        'respiratory' => 'Respiratory Issue',
        'eye_ear_nose' => 'Eye/Ear/Nose',
        'skin' => 'Skin Problem',
        'mental_emotional' => 'Mental/Emotional',
        'dental' => 'Dental',
        'allergy_reaction' => 'Allergy Reaction',
        'fatigue_weakness' => 'Fatigue/Weakness',
        'custom' => 'Custom',
    ];

    public const SEVERITIES = [
        'mild' => 'Mild',
        'moderate' => 'Moderate',
        'severe' => 'Severe',
        'critical' => 'Critical',
    ];

    protected $fillable = [
        'tenant_id',
        'visit_id',
        'primary_diagnosis',
        'icd_code',
        'secondary_diagnosis',
        'category',
        'severity',
        'clinical_notes',
        'differential_diagnosis',
        'diagnosed_by',
    ];

    protected function casts(): array
    {
        return [];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(HealthVisit::class, 'visit_id');
    }

    public function diagnoser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diagnosed_by');
    }
}
