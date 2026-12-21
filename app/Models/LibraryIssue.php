<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LibraryIssue extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_issues';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_LOST = 'lost';

    public const STATUSES = [self::STATUS_ISSUED, self::STATUS_RETURNED, self::STATUS_LOST];

    public const CONDITIONS = ['good', 'minor_damage', 'major_damage', 'unusable'];

    protected $fillable = [
        'tenant_id',
        'issue_number',
        'member_id',
        'book_id',
        'copy_id',
        'issue_date',
        'issued_at',
        'due_date',
        'return_date',
        'returned_at',
        'borrowing_period_days',
        'max_renewals',
        'renewal_count',
        'fine_per_day',
        'status',
        'condition_at_issue',
        'condition_at_return',
        'return_condition_notes',
        'is_overdue',
        'overdue_days',
        'overdue_flagged_at',
        'reminder_3day_sent_at',
        'reminder_1day_sent_at',
        'reminder_due_sent_at',
        'last_overdue_notified_on',
        'admin_alert_sent_at',
        'parent_notified_at',
        'issued_by',
        'returned_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date:Y-m-d',
            'issued_at' => 'datetime',
            'due_date' => 'date:Y-m-d',
            'return_date' => 'date:Y-m-d',
            'returned_at' => 'datetime',
            'borrowing_period_days' => 'integer',
            'max_renewals' => 'integer',
            'renewal_count' => 'integer',
            'fine_per_day' => 'decimal:2',
            'is_overdue' => 'boolean',
            'overdue_days' => 'integer',
            'overdue_flagged_at' => 'datetime',
            'reminder_3day_sent_at' => 'datetime',
            'reminder_1day_sent_at' => 'datetime',
            'reminder_due_sent_at' => 'datetime',
            'last_overdue_notified_on' => 'date:Y-m-d',
            'admin_alert_sent_at' => 'datetime',
            'parent_notified_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'member_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }

    public function copy(): BelongsTo
    {
        return $this->belongsTo(LibraryBookCopy::class, 'copy_id');
    }

    public function renewals(): HasMany
    {
        return $this->hasMany(LibraryIssueRenewal::class, 'issue_id')->orderByDesc('created_at');
    }

    public function fines(): HasMany
    {
        return $this->hasMany(LibraryFine::class, 'issue_id')->orderByDesc('created_at');
    }

    public function damageAssessment(): HasOne
    {
        return $this->hasOne(LibraryDamageAssessment::class, 'issue_id')->latestOfMany();
    }

    public function lostBook(): HasOne
    {
        return $this->hasOne(LibraryLostBook::class, 'issue_id')->latestOfMany();
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }
}
