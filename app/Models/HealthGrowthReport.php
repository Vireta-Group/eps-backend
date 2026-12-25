<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthGrowthReport extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'health_growth_reports';

    public const REPORT_TYPES = [
        'growth_report' => 'Growth Report',
        'who_comparison' => 'WHO Growth Comparison',
        'annual_summary' => 'Annual Growth Summary',
    ];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'report_type',
        'period_from',
        'period_to',
        'height_cm',
        'weight_kg',
        'bmi',
        'bmi_status',
        'percentile_height',
        'percentile_weight',
        'percentile_bmi',
        'growth_summary',
        'recommendations',
        'report_payload',
        'sent_to_parent',
        'parent_notified_at',
        'notification_result',
        'generated_by',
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
            'period_from' => 'date:Y-m-d',
            'period_to' => 'date:Y-m-d',
            'height_cm' => 'decimal:1',
            'weight_kg' => 'decimal:1',
            'bmi' => 'decimal:1',
            'percentile_height' => 'decimal:2',
            'percentile_weight' => 'decimal:2',
            'percentile_bmi' => 'decimal:2',
            'report_payload' => 'array',
            'sent_to_parent' => 'boolean',
            'parent_notified_at' => 'datetime',
            'notification_result' => 'array',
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

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
