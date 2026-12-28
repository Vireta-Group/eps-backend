<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniDonationCampaign extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_campaigns';

    public const TYPE_SCHOLARSHIP = 'scholarship_fund';

    public const TYPE_INFRASTRUCTURE = 'infrastructure_development';

    public const TYPE_LIBRARY = 'library_development';

    public const TYPE_SPORTS = 'sports_facility';

    public const TYPE_LABORATORY = 'laboratory_equipment';

    public const TYPE_POOR_STUDENT = 'poor_student_support';

    public const TYPE_DISASTER_RELIEF = 'disaster_relief';

    public const TYPE_GENERAL = 'general_fund';

    public const TYPE_CUSTOM = 'custom_purpose';

    public const TYPES = [
        self::TYPE_SCHOLARSHIP => 'Scholarship Fund',
        self::TYPE_INFRASTRUCTURE => 'Infrastructure Development',
        self::TYPE_LIBRARY => 'Library Development',
        self::TYPE_SPORTS => 'Sports Facility',
        self::TYPE_LABORATORY => 'Laboratory Equipment',
        self::TYPE_POOR_STUDENT => 'Poor Student Support',
        self::TYPE_DISASTER_RELIEF => 'Disaster Relief',
        self::TYPE_GENERAL => 'General Fund',
        self::TYPE_CUSTOM => 'Custom Purpose',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_PAUSED => 'Paused',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    public const RECURRING_ANNUAL_SCHOLARSHIP = 'annual_scholarship_fund';

    public const RECURRING_MONTHLY_OPERATING = 'monthly_operating_fund';

    public const RECURRING_CUSTOM = 'custom_recurring';

    public const RECURRING_TYPES = [
        self::RECURRING_ANNUAL_SCHOLARSHIP => 'Annual Scholarship Fund (Yearly)',
        self::RECURRING_MONTHLY_OPERATING => 'Monthly Operating Fund',
        self::RECURRING_CUSTOM => 'Custom Recurring',
    ];

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_QUARTERLY = 'quarterly';

    public const FREQUENCY_ANNUAL = 'annual';

    public const FREQUENCIES = [
        self::FREQUENCY_MONTHLY => 'Monthly',
        self::FREQUENCY_QUARTERLY => 'Quarterly',
        self::FREQUENCY_ANNUAL => 'Annual',
    ];

    protected $fillable = [
        'tenant_id',
        'title',
        'slug',
        'campaign_type',
        'description',
        'story',
        'target_amount',
        'raised_amount',
        'collected_amount',
        'donor_count',
        'start_date',
        'end_date',
        'cover_image_url',
        'media_url',
        'media_type',
        'fund_usage_plan',
        'custom_share_message',
        'status',
        'is_featured',
        'is_recurring',
        'recurring_frequency',
        'recurring_type',
        'accounting_fund_id',
        'published_at',
        'paused_at',
        'completed_at',
        'cancelled_at',
        'created_by',
        'updated_by',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'target_amount' => 'decimal:2',
            'raised_amount' => 'decimal:2',
            'collected_amount' => 'decimal:2',
            'donor_count' => 'integer',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'is_featured' => 'boolean',
            'is_recurring' => 'boolean',
            'published_at' => 'datetime',
            'paused_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function accountingFund(): BelongsTo
    {
        return $this->belongsTo(AccountingRestrictedFund::class, 'accounting_fund_id');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(AlumniDonationCampaignUpdate::class, 'campaign_id');
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(AlumniDonationCampaignMilestone::class, 'campaign_id');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(AlumniDonationShare::class, 'campaign_id');
    }

    public function donations(): HasMany
    {
        return $this->hasMany(AlumniDonation::class, 'campaign_id');
    }

    public function recurringDonations(): HasMany
    {
        return $this->hasMany(AlumniDonationRecurring::class, 'campaign_id');
    }

    public function fundUsages(): HasMany
    {
        return $this->hasMany(AlumniDonationFundUsage::class, 'campaign_id');
    }

    public function fundReports(): HasMany
    {
        return $this->hasMany(AlumniDonationFundReport::class, 'campaign_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
