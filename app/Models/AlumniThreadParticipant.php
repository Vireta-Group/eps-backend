<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniThreadParticipant extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_thread_participants';

    public const ROLE_OWNER = 'owner';

    public const ROLE_MEMBER = 'member';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_LEFT = 'left';

    protected $fillable = [
        'tenant_id',
        'thread_id',
        'alumni_id',
        'role',
        'status',
        'joined_at',
        'last_read_at',
        'muted_until',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'last_read_at' => 'datetime',
            'muted_until' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(AlumniMessageThread::class, 'thread_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }
}
