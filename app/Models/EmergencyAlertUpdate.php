<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencyAlertUpdate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_alert_updates';

    public const TYPES = ['status_update', 'all_clear', 'cancelled', 'ack_followup'];

    protected $fillable = [
        'tenant_id',
        'alert_id',
        'update_type',
        'message',
        'channels',
        'sent_by',
    ];

    protected function casts(): array
    {
        return [
            'channels' => 'array',
        ];
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(EmergencyAlert::class, 'alert_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
