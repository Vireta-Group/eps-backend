<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencyAlertAcknowledgement extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_alert_acknowledgements';

    public const STATUSES = ['safe', 'need_help'];

    protected $fillable = [
        'tenant_id',
        'alert_id',
        'user_id',
        'status',
        'message',
        'location',
        'acknowledged_at',
    ];

    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'datetime',
        ];
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(EmergencyAlert::class, 'alert_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
