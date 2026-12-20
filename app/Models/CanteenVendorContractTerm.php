<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenVendorContractTerm extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_vendor_contract_terms';

    protected $fillable = [
        'tenant_id',
        'contract_id',
        'allowed_menu_items',
        'max_price_range',
        'operating_hours_from',
        'operating_hours_to',
        'hygiene_standards',
        'prohibited_items',
        'quality_standards',
        'inspection_rights',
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
            'allowed_menu_items' => 'array',
            'max_price_range' => 'decimal:2',
            'prohibited_items' => 'array',
            'inspection_rights' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(CanteenVendorContract::class, 'contract_id');
    }
}
