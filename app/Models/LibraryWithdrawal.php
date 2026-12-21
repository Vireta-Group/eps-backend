<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryWithdrawal extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_withdrawals';

    public const REASONS = [
        'poor_condition',
        'damaged',
        'outdated_edition',
        'low_usage',
        'duplicate',
        'obsolete_content',
        'lost_or_missing',
        'other',
    ];

    public const DISPOSAL_METHODS = ['discard', 'donate', 'sell'];

    protected $fillable = [
        'tenant_id',
        'copy_id',
        'book_id',
        'weeding_recommendation_id',
        'withdrawal_reason',
        'reason_notes',
        'disposal_method',
        'disposal_date',
        'disposal_notes',
        'buyer_or_recipient',
        'disposal_income',
        'income_recorded_at',
        'income_reference',
        'withdrawn_by',
    ];

    protected function casts(): array
    {
        return [
            'disposal_date' => 'date:Y-m-d',
            'disposal_income' => 'decimal:2',
            'income_recorded_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function copy(): BelongsTo
    {
        return $this->belongsTo(LibraryBookCopy::class, 'copy_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }

    public function recommendation(): BelongsTo
    {
        return $this->belongsTo(LibraryWeedingRecommendation::class, 'weeding_recommendation_id');
    }

    public function withdrawer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }
}
