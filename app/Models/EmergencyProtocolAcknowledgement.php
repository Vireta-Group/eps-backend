<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencyProtocolAcknowledgement extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_protocol_acknowledgements';

    protected $fillable = [
        'tenant_id',
        'protocol_id',
        'protocol_version',
        'user_id',
        'acknowledged_at',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'protocol_version' => 'integer',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function protocol(): BelongsTo
    {
        return $this->belongsTo(EmergencyProtocol::class, 'protocol_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
