<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitorOverstayLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitor_overstay_logs';

    protected $fillable = [
        'tenant_id',
        'visit_id',
        'visitor_id',
        'event_type',
        'notes',
        'actor_id',
    ];

    public function visit(): BelongsTo
    {
        return $this->belongsTo(VisitorVisit::class, 'visit_id');
    }
}
