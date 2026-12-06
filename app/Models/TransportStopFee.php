<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransportStopFee extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'transport_stop_fees';

    protected $fillable = [
        'tenant_id',
        'route_id',
        'stop_id',
        'one_way_fee',
        'two_way_fee',
        'effective_date',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'one_way_fee' => 'decimal:2',
            'two_way_fee' => 'decimal:2',
            'effective_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'route_id');
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(TransportRouteStop::class, 'stop_id');
    }
}
