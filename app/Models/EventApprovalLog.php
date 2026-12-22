<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventApprovalLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_approval_logs';

    public const ACTION_SUBMITTED = 'submitted';

    public const ACTION_DEPARTMENT_FORWARDED = 'department_forwarded';

    public const ACTION_DEPARTMENT_REJECTED = 'department_rejected';

    public const ACTION_APPROVED = 'approved';

    public const ACTION_REJECTED = 'rejected';

    public const ACTION_STATUS_CHANGED = 'status_changed';

    public const ACTION_DUPLICATED = 'duplicated';

    protected $fillable = [
        'tenant_id',
        'event_id',
        'action',
        'actor_id',
        'actor_name',
        'actor_role',
        'comments',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
