<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeeBlock extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'fee_blocks';

    public const TYPE_RESULT = 'result';

    public const TYPE_ADMIT_CARD = 'admit_card';

    public const TYPE_REPORT_CARD = 'report_card';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_OVERRIDDEN = 'overridden';

    public const STATUS_REMOVED = 'removed';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'block_type',
        'reason',
        'due_amount',
        'overdue_months',
        'status',
        'override_by',
        'override_reason',
        'override_expires_at',
        'override_scope',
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
            'due_amount' => 'decimal:2',
            'overdue_months' => 'integer',
            'override_expires_at' => 'datetime',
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

    /** Block is effective unless removed or override expired. */
    public function isEffectivelyBlocked(): bool
    {
        if ($this->status === self::STATUS_REMOVED) {
            return false;
        }

        if ($this->status === self::STATUS_OVERRIDDEN) {
            if ($this->override_expires_at && now()->gt($this->override_expires_at)) {
                return true; // override expired — block applies again
            }

            return false;
        }

        return true;
    }
}
