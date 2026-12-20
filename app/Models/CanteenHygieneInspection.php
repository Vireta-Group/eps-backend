<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenHygieneInspection extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_hygiene_inspections';

    protected $fillable = [
        'tenant_id',
        'contract_id',
        'inspection_date',
        'inspector_id',
        'food_storage_score',
        'cooking_area_score',
        'staff_hygiene_score',
        'water_quality_score',
        'waste_disposal_score',
        'pest_control_score',
        'temperature_score',
        'expiry_check_score',
        'total_score',
        'min_pass_score',
        'passed',
        'warning_issued',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
        'inspector_id',
    ];

    protected function casts(): array
    {
        return [
            'inspection_date' => 'date:Y-m-d',
            'food_storage_score' => 'decimal:2',
            'cooking_area_score' => 'decimal:2',
            'staff_hygiene_score' => 'decimal:2',
            'water_quality_score' => 'decimal:2',
            'waste_disposal_score' => 'decimal:2',
            'pest_control_score' => 'decimal:2',
            'temperature_score' => 'decimal:2',
            'expiry_check_score' => 'decimal:2',
            'total_score' => 'decimal:2',
            'min_pass_score' => 'decimal:2',
            'passed' => 'boolean',
            'warning_issued' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(CanteenVendorContract::class, 'contract_id');
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }
}
