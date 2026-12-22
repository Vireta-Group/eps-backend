<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventChecklist extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_checklists';

    public const TYPE_PRE_EVENT = 'pre_event';

    public const TYPE_EVENT_DAY = 'event_day';

    public const TYPE_POST_EVENT = 'post_event';

    public const TYPE_CUSTOM = 'custom';

    public const TYPES = [
        self::TYPE_PRE_EVENT,
        self::TYPE_EVENT_DAY,
        self::TYPE_POST_EVENT,
        self::TYPE_CUSTOM,
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'template_id',
        'title',
        'checklist_type',
        'description',
        'last_alert_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'last_alert_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(EventChecklistTemplate::class, 'template_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(EventChecklistItem::class, 'checklist_id')->orderBy('sort_order');
    }
}
