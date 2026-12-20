<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryDigitalBorrowing extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_digital_borrowings';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_RETURNED, self::STATUS_EXPIRED];

    protected $fillable = [
        'tenant_id',
        'resource_id',
        'member_id',
        'borrowed_at',
        'due_at',
        'returned_at',
        'status',
        'renewed_count',
    ];

    protected function casts(): array
    {
        return [
            'borrowed_at' => 'datetime',
            'due_at' => 'datetime',
            'returned_at' => 'datetime',
            'renewed_count' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(LibraryDigitalResource::class, 'resource_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'member_id');
    }

    public function scopeActiveNow(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)->where('due_at', '>', now());
    }

    public function isActiveNow(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->due_at !== null && $this->due_at->isFuture();
    }
}
