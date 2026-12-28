<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniDonationFundReport extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_fund_reports';

    public const TYPE_QUARTERLY = 'quarterly';

    public const TYPE_ANNUAL = 'annual';

    public const TYPE_FINAL = 'final';

    public const TYPES = [
        self::TYPE_QUARTERLY => 'Quarterly Update',
        self::TYPE_ANNUAL => 'Annual Report',
        self::TYPE_FINAL => 'Final Report',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'report_type',
        'title',
        'period_label',
        'period_start',
        'period_end',
        'total_collected',
        'total_expense',
        'remaining_balance',
        'expense_breakdown',
        'beneficiary_info',
        'photo_evidence',
        'before_image_url',
        'after_image_url',
        'future_plan',
        'accounting_snapshot',
        'is_published',
        'published_at',
        'generated_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'total_collected' => 'decimal:2',
            'total_expense' => 'decimal:2',
            'remaining_balance' => 'decimal:2',
            'expense_breakdown' => 'array',
            'photo_evidence' => 'array',
            'accounting_snapshot' => 'array',
            'is_published' => 'boolean',
            'published_at' => 'datetime',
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
}
