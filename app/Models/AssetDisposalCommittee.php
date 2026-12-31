<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetDisposalCommittee extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_disposal_committees';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'disposal_id',
        'committee_number',
        'name',
        'purpose',
        'meeting_scheduled_at',
        'meeting_held_at',
        'meeting_location',
        'meeting_agenda',
        'minutes',
        'minutes_recorded_at',
        'minutes_recorded_by',
        'committee_report',
        'report_generated_at',
        'official_approval_number',
        'official_approval_document_path',
        'official_approval_generated_at',
        'status',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'meeting_scheduled_at' => 'datetime',
            'meeting_held_at' => 'datetime',
            'minutes_recorded_at' => 'datetime',
            'report_generated_at' => 'datetime',
            'official_approval_generated_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function disposal(): BelongsTo
    {
        return $this->belongsTo(AssetDisposal::class, 'disposal_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(AssetDisposalCommitteeMember::class, 'committee_id');
    }

    public function minutesRecordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'minutes_recorded_by');
    }
}
