<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingApprovalLevel extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_approval_levels';

    protected $fillable = [
        'tenant_id',
        'level_order',
        'min_amount',
        'max_amount',
        'approver_role',
        'approver_user_id',
        'sla_days',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'level_order' => 'integer',
            'min_amount' => 'decimal:2',
            'max_amount' => 'decimal:2',
            'sla_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }
}
