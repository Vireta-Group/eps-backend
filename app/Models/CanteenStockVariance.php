<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenStockVariance extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_stock_variances';

    protected $fillable = [
        'tenant_id',
        'raw_material_id',
        'variance_date',
        'theoretical_usage',
        'actual_usage',
        'variance_qty',
        'variance_cost',
        'is_high_variance',
        'reason_documented',
        'recorded_by',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'variance_date' => 'date:Y-m-d',
            'theoretical_usage' => 'decimal:3',
            'actual_usage' => 'decimal:3',
            'variance_qty' => 'decimal:3',
            'variance_cost' => 'decimal:2',
            'is_high_variance' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(CanteenRawMaterial::class, 'raw_material_id');
    }
}
