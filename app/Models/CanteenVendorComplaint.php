<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenVendorComplaint extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_vendor_complaints';

    public const TYPES = ['food_quality', 'hygiene', 'price_overcharge', 'rude_behavior', 'short_weight', 'custom'];

    public const STATUS_OPEN = 'open';

    public const STATUS_RESPONDED = 'responded';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_ESCALATED = 'escalated';

    protected $fillable = [
        'tenant_id',
        'contract_id',
        'complaint_type',
        'custom_type',
        'description',
        'photo_path',
        'complainant_id',
        'complaint_date',
        'response_deadline',
        'vendor_response',
        'vendor_responded_at',
        'resolution_notes',
        'status',
        'is_repeat',
        'contract_review_triggered',
        'notified_vendor',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
        'complainant_id',
    ];

    protected function casts(): array
    {
        return [
            'complaint_date' => 'date:Y-m-d',
            'response_deadline' => 'date:Y-m-d',
            'vendor_responded_at' => 'datetime',
            'is_repeat' => 'boolean',
            'contract_review_triggered' => 'boolean',
            'notified_vendor' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(CanteenVendorContract::class, 'contract_id');
    }

    public function complainant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'complainant_id');
    }
}
