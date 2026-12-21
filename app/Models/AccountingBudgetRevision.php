<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingBudgetRevision extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_budget_revisions';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id',
        'budget_id',
        'revision_number',
        'reason',
        'requested_changes',
        'before_snapshot',
        'after_snapshot',
        'status',
        'requested_by',
        'requested_at',
        'reviewed_by',
        'reviewed_at',
        'comments',
    ];

    protected function casts(): array
    {
        return [
            'revision_number' => 'integer',
            'requested_changes' => 'array',
            'before_snapshot' => 'array',
            'after_snapshot' => 'array',
            'requested_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(AccountingBudget::class, 'budget_id');
    }
}
