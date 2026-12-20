<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenVendorRenewal extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_vendor_renewals';

    protected $fillable = [
        'tenant_id',
        'contract_id',
        'new_contract_id',
        'negotiation_notes',
        'renewed_start_date',
        'renewed_end_date',
        'status',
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
            'renewed_start_date' => 'date:Y-m-d',
            'renewed_end_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(CanteenVendorContract::class, 'contract_id');
    }

    public function newContract(): BelongsTo
    {
        return $this->belongsTo(CanteenVendorContract::class, 'new_contract_id');
    }
}
