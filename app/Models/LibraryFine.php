<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryFine extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_fines';

    public const TYPE_OVERDUE = 'overdue';

    public const TYPE_DAMAGE = 'damage';

    public const TYPE_LOST = 'lost';

    public const TYPES = [self::TYPE_OVERDUE, self::TYPE_DAMAGE, self::TYPE_LOST];

    public const STATUS_PENDING = 'pending';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_PAID = 'paid';

    public const STATUS_WAIVED = 'waived';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PARTIAL,
        self::STATUS_PAID,
        self::STATUS_WAIVED,
    ];

    public const PAYMENT_METHODS = ['cash', 'online', 'wallet'];

    protected $fillable = [
        'tenant_id',
        'fine_number',
        'member_id',
        'issue_id',
        'book_id',
        'copy_id',
        'type',
        'source_id',
        'fine_per_day',
        'overdue_days',
        'fine_date',
        'total_amount',
        'waived_amount',
        'paid_amount',
        'balance_amount',
        'status',
        'is_finalized',
        'last_calculated_on',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'fine_per_day' => 'decimal:2',
            'overdue_days' => 'integer',
            'fine_date' => 'date:Y-m-d',
            'total_amount' => 'decimal:2',
            'waived_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'balance_amount' => 'decimal:2',
            'is_finalized' => 'boolean',
            'last_calculated_on' => 'date:Y-m-d',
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

    public function issue(): BelongsTo
    {
        return $this->belongsTo(LibraryIssue::class, 'issue_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }

    public function copy(): BelongsTo
    {
        return $this->belongsTo(LibraryBookCopy::class, 'copy_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(LibraryFinePayment::class, 'fine_id')->orderByDesc('paid_at');
    }

    public function waivers(): HasMany
    {
        return $this->hasMany(LibraryFineWaiver::class, 'fine_id')->orderByDesc('created_at');
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(LibraryDamageDispute::class, 'fine_id')->orderByDesc('created_at');
    }
}
