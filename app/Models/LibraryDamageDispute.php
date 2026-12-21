<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryDamageDispute extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_damage_disputes';

    public const STATUS_PENDING = 'pending';

    public const STATUS_UPHELD = 'upheld';

    public const STATUS_WAIVED = 'waived';

    public const STATUS_PARTIALLY_WAIVED = 'partially_waived';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_UPHELD,
        self::STATUS_WAIVED,
        self::STATUS_PARTIALLY_WAIVED,
    ];

    public const DECISIONS = [self::STATUS_UPHELD, self::STATUS_WAIVED, self::STATUS_PARTIALLY_WAIVED];

    protected $fillable = [
        'tenant_id',
        'damage_assessment_id',
        'fine_id',
        'member_id',
        'reason',
        'evidence_photo_paths',
        'status',
        'waived_amount',
        'decision_notes',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'evidence_photo_paths' => 'array',
            'waived_amount' => 'decimal:2',
            'reviewed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(LibraryDamageAssessment::class, 'damage_assessment_id');
    }

    public function fine(): BelongsTo
    {
        return $this->belongsTo(LibraryFine::class, 'fine_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'member_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
