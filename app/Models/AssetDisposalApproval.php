<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetDisposalApproval extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_disposal_approvals';

    public const DECISION_PENDING = 'pending';

    public const DECISION_APPROVE = 'approve';

    public const DECISION_REJECT = 'reject';

    public const DECISION_DEFER = 'defer';

    public const DECISION_ALTERNATIVE = 'alternative';

    public const DECISIONS = [
        self::DECISION_PENDING => 'Pending',
        self::DECISION_APPROVE => 'Approved',
        self::DECISION_REJECT => 'Rejected',
        self::DECISION_DEFER => 'Deferred',
        self::DECISION_ALTERNATIVE => 'Alternative Recommended',
    ];

    protected $fillable = [
        'tenant_id',
        'disposal_id',
        'approval_level',
        'amount',
        'decision',
        'comments',
        'decided_by',
        'decided_at',
        'review_date',
        'alternative_action',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'decided_at' => 'datetime',
            'review_date' => 'date:Y-m-d',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function disposal(): BelongsTo
    {
        return $this->belongsTo(AssetDisposal::class, 'disposal_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
