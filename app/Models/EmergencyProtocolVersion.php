<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencyProtocolVersion extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_protocol_versions';

    protected $fillable = [
        'tenant_id',
        'protocol_id',
        'version',
        'snapshot',
        'change_summary',
        'archived_by',
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'version' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function protocol(): BelongsTo
    {
        return $this->belongsTo(EmergencyProtocol::class, 'protocol_id');
    }

    public function archiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }
}
