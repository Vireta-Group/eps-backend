<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityGatePassEvent extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_gate_pass_events';

    protected $fillable = [
        'tenant_id',
        'gate_pass_id',
        'event_type',
        'actor_id',
        'notes',
    ];

    public function gatePass(): BelongsTo
    {
        return $this->belongsTo(SecurityGatePass::class, 'gate_pass_id');
    }
}
