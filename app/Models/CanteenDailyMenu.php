<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CanteenDailyMenu extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_daily_menus';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const MEAL_TYPES = ['breakfast', 'lunch', 'snacks', 'dinner', 'special'];

    protected $fillable = [
        'tenant_id',
        'menu_date',
        'status',
        'special_offer',
        'update_reason',
        'show_on_display_board',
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
            'menu_date' => 'date:Y-m-d',
            'show_on_display_board' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function menuItems(): HasMany
    {
        return $this->hasMany(CanteenDailyMenuItem::class, 'daily_menu_id');
    }
}
