<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryLostBook extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_lost_books';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_RECOVERED = 'recovered';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_PAID, self::STATUS_RECOVERED];

    public const REPORTED_BY_MEMBER = 'member';

    public const REPORTED_BY_LIBRARIAN = 'librarian';

    public const RECOVERY_ACTIONS = ['return_to_stock', 'withdrawn'];

    protected $fillable = [
        'tenant_id',
        'issue_id',
        'member_id',
        'book_id',
        'copy_id',
        'reported_by_type',
        'reported_by',
        'reported_at',
        'lost_date',
        'days_overdue',
        'price_source',
        'book_price',
        'processing_fee',
        'fine_amount',
        'fine_id',
        'status',
        'recovered_at',
        'recovery_condition',
        'recovery_action',
        'refund_amount',
        'refund_notes',
        'recovered_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'reported_at' => 'datetime',
            'lost_date' => 'date:Y-m-d',
            'days_overdue' => 'integer',
            'book_price' => 'decimal:2',
            'processing_fee' => 'decimal:2',
            'fine_amount' => 'decimal:2',
            'recovered_at' => 'datetime',
            'refund_amount' => 'decimal:2',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(LibraryIssue::class, 'issue_id');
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

    public function fine(): BelongsTo
    {
        return $this->belongsTo(LibraryFine::class, 'fine_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function recoverer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recovered_by');
    }
}
