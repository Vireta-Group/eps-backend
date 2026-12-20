<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenVendorRevenueShare extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_vendor_revenue_shares';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_RECONCILED = 'reconciled';

    public const STATUS_INVOICED = 'invoiced';

    protected $fillable = [
        'tenant_id',
        'contract_id',
        'share_month',
        'vendor_reported_sales',
        'pos_system_sales',
        'discrepancy_amount',
        'has_discrepancy',
        'school_share_percent',
        'school_share_amount',
        'final_agreed_amount',
        'status',
        'reconciled_at',
        'reconciliation_notes',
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
            'share_month' => 'date:Y-m-d',
            'vendor_reported_sales' => 'decimal:2',
            'pos_system_sales' => 'decimal:2',
            'discrepancy_amount' => 'decimal:2',
            'has_discrepancy' => 'boolean',
            'school_share_percent' => 'decimal:2',
            'school_share_amount' => 'decimal:2',
            'final_agreed_amount' => 'decimal:2',
            'reconciled_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(CanteenVendorContract::class, 'contract_id');
    }
}
