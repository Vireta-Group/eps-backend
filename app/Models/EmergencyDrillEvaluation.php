<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencyDrillEvaluation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_drill_evaluations';

    protected $fillable = [
        'tenant_id',
        'drill_id',
        'overall_rating',
        'target_evacuation_time_seconds',
        'evacuation_time_vs_target_seconds',
        'issues_observed',
        'protocol_compliance_percent',
        'areas_of_improvement',
        'recommendations',
        'evaluated_by',
        'evaluated_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'overall_rating' => 'integer',
            'target_evacuation_time_seconds' => 'integer',
            'evacuation_time_vs_target_seconds' => 'integer',
            'issues_observed' => 'array',
            'protocol_compliance_percent' => 'float',
            'evaluated_at' => 'datetime',
        ];
    }

    public function drill(): BelongsTo
    {
        return $this->belongsTo(EmergencyDrill::class, 'drill_id');
    }

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluated_by');
    }
}
