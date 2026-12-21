<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LibraryWeedingRecommendation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_weeding_recommendations';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_DISMISSED,
        self::STATUS_WITHDRAWN,
    ];

    public const CRITERIA = [
        'no_issue_years',
        'condition_poor_damaged',
        'outdated_edition',
        'duplicate_copies',
        'low_usage',
    ];

    protected $fillable = [
        'tenant_id',
        'book_id',
        'copy_id',
        'criteria',
        'reason',
        'last_borrowed_at',
        'days_since_last_issue',
        'copy_condition',
        'duplicate_count',
        'issue_count',
        'status',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
    ];

    protected function casts(): array
    {
        return [
            'criteria' => 'array',
            'last_borrowed_at' => 'date:Y-m-d',
            'days_since_last_issue' => 'integer',
            'duplicate_count' => 'integer',
            'issue_count' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }

    public function copy(): BelongsTo
    {
        return $this->belongsTo(LibraryBookCopy::class, 'copy_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function withdrawal(): HasOne
    {
        return $this->hasOne(LibraryWithdrawal::class, 'weeding_recommendation_id');
    }
}
