<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventReport extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_reports';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_FINAL = 'final';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_FINAL, self::STATUS_ARCHIVED];

    public const TYPES = ['comprehensive' => 'Comprehensive Event Report'];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'report_number',
        'title',
        'report_type',
        'executive_summary',
        'what_went_well',
        'what_could_improve',
        'recommendations',
        'photo_gallery',
        'snapshot',
        'status',
        'generated_by',
        'generated_at',
        'emailed_at',
        'email_recipients',
        'shared_to',
        'shared_at',
        'archived_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'what_went_well' => 'array',
            'what_could_improve' => 'array',
            'recommendations' => 'array',
            'photo_gallery' => 'array',
            'snapshot' => 'array',
            'generated_at' => 'datetime',
            'emailed_at' => 'datetime',
            'email_recipients' => 'array',
            'shared_to' => 'array',
            'shared_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
