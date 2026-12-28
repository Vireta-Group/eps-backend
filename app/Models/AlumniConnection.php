<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniConnection extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_connections';

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REMOVED = 'removed';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_ACCEPTED => 'Accepted',
        self::STATUS_IGNORED => 'Ignored',
        self::STATUS_CANCELLED => 'Cancelled',
        self::STATUS_REMOVED => 'Removed',
    ];

    protected $fillable = [
        'tenant_id',
        'requester_alumni_id',
        'addressee_alumni_id',
        'status',
        'message',
        'responded_at',
    ];

    protected function casts(): array
    {
        return [
            'responded_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'requester_alumni_id');
    }

    public function addressee(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'addressee_alumni_id');
    }
}
