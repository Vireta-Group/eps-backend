<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentDiscount extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'student_discounts';

    public const CATEGORY_SIBLING = 'sibling';

    public const CATEGORY_STAFF_CHILD = 'staff_child';

    public const CATEGORY_CUSTOM = 'custom';

    public const DISCOUNT_PERCENTAGE = 'percentage';

    public const DISCOUNT_FIXED = 'fixed_amount';

    public const DISCOUNT_FULL_WAIVER = 'full_waiver';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'discount_category',
        'discount_type',
        'discount_value',
        'applicable_heads',
        'reason',
        'start_date',
        'end_date',
        'linked_staff_id',
        'linked_staff_type',
        'sibling_position',
        'grace_days',
        'status',
        'approved_by',
        'document_path',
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
            'discount_value' => 'decimal:2',
            'applicable_heads' => 'array',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'sibling_position' => 'integer',
            'grace_days' => 'integer',
            'status' => 'string',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
