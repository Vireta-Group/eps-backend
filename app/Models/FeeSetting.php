<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeeSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'fee_settings';

    public const PRORATION_CALENDAR_DAYS = 'calendar_days';

    public const PRORATION_WORKING_DAYS = 'working_days';

    public const ALLOCATION_FIFO = 'fifo';

    public const ALLOCATION_LIFO = 'lifo';

    public const ALLOCATION_MANUAL = 'manual';

    protected $fillable = [
        'tenant_id',
        'generation_day',
        'due_day',
        'proration_basis',
        'exclude_holidays_in_proration',
        'allow_partial_payment',
        'min_payment_amount',
        'allocation_method',
        'partial_payment_unblocks',
        'result_block_months',
        'result_block_min_due',
        'admit_card_block_heads',
        'report_card_block_months',
        'carry_forward_enabled',
        'late_fine_enabled',
        'bkash_fee_borne_by',
        'max_total_discount_percentage',
        'online_application_fee',
        'admission_test_fee',
        'session_charge',
        'readmission_fee',
        'sibling_discounts',
        'staff_child_discounts',
        'staff_child_grace_days',
        'max_monthly_waiver_amount',
        'max_student_waiver_amount',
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
            'generation_day' => 'integer',
            'due_day' => 'integer',
            'exclude_holidays_in_proration' => 'boolean',
            'allow_partial_payment' => 'boolean',
            'min_payment_amount' => 'decimal:2',
            'partial_payment_unblocks' => 'boolean',
            'result_block_months' => 'integer',
            'result_block_min_due' => 'decimal:2',
            'admit_card_block_heads' => 'array',
            'report_card_block_months' => 'integer',
            'carry_forward_enabled' => 'boolean',
            'late_fine_enabled' => 'boolean',
            'max_total_discount_percentage' => 'decimal:2',
            'online_application_fee' => 'decimal:2',
            'admission_test_fee' => 'decimal:2',
            'session_charge' => 'decimal:2',
            'readmission_fee' => 'decimal:2',
            'sibling_discounts' => 'array',
            'staff_child_discounts' => 'array',
            'staff_child_grace_days' => 'integer',
            'max_monthly_waiver_amount' => 'decimal:2',
            'max_student_waiver_amount' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
