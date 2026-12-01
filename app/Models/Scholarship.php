<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Scholarship extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'scholarships';

    public const TYPE_MERIT = 'merit_based';

    public const TYPE_NEED = 'need_based';

    public const TYPE_SPECIAL_CATEGORY = 'special_category';

    public const TYPE_SPORTS = 'sports';

    public const TYPE_EXTERNAL = 'external';

    public const TYPE_CUSTOM = 'custom';

    public const DISCOUNT_PERCENTAGE = 'percentage';

    public const DISCOUNT_FIXED = 'fixed_amount';

    public const DISCOUNT_FULL_WAIVER = 'full_waiver';

    protected $fillable = [
        'tenant_id',
        'scholarship_name',
        'scholarship_name_bn',
        'description',
        'scholarship_type',
        'discount_type',
        'discount_value',
        'applicable_heads',
        'max_beneficiaries',
        'duration_months',
        'renewal_policy',
        'eligibility_criteria',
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
            'discount_value' => 'decimal:2',
            'applicable_heads' => 'array',
            'max_beneficiaries' => 'integer',
            'duration_months' => 'integer',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(StudentScholarship::class);
    }
}
