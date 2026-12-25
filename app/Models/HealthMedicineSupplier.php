<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthMedicineSupplier extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'supplier_code',
        'name',
        'contact_person',
        'phone',
        'email',
        'address',
        'notes',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function medicines(): HasMany
    {
        return $this->hasMany(HealthMedicine::class, 'preferred_supplier_id');
    }

    public function stockEntries(): HasMany
    {
        return $this->hasMany(HealthStockEntry::class, 'supplier_id');
    }

    public function purchaseRequestItems(): HasMany
    {
        return $this->hasMany(HealthPurchaseRequestItem::class, 'preferred_supplier_id');
    }
}
