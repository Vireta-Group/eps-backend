<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventTask extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_tasks';

    public const CATEGORY_PRE = 'pre_event';

    public const CATEGORY_DURING = 'during_event';

    public const CATEGORY_POST = 'post_event';

    public const CATEGORIES = [
        self::CATEGORY_PRE => 'Pre-event Task',
        self::CATEGORY_DURING => 'During Event Task',
        self::CATEGORY_POST => 'Post-event Task',
    ];

    public const PRIORITY_HIGH = 'high';

    public const PRIORITY_MEDIUM = 'medium';

    public const PRIORITY_LOW = 'low';

    public const PRIORITIES = [
        self::PRIORITY_HIGH => 'High',
        self::PRIORITY_MEDIUM => 'Medium',
        self::PRIORITY_LOW => 'Low',
    ];

    public const STATUS_NOT_STARTED = 'not_started';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_NOT_STARTED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COMPLETED,
        self::STATUS_BLOCKED,
        self::STATUS_CANCELLED,
    ];

    public const ASSIGNEE_TYPES = ['user', 'staff', 'volunteer'];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'title',
        'description',
        'category',
        'priority',
        'assigned_to_type',
        'assigned_to_id',
        'assigned_to_name',
        'due_at',
        'estimated_hours',
        'resources_needed',
        'budget_allocation',
        'status',
        'blocked_reason',
        'completed_at',
        'completed_by',
        'evidence_path',
        'evidence_note',
        'overdue_notified_at',
        'sort_order',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'estimated_hours' => 'decimal:2',
            'budget_allocation' => 'decimal:2',
            'completed_at' => 'datetime',
            'overdue_notified_at' => 'datetime',
            'sort_order' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    /** Tasks that must be completed before this task. */
    public function dependencies(): BelongsToMany
    {
        return $this->belongsToMany(
            EventTask::class,
            'event_task_dependencies',
            'task_id',
            'depends_on_task_id'
        )->withTimestamps();
    }

    /** Tasks that depend on this task. */
    public function dependents(): BelongsToMany
    {
        return $this->belongsToMany(
            EventTask::class,
            'event_task_dependencies',
            'depends_on_task_id',
            'task_id'
        )->withTimestamps();
    }

    public function dependencyLinks(): HasMany
    {
        return $this->hasMany(EventTaskDependency::class, 'task_id');
    }

    public function isOverdue(): bool
    {
        return $this->due_at !== null
            && $this->due_at->isPast()
            && ! in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED], true);
    }
}
