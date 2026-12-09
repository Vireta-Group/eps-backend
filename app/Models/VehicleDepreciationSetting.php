<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehicleDepreciationSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'vehicle_depreciation_settings';

    public const METHOD_STRAIGHT_LINE = 'straight_line';

    public const METHOD_REDUCING_BALANCE = 'reducing_balance';

    protected $fillable = [
        'tenant_id',
        'vehicle_id',
        'method',
        'useful_life_years',
        'salvage_value',
        'depreciation_rate',
        'last_depreciated_month',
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
            'salvage_value' => 'decimal:2',
            'depreciation_rate' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }
}
