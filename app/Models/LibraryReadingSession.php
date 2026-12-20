<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryReadingSession extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_reading_sessions';

    protected $fillable = [
        'tenant_id',
        'member_id',
        'resource_id',
        'borrowing_id',
        'token',
        'started_at',
        'last_activity_at',
        'ended_at',
        'expires_at',
        'duration_seconds',
        'ip_address',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'ended_at' => 'datetime',
            'expires_at' => 'datetime',
            'duration_seconds' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'member_id');
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(LibraryDigitalResource::class, 'resource_id');
    }

    public function borrowing(): BelongsTo
    {
        return $this->belongsTo(LibraryDigitalBorrowing::class, 'borrowing_id');
    }

    public function isActiveNow(): bool
    {
        return $this->ended_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
