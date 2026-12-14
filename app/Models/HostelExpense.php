<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelExpense extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_expenses';

    public const EXPENSE_TYPES = [
        'electricity', 'water', 'gas', 'internet', 'generator',
        'cleaning_materials', 'pest_control', 'waste_disposal',
        'security_salary', 'security_equipment',
        'furniture_purchase', 'furniture_repair', 'bedding_linen',
        'common_equipment', 'medical_supplies', 'renovation',
        'repair', 'other', 'custom',
    ];

    protected $fillable = [
        'tenant_id',
        'expense_type',
        'custom_category',
        'building_id',
        'floor_id',
        'expense_date',
        'amount',
        'description',
        'vendor',
        'invoice_path',
        'payment_method',
        'source',
        'source_reference_id',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(HostelBuilding::class, 'building_id');
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(HostelFloor::class, 'floor_id');
    }
}
