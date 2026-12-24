<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitorBadgeLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitor_badge_logs';

    protected $fillable = [
        'tenant_id',
        'visit_id',
        'visitor_id',
        'badge_number',
        'print_type',
        'printer_type',
        'badge_size',
        'badge_color',
        'printed_by',
        'printed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'printed_at' => 'datetime',
        ];
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(VisitorVisit::class, 'visit_id');
    }
}
