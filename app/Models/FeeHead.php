<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeeHead extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'fee_heads';

    public const TYPE_ADMISSION = 'admission';

    public const TYPE_TUITION = 'tuition';

    public const TYPE_EXAM = 'exam';

    public const TYPE_TRANSPORT = 'transport';

    public const TYPE_RESIDENTIAL = 'residential';

    public const TYPE_MEAL = 'meal';

    public const TYPE_LAB = 'lab';

    public const TYPE_LIBRARY_FINE = 'library_fine';

    public const TYPE_CUSTOM = 'custom';

    public const FREQUENCY_ONE_TIME = 'one_time';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_YEARLY = 'yearly';

    public const FREQUENCY_ON_DEMAND = 'on_demand';

    protected $fillable = [
        'tenant_id',
        'head_code',
        'head_name',
        'head_name_bn',
        'head_type',
        'description',
        'frequency',
        'is_refundable',
        'is_taxable',
        'is_mandatory',
        'refund_policy_note',
        'is_active',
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
            'is_refundable' => 'boolean',
            'is_taxable' => 'boolean',
            'is_mandatory' => 'boolean',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
