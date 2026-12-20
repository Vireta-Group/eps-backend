<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenVendorRentSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_vendor_rent_settings';

    public const FREQUENCIES = ['monthly', 'quarterly', 'yearly_advance'];

    protected $fillable = [
        'tenant_id',
        'contract_id',
        'monthly_rent',
        'payment_frequency',
        'due_day',
        'late_penalty_percent',
        'auto_invoice',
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
            'monthly_rent' => 'decimal:2',
            'due_day' => 'integer',
            'late_penalty_percent' => 'decimal:2',
            'auto_invoice' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(CanteenVendorContract::class, 'contract_id');
    }
}
