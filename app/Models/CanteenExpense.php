<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenExpense extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_expenses';

    public const CATEGORIES = [
        'raw_material', 'staff_salary', 'utility', 'cleaning_sanitation',
        'equipment_maintenance', 'packaging', 'wastage', 'other',
    ];

    protected $fillable = [
        'tenant_id',
        'expense_date',
        'category',
        'amount',
        'description',
        'paid_to',
        'payment_method',
        'reference_no',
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

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
