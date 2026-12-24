<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitorVerification extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitor_verifications';

    public const RESULTS = ['allowed', 'unknown', 'blacklisted', 'suspicious'];

    protected $fillable = [
        'tenant_id',
        'visitor_id',
        'visit_id',
        'id_type',
        'id_number',
        'id_photo_url',
        'id_valid',
        'blacklist_checked',
        'blacklist_match',
        'blacklist_id',
        'allowed_list_checked',
        'allowed_list_match',
        'result',
        'notes',
        'reviewed_by',
        'reviewed_at',
        'id_copy_purged_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'id_valid' => 'boolean',
            'blacklist_checked' => 'boolean',
            'blacklist_match' => 'boolean',
            'allowed_list_checked' => 'boolean',
            'allowed_list_match' => 'boolean',
            'reviewed_at' => 'datetime',
            'id_copy_purged_at' => 'datetime',
        ];
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(VisitorVisit::class, 'visit_id');
    }

    public function blacklist(): BelongsTo
    {
        return $this->belongsTo(VisitorBlacklist::class, 'blacklist_id');
    }
}
