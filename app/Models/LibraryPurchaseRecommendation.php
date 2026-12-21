<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LibraryPurchaseRecommendation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_purchase_recommendations';

    public const SOURCE_HIGH_DEMAND = 'high_demand';

    public const SOURCE_LOW_STOCK = 'low_stock';

    public const SOURCE_NEW_SYLLABUS = 'new_syllabus';

    public const SOURCE_POPULAR_AUTHOR = 'popular_author';

    public const SOURCE_TEACHER_RECOMMENDATION = 'teacher_recommendation';

    public const SOURCES = [
        self::SOURCE_HIGH_DEMAND,
        self::SOURCE_LOW_STOCK,
        self::SOURCE_NEW_SYLLABUS,
        self::SOURCE_POPULAR_AUTHOR,
        self::SOURCE_TEACHER_RECOMMENDATION,
    ];

    public const PRIORITIES = ['high', 'medium', 'low'];

    public const DEMAND_INDICATORS = ['high', 'medium', 'low'];

    public const STATUS_OPEN = 'open';

    public const STATUS_CONVERTED = 'converted';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUS_FULFILLED = 'fulfilled';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_CONVERTED,
        self::STATUS_DISMISSED,
        self::STATUS_FULFILLED,
    ];

    protected $fillable = [
        'tenant_id',
        'book_id',
        'title',
        'author',
        'isbn',
        'subject',
        'class_level',
        'source',
        'current_stock',
        'available_copies',
        'reservation_queue_count',
        'demand_indicator',
        'demand_score',
        'recommended_quantity',
        'estimated_unit_cost',
        'estimated_total_cost',
        'priority',
        'reason',
        'status',
        'recommended_by',
    ];

    protected function casts(): array
    {
        return [
            'current_stock' => 'integer',
            'available_copies' => 'integer',
            'reservation_queue_count' => 'integer',
            'demand_score' => 'decimal:2',
            'recommended_quantity' => 'integer',
            'estimated_unit_cost' => 'decimal:2',
            'estimated_total_cost' => 'decimal:2',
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

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recommended_by');
    }

    public function purchaseRequest(): HasOne
    {
        return $this->hasOne(LibraryPurchaseRequest::class, 'recommendation_id');
    }
}
