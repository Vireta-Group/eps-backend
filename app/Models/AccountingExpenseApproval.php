<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingExpenseApproval extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_expense_approvals';

    protected $fillable = [
        'tenant_id',
        'expense_id',
        'action',
        'from_status',
        'to_status',
        'by_user_id',
        'remarks',
        'level_order',
    ];

    protected function casts(): array
    {
        return [
            'level_order' => 'integer',
        ];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(AccountingExpense::class, 'expense_id');
    }

    public function byUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_user_id');
    }
}
