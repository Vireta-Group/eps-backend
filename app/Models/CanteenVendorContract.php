<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CanteenVendorContract extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_vendor_contracts';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_TERMINATED = 'terminated';

    public const CONTRACT_TYPES = ['full_rent', 'partial_space_rent', 'revenue_sharing', 'management'];

    protected $fillable = [
        'tenant_id',
        'vendor_name',
        'business_name',
        'business_address',
        'owner_name',
        'owner_nid',
        'contact_phone',
        'contact_email',
        'business_registration_no',
        'contract_type',
        'contract_start_date',
        'contract_end_date',
        'terms_and_conditions',
        'penalty_clauses',
        'renewal_option',
        'contract_document_path',
        'status',
        'termination_reason',
        'terminated_at',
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
            'contract_start_date' => 'date:Y-m-d',
            'contract_end_date' => 'date:Y-m-d',
            'renewal_option' => 'boolean',
            'terminated_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function terms(): HasOne
    {
        return $this->hasOne(CanteenVendorContractTerm::class, 'contract_id');
    }

    public function rentSetting(): HasOne
    {
        return $this->hasOne(CanteenVendorRentSetting::class, 'contract_id');
    }

    public function rentInvoices(): HasMany
    {
        return $this->hasMany(CanteenVendorRentInvoice::class, 'contract_id');
    }

    public function revenueShares(): HasMany
    {
        return $this->hasMany(CanteenVendorRevenueShare::class, 'contract_id');
    }

    public function complaints(): HasMany
    {
        return $this->hasMany(CanteenVendorComplaint::class, 'contract_id');
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(CanteenHygieneInspection::class, 'contract_id');
    }

    public function renewals(): HasMany
    {
        return $this->hasMany(CanteenVendorRenewal::class, 'contract_id');
    }
}
