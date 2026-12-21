<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryStockVerificationItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_stock_verification_items';

    public const STATUS_PRESENT = 'present';

    public const STATUS_MISSING = 'missing';

    public const STATUS_EXTRA = 'extra';

    public const STATUSES = [self::STATUS_PRESENT, self::STATUS_MISSING, self::STATUS_EXTRA];

    public const RESOLUTIONS = [
        'ok_borrowed',
        'investigation',
        'adjusted_lost',
        'adjusted_withdrawn',
        'confirmed_present',
        'dismissed',
    ];

    protected $fillable = [
        'tenant_id',
        'verification_id',
        'copy_id',
        'book_id',
        'accession_number',
        'barcode',
        'expected_present',
        'verification_status',
        'is_borrowed',
        'resolution',
        'resolution_reason',
        'resolved_at',
        'resolved_by',
        'scanned_at',
        'scanned_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'expected_present' => 'boolean',
            'is_borrowed' => 'boolean',
            'resolved_at' => 'datetime',
            'scanned_at' => 'datetime',
        ];
    }

    public function verification(): BelongsTo
    {
        return $this->belongsTo(LibraryStockVerification::class, 'verification_id');
    }

    public function copy(): BelongsTo
    {
        return $this->belongsTo(LibraryBookCopy::class, 'copy_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function scanner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by');
    }
}
