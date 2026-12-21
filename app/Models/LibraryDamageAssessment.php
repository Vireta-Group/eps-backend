<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryDamageAssessment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_damage_assessments';

    public const CONDITION_GOOD = 'good';

    public const CONDITION_MINOR = 'minor_damage';

    public const CONDITION_MAJOR = 'major_damage';

    public const CONDITION_UNUSABLE = 'unusable';

    public const CONDITIONS = [
        self::CONDITION_GOOD,
        self::CONDITION_MINOR,
        self::CONDITION_MAJOR,
        self::CONDITION_UNUSABLE,
    ];

    protected $fillable = [
        'tenant_id',
        'issue_id',
        'member_id',
        'book_id',
        'copy_id',
        'condition_category',
        'before_condition',
        'after_condition',
        'description',
        'photo_paths',
        'repair_estimate',
        'book_price',
        'fine_amount',
        'fine_id',
        'assessed_at',
        'assessed_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'photo_paths' => 'array',
            'repair_estimate' => 'decimal:2',
            'book_price' => 'decimal:2',
            'fine_amount' => 'decimal:2',
            'assessed_at' => 'datetime',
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

    public function disputes(): HasMany
    {
        return $this->hasMany(LibraryDamageDispute::class, 'damage_assessment_id')->orderByDesc('created_at');
    }

    public function assessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessed_by');
    }
}
