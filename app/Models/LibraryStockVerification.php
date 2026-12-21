<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryStockVerification extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_stock_verifications';

    public const TYPE_ANNUAL = 'annual';

    public const TYPE_PERIODIC = 'periodic';

    public const TYPE_RANDOM_SAMPLING = 'random_sampling';

    public const TYPE_SPOT_CHECK = 'spot_check';

    public const TYPES = [
        self::TYPE_ANNUAL,
        self::TYPE_PERIODIC,
        self::TYPE_RANDOM_SAMPLING,
        self::TYPE_SPOT_CHECK,
    ];

    public const STATUS_PLANNED = 'planned';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_PLANNED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COMPLETED,
        self::STATUS_ARCHIVED,
    ];

    public const SCOPE_TYPES = ['all', 'section', 'shelf'];

    protected $fillable = [
        'tenant_id',
        'title',
        'verification_type',
        'scope_type',
        'section_name',
        'shelf_id',
        'sample_size',
        'scheduled_date',
        'status',
        'started_at',
        'completed_at',
        'archived_at',
        'expected_count',
        'scanned_count',
        'present_count',
        'missing_count',
        'extra_count',
        'report_snapshot',
        'notes',
        'conducted_by',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'sample_size' => 'integer',
            'scheduled_date' => 'date:Y-m-d',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'archived_at' => 'datetime',
            'expected_count' => 'integer',
            'scanned_count' => 'integer',
            'present_count' => 'integer',
            'missing_count' => 'integer',
            'extra_count' => 'integer',
            'report_snapshot' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function shelf(): BelongsTo
    {
        return $this->belongsTo(LibraryShelf::class, 'shelf_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(LibraryStockVerificationItem::class, 'verification_id');
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conducted_by');
    }
}
