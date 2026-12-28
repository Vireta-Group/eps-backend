<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniVerificationCampaign extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_verification_campaigns';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    public const TYPE_ANNUAL = 'annual';

    public const TYPE_CONTACT = 'contact';

    public const TYPES = [
        self::TYPE_ANNUAL => 'Annual Verification',
        self::TYPE_CONTACT => 'Contact Verification',
    ];

    protected $fillable = [
        'tenant_id',
        'batch_id',
        'title',
        'campaign_year',
        'campaign_type',
        'status',
        'target_count',
        'sent_count',
        'verified_count',
        'notes',
        'started_at',
        'completed_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'campaign_year' => 'integer',
            'target_count' => 'integer',
            'sent_count' => 'integer',
            'verified_count' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AlumniBatch::class, 'batch_id');
    }

    public function requests(): HasMany
    {
        return $this->hasMany(AlumniVerificationRequest::class, 'campaign_id');
    }
}
