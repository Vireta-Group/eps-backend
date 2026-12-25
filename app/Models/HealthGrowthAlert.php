<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthGrowthAlert extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'health_growth_alerts';

    public const ALERT_TYPES = [
        'sudden_weight_gain' => 'Sudden Weight Gain',
        'sudden_weight_loss' => 'Sudden Weight Loss',
        'growth_stunting' => 'Growth Stunting',
        'height_stagnation' => 'Height Stagnation',
        'obesity_trend' => 'Obesity Trend',
        'underweight_trend' => 'Underweight Trend',
        'abnormal_bmi' => 'Abnormal BMI',
    ];

    public const SEVERITIES = [
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
        'critical' => 'Critical',
    ];

    public const STATUSES = [
        'open' => 'Open',
        'acknowledged' => 'Acknowledged',
        'resolved' => 'Resolved',
        'dismissed' => 'Dismissed',
    ];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'alert_type',
        'severity',
        'title',
        'description',
        'measurement_date',
        'height_cm',
        'weight_kg',
        'bmi',
        'bmi_status',
        'baseline_value',
        'current_value',
        'change_percent',
        'status',
        'resolved_by',
        'resolved_at',
        'resolution_notes',
        'notified_at',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'measurement_date' => 'date:Y-m-d',
            'height_cm' => 'decimal:1',
            'weight_kg' => 'decimal:1',
            'bmi' => 'decimal:1',
            'baseline_value' => 'decimal:2',
            'current_value' => 'decimal:2',
            'change_percent' => 'decimal:2',
            'resolved_at' => 'datetime',
            'notified_at' => 'datetime',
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

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
