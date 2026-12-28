<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniMessageThread extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_message_threads';

    public const TYPE_DIRECT = 'direct';

    public const TYPE_BATCH = 'batch';

    public const TYPES = [
        self::TYPE_DIRECT => 'Direct Message',
        self::TYPE_BATCH => 'Batch Group Chat',
    ];

    public const REQUEST_ACCEPTED = 'accepted';

    public const REQUEST_PENDING = 'pending';

    public const REQUEST_DECLINED = 'declined';

    public const REQUEST_STATUSES = [
        self::REQUEST_ACCEPTED => 'Accepted',
        self::REQUEST_PENDING => 'Pending',
        self::REQUEST_DECLINED => 'Declined',
    ];

    protected $fillable = [
        'tenant_id',
        'thread_type',
        'direct_key',
        'batch_id',
        'title',
        'created_by_alumni_id',
        'request_status',
        'requested_by_alumni_id',
        'last_message_at',
        'last_message_preview',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AlumniBatch::class, 'batch_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'created_by_alumni_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(AlumniThreadParticipant::class, 'thread_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AlumniMessage::class, 'thread_id');
    }
}
