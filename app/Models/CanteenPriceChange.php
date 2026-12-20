<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenPriceChange extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_price_changes';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id',
        'item_id',
        'old_student_price',
        'new_student_price',
        'old_staff_price',
        'new_staff_price',
        'old_visitor_price',
        'new_visitor_price',
        'percent_change',
        'effective_date',
        'reason',
        'status',
        'requires_admin_confirm',
        'approved_by',
        'applied_at',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'old_student_price' => 'decimal:2',
            'new_student_price' => 'decimal:2',
            'old_staff_price' => 'decimal:2',
            'new_staff_price' => 'decimal:2',
            'old_visitor_price' => 'decimal:2',
            'new_visitor_price' => 'decimal:2',
            'percent_change' => 'decimal:2',
            'effective_date' => 'date:Y-m-d',
            'requires_admin_confirm' => 'boolean',
            'applied_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CanteenItem::class, 'item_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
