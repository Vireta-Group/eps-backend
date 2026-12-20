<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenSpecialPrice extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_special_prices';

    public const PRICE_TYPES = ['discounted_price', 'percent_off'];

    protected $fillable = [
        'tenant_id',
        'item_id',
        'occasion',
        'price_type',
        'special_price',
        'percent_off',
        'start_date',
        'end_date',
        'time_slot',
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
            'special_price' => 'decimal:2',
            'percent_off' => 'decimal:2',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CanteenItem::class, 'item_id');
    }
}
