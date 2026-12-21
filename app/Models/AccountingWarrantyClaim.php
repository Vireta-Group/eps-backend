<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingWarrantyClaim extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_warranty_claims';

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_IN_PROGRESS,
        self::STATUS_RESOLVED,
        self::STATUS_REJECTED,
    ];

    protected $fillable = [
        'tenant_id',
        'expense_id',
        'vendor_id',
        'item_name',
        'issue_description',
        'claim_date',
        'warranty_expiry_date',
        'status',
        'resolution_notes',
        'resolved_at',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'claim_date' => 'date:Y-m-d',
            'warranty_expiry_date' => 'date:Y-m-d',
            'resolved_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(AccountingExpense::class, 'expense_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
