<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniDonationFundUsage extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_fund_usages';

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'fund_id',
        'accounting_usage_id',
        'expense_category',
        'title',
        'description',
        'amount',
        'usage_date',
        'payee',
        'payment_method',
        'beneficiary_info',
        'is_beneficiary_anonymized',
        'photo_evidence_url',
        'before_image_url',
        'after_image_url',
        'voucher_id',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'usage_date' => 'date:Y-m-d',
            'is_beneficiary_anonymized' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AlumniDonationCampaign::class, 'campaign_id');
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(AccountingRestrictedFund::class, 'fund_id');
    }

    public function accountingUsage(): BelongsTo
    {
        return $this->belongsTo(AccountingRestrictedFundUsage::class, 'accounting_usage_id');
    }
}
