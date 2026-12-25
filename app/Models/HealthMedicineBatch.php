<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthMedicineBatch extends Model
{
    use HasFactory, HasUuids;

    public const QUALITY_CHECKS = [
        'ok' => 'OK',
        'issue' => 'Issue',
    ];

    protected $fillable = [
        'tenant_id',
        'medicine_id',
        'batch_number',
        'supplier_name',
        'purchase_date',
        'manufacturing_date',
        'expiry_date',
        'received_quantity',
        'current_quantity',
        'unit_price',
        'total_cost',
        'invoice_number',
        'invoice_url',
        'received_by',
        'quality_check',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date:Y-m-d',
            'manufacturing_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'received_quantity' => 'decimal:2',
            'current_quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'total_cost' => 'decimal:2',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function medicine(): BelongsTo
    {
        return $this->belongsTo(HealthMedicine::class, 'medicine_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
