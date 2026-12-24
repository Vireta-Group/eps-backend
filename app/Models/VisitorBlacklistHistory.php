<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitorBlacklistHistory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitor_blacklist_histories';

    protected $fillable = [
        'tenant_id',
        'blacklist_id',
        'visitor_id',
        'action',
        'reason',
        'notes',
        'actor_id',
    ];

    public function blacklist(): BelongsTo
    {
        return $this->belongsTo(VisitorBlacklist::class, 'blacklist_id');
    }
}
