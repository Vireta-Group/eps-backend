<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventTicketScan extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_ticket_scans';

    public const RESULT_VALID = 'valid';

    public const RESULT_INVALID = 'invalid';

    public const RESULT_ALREADY_USED = 'already_used';

    public const RESULT_WRONG_EVENT = 'wrong_event';

    public const RESULT_EXPIRED = 'expired';

    public const RESULTS = [
        self::RESULT_VALID,
        self::RESULT_INVALID,
        self::RESULT_ALREADY_USED,
        self::RESULT_WRONG_EVENT,
        self::RESULT_EXPIRED,
    ];

    public const COLORS = [
        self::RESULT_VALID => '#16a34a',
        self::RESULT_INVALID => '#dc2626',
        self::RESULT_ALREADY_USED => '#f59e0b',
        self::RESULT_WRONG_EVENT => '#dc2626',
        self::RESULT_EXPIRED => '#111827',
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'ticket_id',
        'gate_id',
        'gate_name',
        'scanned_code',
        'result',
        'entry_day',
        'scanned_by',
        'device_info',
        'is_offline_sync',
        'offline_captured_at',
        'scanned_at',
        'message',
    ];

    protected function casts(): array
    {
        return [
            'entry_day' => 'date',
            'is_offline_sync' => 'boolean',
            'offline_captured_at' => 'datetime',
            'scanned_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(EventIssuedTicket::class, 'ticket_id');
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(EventEntryGate::class, 'gate_id');
    }

    public function scanner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by');
    }
}
