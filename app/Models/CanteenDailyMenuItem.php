<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenDailyMenuItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_daily_menu_items';

    protected $fillable = [
        'tenant_id',
        'daily_menu_id',
        'item_id',
        'variant_id',
        'meal_type',
        'display_price',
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
            'display_price' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function dailyMenu(): BelongsTo
    {
        return $this->belongsTo(CanteenDailyMenu::class, 'daily_menu_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CanteenItem::class, 'item_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CanteenItemVariant::class, 'variant_id');
    }
}
