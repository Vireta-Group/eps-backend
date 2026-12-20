<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenStockAdjustment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_stock_adjustments';

    public const TYPES = ['wastage', 'spillage', 'theft_suspected', 'quality_loss', 'correction'];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id',
        'raw_material_id',
        'adjustment_type',
        'quantity',
        'direction',
        'cost_impact',
        'reason',
        'status',
        'approved_by',
        'approved_at',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'cost_impact' => 'decimal:2',
            'approved_at' => 'datetime',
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
