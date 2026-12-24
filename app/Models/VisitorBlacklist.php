<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VisitorBlacklist extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitor_blacklists';

    public const REASON_TYPES = [
        'previous_misconduct' => 'Previous Misconduct',
        'security_threat' => 'Security Threat',
        'court_order' => 'Court Order',
        'unauthorized_entry_attempt' => 'Unauthorized Entry Attempt',
        'verbal_physical_abuse' => 'Verbal/Physical Abuse',
        'custom' => 'Custom Reason',
    ];

    public const DURATION_TYPES = ['permanent', 'temporary'];

    public const STATUSES = ['active', 'removed', 'expired'];

    protected $fillable = [
        'tenant_id',
        'visitor_id',
        'name',
        'mobile',
        'id_type',
        'id_number',
        'photo_url',
        'reason_type',
        'reason',
        'blacklist_date',
        'added_by',
        'duration_type',
        'expires_at',
        'status',
        'removed_by',
        'removed_at',
        'removal_reason',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'blacklist_date' => 'date',
            'expires_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function removedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(VisitorBlacklistHistory::class, 'blacklist_id');
    }
}
